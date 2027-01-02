<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\Link;
use App\Models\Port;
use App\Models\PortsFdb;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Unified LAN Port Investigation combining LibreNMS SNMP utilization, errors/discards,
 * speed/duplex, optical power, LLDP neighbors, FDB MAC table, and NAC status with
 * Akvorado flow attribution and top conversations.
 */
if (! class_exists(RecordMode::class, false) && is_file(__DIR__.'/RecordMode.php')) {
    require_once __DIR__.'/RecordMode.php';
}

if (! class_exists(OptionalDbLookup::class, false) && is_file(__DIR__.'/OptionalDbLookup.php')) {
    require_once __DIR__.'/OptionalDbLookup.php';
}
if (! class_exists(CacheTtl::class, false) && is_file(__DIR__.'/CacheTtl.php')) {
    require_once __DIR__.'/CacheTtl.php';
}
if (! class_exists(PortHealth::class, false) && is_file(__DIR__.'/PortHealth.php')) {
    require_once __DIR__.'/PortHealth.php';
}

final class LanPortInvestigationService
{
    public function __construct(
        private readonly AkvoradoClient $client,
        private readonly ExporterResolver $resolver,
        private readonly IpEnricher $enricher,
    ) {}

    /**
     * Exact port-name matcher for optical sensor descriptions (prevents "1/1/1" matching "1/1/12").
     */
    public static function matchesExactPortName(string $sensorDescr, string $portName): bool
    {
        $descr = strtolower(trim($sensorDescr));
        $name = strtolower(trim($portName));
        if ($descr === '' || $name === '') {
            return false;
        }
        $pattern = '/(?<![a-z0-9\/._-])'.preg_quote($name, '/').'(?![a-z0-9\/_-]|\.[a-z0-9])/i';

        return preg_match($pattern, $descr) === 1;
    }

    /**
     * Synthesize a deterministic LAN troubleshooting verdict from SNMP, L1, and flow telemetry.
     *
     * @param array{utilPct:?float,inErrors:int,outErrors:int,inDiscards:int,outDiscards:int,duplex:?string,opticalDbm:?float,opticalLowLimit?:?float,opticalLowWarn?:?float,isPortDown?:bool,flowAttributionPct:?float,topTalker:?string} $metrics
     * @return array{level:'ok'|'warn'|'crit',title:string,summary:string,events:list<array{source:string,text:string}>}
     */
    public static function diagnosePortState(array $metrics): array
    {
        $util = $metrics['utilPct'] ?? null;
        $inErr = (int) ($metrics['inErrors'] ?? 0);
        $outErr = (int) ($metrics['outErrors'] ?? 0);
        $inDisc = (int) ($metrics['inDiscards'] ?? 0);
        $outDisc = (int) ($metrics['outDiscards'] ?? 0);
        $duplex = strtolower(trim((string) ($metrics['duplex'] ?? '')));
        $opt = $metrics['opticalDbm'] ?? null;
        $optLow = $metrics['opticalLowLimit'] ?? null;
        $optWarn = $metrics['opticalLowWarn'] ?? null;
        $isDown = ! empty($metrics['isPortDown']);
        $attr = $metrics['flowAttributionPct'] ?? null;
        $top = $metrics['topTalker'] ?? null;

        $events = [];
        if ($top !== null) {
            $events[] = ['source' => 'Akvorado', 'text' => 'Dominant conversation observed: '.$top];
        }
        if ($util !== null && $util >= 75.0) {
            $events[] = ['source' => 'LibreNMS SNMP', 'text' => sprintf('Interface utilization reached %.1f%%', $util)];
        }
        if ($outDisc > 0 || $inDisc > 0) {
            $events[] = ['source' => 'LibreNMS SNMP', 'text' => sprintf('Queue discards detected (in: %d, out: %d)', $inDisc, $outDisc)];
        }
        if ($inErr > 0 || $outErr > 0) {
            $events[] = ['source' => 'LibreNMS SNMP', 'text' => sprintf('Physical/CRC errors detected (in: %d, out: %d)', $inErr, $outErr)];
        }
        $optBelowCrit = ! $isDown && $opt !== null && $optLow !== null && $opt < $optLow;
        $optBelowWarn = ! $isDown && ! $optBelowCrit && $opt !== null && $optWarn !== null && $opt < $optWarn;
        if ($optBelowCrit) {
            $events[] = ['source' => 'LibreNMS Optical', 'text' => sprintf('Low optical signal power detected (%.1f dBm, limit %.1f dBm)', $opt, $optLow)];
        } elseif ($optBelowWarn) {
            $events[] = ['source' => 'LibreNMS Optical', 'text' => sprintf('Optical signal power below warning threshold (%.1f dBm, warn %.1f dBm)', $opt, $optWarn)];
        }
        if ($duplex === 'halfduplex' || $duplex === 'half') {
            $events[] = ['source' => 'LibreNMS SNMP', 'text' => 'Interface negotiated Half-Duplex'];
        }

        if ($inErr > 0 || $outErr > 0 || $optBelowCrit || $duplex === 'halfduplex' || $duplex === 'half') {
            return [
                'level' => 'crit',
                'title' => 'Suspected physical-layer / L1 issue',
                'summary' => 'Interface errors, duplex mismatch, or weak optical signal detected. Inspect transceiver optics, cabling, and negotiated speed/duplex before troubleshooting upper-layer traffic.',
                'events' => $events,
            ];
        }

        if (($util !== null && $util >= 75.0) && ($outDisc > 0 || $inDisc > 0) && $inErr === 0 && $outErr === 0) {
            $extra = $top !== null ? ' coinciding with '.$top : '';
            $attrNote = $attr !== null ? sprintf(' (%.0f%% attributed by Akvorado flows)', $attr) : '';

            return [
                'level' => 'crit',
                'title' => 'Suspected congestion',
                'summary' => 'No increase in physical-layer errors. Traffic saturation and queue drops occurred'.$extra.$attrNote.'.',
                'events' => $events,
            ];
        }

        if (($util !== null && $util >= 80.0) || $outDisc > 0 || $inDisc > 0) {
            return [
                'level' => 'warn',
                'title' => 'Elevated load or micro-burst discards',
                'summary' => 'Port utilization or queue discards are elevated without CRC/physical errors. Review top conversations and QoS queuing.',
                'events' => $events,
            ];
        }

        return [
            'level' => 'ok',
            'title' => 'No active congestion or L1 faults detected',
            'summary' => ($metrics['discardsAvailable'] ?? true)
                ? 'SNMP counters show normal utilization with zero active errors and discards in the latest polling interval.'
                : 'SNMP counters show normal utilization and zero active errors in the latest polling interval. Dropped-packet counters are not available for this port, so congestion cannot be ruled out.',
            'events' => $events,
        ];
    }

    /**
     * Assemble the unified LAN port investigation dataset for a device port.
     *
     * @return array<string,mixed>
     */
    public function forPort(Device $device, Port $port, int $minutes = 60, ?array $bounds = null, ?User $viewer = null): array
    {
        $ifName = trim((string) ($port->ifName ?: ($port->ifDescr ?? 'Port #'.$port->port_id)));
        $speedBps = max(0.0, (float) ($port->ifSpeed ?? 0));
        $inBps = max(0.0, (float) ($port->ifInOctets_rate ?? 0)) * 8.0;
        $outBps = max(0.0, (float) ($port->ifOutOctets_rate ?? 0)) * 8.0;
        $peakSnmpBps = max($inBps, $outBps);
        $utilPct = $speedBps > 0.0 ? min(100.0, round(100.0 * $peakSnmpBps / $speedBps, 1)) : null;

        $inErrors = max(0, (int) ($port->ifInErrors_delta ?? 0));
        $outErrors = max(0, (int) ($port->ifOutErrors_delta ?? 0));
        $discardStats = PortHealth::discards($port);
        $inDiscards = (int) ($discardStats['inDelta'] ?? 0);
        $outDiscards = (int) ($discardStats['outDelta'] ?? 0);
        $discardsAvailable = ($discardStats['inDelta'] !== null || $discardStats['outDelta'] !== null);
        $duplex = is_string($port->ifDuplex ?? null) && trim($port->ifDuplex) !== '' ? trim($port->ifDuplex) : null;
        $operStatus = PortHealth::operStatus($port->ifOperStatus ?? null);
        $isPortDown = PortHealth::isDown($port->ifOperStatus ?? null);

        // 1. Optical power sensors (exact entPhysicalIndex match, else exact port name boundary match; no limit)
        $opticalSensors = [];
        $lowestOpticalDbm = null;
        $opticalRes = OptionalDbLookup::run('lan_port.sensors_dbm', static function () use ($device): array {
            return DB::table('sensors')
                ->where('device_id', (int) $device->device_id)
                ->where('sensor_class', 'dbm')
                ->get(['sensor_descr', 'sensor_current', 'sensor_limit_low', 'sensor_limit_low_warn', 'sensor_limit', 'entPhysicalIndex', 'entPhysicalIndex_measured'])
                ->all();
        });
        $portIfIndex = isset($port->ifIndex) && is_numeric($port->ifIndex) ? (string) $port->ifIndex : null;
        $portNameLower = strtolower(trim($ifName));
        if ($opticalRes['ok']) {
            foreach (($opticalRes['data'] ?? []) as $s) {
                $descr = (string) ($s->sensor_descr ?? '');
                $measured = strtolower(trim((string) ($s->entPhysicalIndex_measured ?? '')));
                $epi = isset($s->entPhysicalIndex) ? trim((string) $s->entPhysicalIndex) : '';
                $matched = false;
                if ($portIfIndex !== null && $measured === 'ports' && $epi !== '' && $epi === $portIfIndex) {
                    $matched = true;
                } elseif ($portNameLower !== '' && self::matchesExactPortName($descr, $portNameLower)) {
                    $matched = true;
                }
                if (! $matched) {
                    continue;
                }
                $val = is_numeric($s->sensor_current ?? null) ? round((float) $s->sensor_current, 2) : null;
                $lowLimit = is_numeric($s->sensor_limit_low ?? null) ? (float) $s->sensor_limit_low : null;
                $lowWarn = is_numeric($s->sensor_limit_low_warn ?? null) ? (float) $s->sensor_limit_low_warn : null;
                $opticalSensors[] = [
                    'descr' => $descr,
                    'current' => $val,
                    'low' => $lowLimit,
                    'low_warn' => $lowWarn,
                    'high' => is_numeric($s->sensor_limit ?? null) ? (float) $s->sensor_limit : null,
                ];
                if (! $isPortDown && $val !== null && ($lowestOpticalDbm === null || $val < $lowestOpticalDbm)) {
                    $lowestOpticalDbm = $val;
                }
            }
        }

        // 2. LLDP/CDP neighbors on this port
        $neighbors = [];
        $linksRes = OptionalDbLookup::run('lan_port.links', static function () use ($port): array {
            if (! class_exists(Link::class)) {
                return [];
            }

            return Link::query()
                ->where('local_port_id', (int) $port->port_id)
                ->limit(10)
                ->get(['remote_hostname', 'remote_port', 'remote_device_id', 'protocol'])
                ->all();
        });
        if ($linksRes['ok']) {
            foreach (($linksRes['data'] ?? []) as $lnk) {
                $neighbors[] = [
                    'hostname' => (string) ($lnk->remote_hostname ?? ''),
                    'remote_port' => (string) ($lnk->remote_port ?? ''),
                    'remote_device_id' => $lnk->remote_device_id ? (int) $lnk->remote_device_id : null,
                    'protocol' => strtoupper((string) ($lnk->protocol ?? 'LLDP')),
                ];
            }
        }

        // 3. MAC address table (FDB) learned on this port (`ports_fdb.vlan` directly; no removed relation).
        // B1: If this port is a LAG member with no local FDB rows, read the parent LAG's FDB entries
        // (respecting viewer permissions via LagMembers::parentLagForPort()).
        $parentLag = class_exists(LagMembers::class) ? LagMembers::parentLagForPort($port) : null;
        $macsLearnedOnLag = false;
        $macTable = [];
        $fdbRes = OptionalDbLookup::run('lan_port.ports_fdb', static function () use ($port): array {
            if (! class_exists(PortsFdb::class)) {
                return [];
            }

            return PortsFdb::query()
                ->where('port_id', (int) $port->port_id)
                ->limit(25)
                ->get(['mac_address', 'vlan', 'updated_at'])
                ->all();
        });
        $fdbRows = $fdbRes['ok'] ? ($fdbRes['data'] ?? []) : [];
        if ($fdbRows === [] && $parentLag !== null && $parentLag['port_id'] > 0) {
            $lagPortId = (int) $parentLag['port_id'];
            $lagFdbRes = OptionalDbLookup::run('lan_port.ports_fdb_lag', static function () use ($lagPortId): array {
                if (! class_exists(PortsFdb::class)) {
                    return [];
                }

                return PortsFdb::query()
                    ->where('port_id', $lagPortId)
                    ->limit(25)
                    ->get(['mac_address', 'vlan', 'updated_at'])
                    ->all();
            });
            if ($lagFdbRes['ok'] && ! empty($lagFdbRes['data'])) {
                $fdbRows = $lagFdbRes['data'];
                $macsLearnedOnLag = true;
            }
        }
        foreach ($fdbRows as $r) {
            $rawMac = strtolower(preg_replace('/[:.\-]/', '', (string) ($r->mac_address ?? '')) ?? '');
            $fmtMac = (strlen($rawMac) === 12 && ctype_xdigit($rawMac)) ? implode(':', str_split($rawMac, 2)) : (string) ($r->mac_address ?? '');
            $vlanVal = $r->vlan ?? null;
            $macTable[] = [
                'mac' => $fmtMac,
                'vlan' => is_numeric($vlanVal) && (int) $vlanVal > 0 ? (int) $vlanVal : null,
                'vendor' => IpInvestigatorService::lookupOuiVendor($fmtMac),
                'updated_at' => isset($r->updated_at) ? (FlowFormatter::formatUtcTimestamp((string) $r->updated_at) ?? (string) $r->updated_at) : null,
            ];
        }

        // 4. NAC authentication info on this port
        $nacEntries = [];
        $nacRes = OptionalDbLookup::run('lan_port.ports_nac', static function () use ($port): array {
            return DB::table('ports_nac')
                ->where('port_id', (int) $port->port_id)
                ->limit(15)
                ->get(['mac_address', 'authc_status', 'authz_status', 'method', 'username', 'domain', 'vlan'])
                ->all();
        });
        if ($nacRes['ok']) {
            foreach (($nacRes['data'] ?? []) as $nr) {
                $rawMac = strtolower(preg_replace('/[:.\-]/', '', (string) ($nr->mac_address ?? '')) ?? '');
                $fmtMac = (strlen($rawMac) === 12 && ctype_xdigit($rawMac)) ? implode(':', str_split($rawMac, 2)) : (string) ($nr->mac_address ?? '');
                $nacEntries[] = [
                    'mac' => $fmtMac,
                    'authc_status' => (string) ($nr->authc_status ?? ''),
                    'authz_status' => (string) ($nr->authz_status ?? ''),
                    'method' => (string) ($nr->method ?? ''),
                    'username' => (string) ($nr->username ?? ''),
                    'domain' => (string) ($nr->domain ?? ''),
                    'vlan' => $nr->vlan ?? null,
                ];
            }
        }

        // 5. Akvorado directional flow attribution & top conversations (B2).
        $conversations = [];
        $flowAvgBps = 0.0;
        $inFlowBps = null;
        $outFlowBps = null;
        $flowAvailable = false;
        $recordMode = RecordMode::forDevice($device);
        $portScope = RecordMode::resolvePortScope($device, $port, $recordMode, false);
        $resolved = $this->resolver->resolve($device);
        if ($bounds !== null && isset($bounds['start'], $bounds['end'])) {
            $startTs = $bounds['start'] instanceof \DateTimeInterface ? $bounds['start']->getTimestamp() : (int) $bounds['start'];
            $endTs = $bounds['end'] instanceof \DateTimeInterface ? $bounds['end']->getTimestamp() : (int) $bounds['end'];
            $startIso = gmdate('Y-m-d\TH:i:s\Z', $startTs);
            $endIso = gmdate('Y-m-d\TH:i:s\Z', $endTs);
        } else {
            $endTs = CacheTtl::roundToMinute((new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->getTimestamp());
            $startTs = $endTs - (max(5, $minutes) * 60);
            $endIso = gmdate('Y-m-d\TH:i:s\Z', $endTs);
            $startIso = gmdate('Y-m-d\TH:i:s\Z', $startTs);
        }

        if ($resolved !== null && ! empty($resolved['ip']) && is_string($port->ifName) && trim($port->ifName) !== '') {
            $exporterIp = (string) $resolved['ip'];
            $inScope = $portScope['inInterfaces'];
            $outScope = $portScope['outInterfaces'];
            $outArg = ($outScope !== $inScope) ? $outScope : null;
            $dir = ! $portScope['outAvailable'] ? 'in' : 'both';
            $inFilter = FlowQuery::filter($exporterIp, $inScope, 'in', [], $recordMode);
            $convFilter = FlowQuery::filter($exporterIp, $inScope, $dir, [], $recordMode, $outArg);
            $convLimit = $this->client->boundedLimit(12);
            $poolReq = [
                'in_line' => [
                    'endpoint' => 'graph/line',
                    'payload' => [
                        'start' => $startIso, 'end' => $endIso,
                        'filter' => $inFilter, 'dimensions' => [],
                        'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 60,
                    ],
                ],
                'convs' => [
                    'endpoint' => 'graph/sankey',
                    'payload' => [
                        'start' => $startIso, 'end' => $endIso,
                        'filter' => $convFilter, 'dimensions' => ['SrcAddr', 'DstAddr'],
                        'limit' => $convLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                    ],
                ],
            ];
            if ($portScope['outAvailable']) {
                $poolReq['out_line'] = [
                    'endpoint' => 'graph/line',
                    'payload' => [
                        'start' => $startIso, 'end' => $endIso,
                        'filter' => FlowQuery::filter($exporterIp, $outScope, 'out', [], $recordMode),
                        'dimensions' => [],
                        'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 60,
                    ],
                ];
            }
            try {
                $res = $this->client->postPool($poolReq);
                if (! empty($res['in_line']['ok']) && is_array($res['in_line']['data'] ?? null)) {
                    $flowAvailable = true;
                    $inFlowBps = (float) (FlowFormatter::line($res['in_line']['data'], 'l3bps', $minutes, $bounds !== null, $endTs, $startTs)['avg'] ?? 0.0);
                }
                if (isset($res['out_line']) && ! empty($res['out_line']['ok']) && is_array($res['out_line']['data'] ?? null)) {
                    $flowAvailable = true;
                    $outFlowBps = (float) (FlowFormatter::line($res['out_line']['data'], 'l3bps', $minutes, $bounds !== null, $endTs, $startTs)['avg'] ?? 0.0);
                }
                $flowAvgBps = max($inFlowBps ?? 0.0, $outFlowBps ?? 0.0);
                if (! empty($res['convs']['ok']) && is_array($res['convs']['data'] ?? null)) {
                    $conversations = FlowFormatter::conversations($res['convs']['data'], $convLimit);
                }
            } catch (\Throwable $e) {
                Log::warning('Akvorado plugin: LAN port investigation flow query failed', ['exception_type' => get_class($e)]);
            }
        }

        // Compare each direction against the SNMP average of the same time window (RRD preferred).
        $snmpWindowSource = 'latest_poll';
        $snmpInWindowBps = $inBps;
        $snmpOutWindowBps = $outBps;
        if (class_exists(LagAnalysisService::class) && method_exists(LagAnalysisService::class, 'readPortHistoricalRrd')) {
            $rrdAvg = LagAnalysisService::readPortHistoricalRrd($port, $startTs, $endTs, 12);
            if ($rrdAvg['in_bps'] !== null || $rrdAvg['out_bps'] !== null) {
                $snmpWindowSource = 'rrd_window_avg';
                if ($rrdAvg['in_bps'] !== null) {
                    $snmpInWindowBps = (float) $rrdAvg['in_bps'];
                }
                if ($rrdAvg['out_bps'] !== null) {
                    $snmpOutWindowBps = (float) $rrdAvg['out_bps'];
                }
            }
        }

        $inAttributionPct = ($snmpInWindowBps > 0.0 && $inFlowBps !== null)
            ? round(100.0 * $inFlowBps / $snmpInWindowBps, 1)
            : null;
        $outAttributionPct = ($snmpOutWindowBps > 0.0 && $outFlowBps !== null)
            ? round(100.0 * $outFlowBps / $snmpOutWindowBps, 1)
            : null;
        // Overall share = explained traffic / counted traffic over the comparable directions, so one
        // fully explained direction can never hide that the other direction is missing.
        $countedBps = ($inAttributionPct !== null ? $snmpInWindowBps : 0.0) + ($outAttributionPct !== null ? $snmpOutWindowBps : 0.0);
        $explainedBps = ($inAttributionPct !== null ? (float) $inFlowBps : 0.0) + ($outAttributionPct !== null ? (float) $outFlowBps : 0.0);
        $flowAttributionPct = $countedBps > 0.0 ? round(100.0 * $explainedBps / $countedBps, 1) : null;

        // Track lowest optical limit pair matching the lowest sensor reading for B4.
        $lowestLowLimit = null;
        $lowestLowWarn = null;
        if (! $isPortDown && $lowestOpticalDbm !== null) {
            foreach ($opticalSensors as $os) {
                if ($os['current'] === $lowestOpticalDbm) {
                    $lowestLowLimit = $os['low'] ?? null;
                    $lowestLowWarn = $os['low_warn'] ?? null;
                    break;
                }
            }
        }

        $ips = [];
        foreach ($conversations as $c) {
            $ips[] = $c['source'];
            $ips[] = $c['destination'];
        }
        $ipDevices = $viewer !== null
            ? $this->enricher->resolve(array_values(array_unique($ips)), $viewer, isset($device->location_id) ? (int) $device->location_id : null)
            : [];

        $topTalker = isset($conversations[0])
            ? $conversations[0]['source'].' → '.$conversations[0]['destination'].' ('.FlowFormatter::bitrate((float) $conversations[0]['bps']).')'
            : null;

        $diagnosis = self::diagnosePortState([
            'utilPct' => $utilPct,
            'inErrors' => $inErrors,
            'outErrors' => $outErrors,
            'inDiscards' => $inDiscards,
            'outDiscards' => $outDiscards,
            'discardsAvailable' => $discardsAvailable,
            'duplex' => $duplex,
            'opticalDbm' => $lowestOpticalDbm,
            'opticalLowLimit' => $lowestLowLimit,
            'opticalLowWarn' => $lowestLowWarn,
            'isPortDown' => $isPortDown,
            'flowAttributionPct' => $flowAttributionPct,
            'topTalker' => $topTalker,
        ]);

        return [
            'ok' => true,
            'ifName' => $ifName,
            'ifAlias' => trim((string) ($port->ifAlias ?? '')),
            'operStatus' => $operStatus,
            'speedBps' => $speedBps,
            'duplex' => $duplex,
            'inBps' => $inBps,
            'outBps' => $outBps,
            'utilPct' => $utilPct,
            'inErrors' => $inErrors,
            'outErrors' => $outErrors,
            'inDiscards' => $inDiscards,
            'outDiscards' => $outDiscards,
            'discardsAvailable' => $discardsAvailable,
            'flowAvgBps' => $flowAvgBps,
            'inFlowBps' => $inFlowBps,
            'outFlowBps' => $outFlowBps,
            'snmpInWindowBps' => $snmpInWindowBps,
            'snmpOutWindowBps' => $snmpOutWindowBps,
            'snmpWindowSource' => $snmpWindowSource,
            'inAttributionPct' => $inAttributionPct,
            'outAttributionPct' => $outAttributionPct,
            'flowAttributionPct' => $flowAttributionPct,
            'opticalSensors' => $opticalSensors,
            'neighbors' => $neighbors,
            'macTable' => $macTable,
            'parentLag' => $parentLag,
            'macsLearnedOnLag' => $macsLearnedOnLag,
            'nacEntries' => $nacEntries,
            'conversations' => $conversations,
            'ipDevices' => $ipDevices,
            'diagnosis' => $diagnosis,
            'recordMode' => $recordMode,
            'recordCountingLabel' => RecordMode::countingLabelForDevice($device, $recordMode),
            'recordCountingTooltip' => RecordMode::countingTooltip($recordMode),
            'outUnavailableReason' => $portScope['outUnavailableReason'],
        ];
    }
}
