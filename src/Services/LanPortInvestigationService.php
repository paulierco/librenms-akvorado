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

final class LanPortInvestigationService
{
    public function __construct(
        private readonly AkvoradoClient $client,
        private readonly ExporterResolver $resolver,
        private readonly IpEnricher $enricher,
    ) {}

    /**
     * Synthesize a deterministic LAN troubleshooting verdict from SNMP, L1, and flow telemetry.
     *
     * @param array{utilPct:?float,inErrors:int,outErrors:int,inDiscards:int,outDiscards:int,duplex:?string,opticalDbm:?float,flowAttributionPct:?float,topTalker:?string} $metrics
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
        if ($opt !== null && $opt < -18.0) {
            $events[] = ['source' => 'LibreNMS Optical', 'text' => sprintf('Low optical signal power detected (%.1f dBm)', $opt)];
        }
        if ($duplex === 'halfduplex' || $duplex === 'half') {
            $events[] = ['source' => 'LibreNMS SNMP', 'text' => 'Interface negotiated Half-Duplex'];
        }

        if ($inErr > 0 || $outErr > 0 || ($opt !== null && $opt < -20.0) || $duplex === 'halfduplex' || $duplex === 'half') {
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
            'summary' => 'SNMP counters show normal utilization with zero active errors and discards in the latest polling interval.',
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
        $inDiscards = max(0, (int) ($port->ifInDiscards_delta ?? 0));
        $outDiscards = max(0, (int) ($port->ifOutDiscards_delta ?? 0));
        $duplex = is_string($port->ifDuplex ?? null) && trim($port->ifDuplex) !== '' ? trim($port->ifDuplex) : null;
        $operStatus = is_string($port->ifOperStatus ?? null) ? strtolower(trim($port->ifOperStatus)) : 'unknown';

        // 1. Optical power sensors (where available)
        $opticalSensors = [];
        $lowestOpticalDbm = null;
        try {
            $rows = DB::table('sensors')
                ->where('device_id', (int) $device->device_id)
                ->where('sensor_class', 'dbm')
                ->limit(40)
                ->get(['sensor_descr', 'sensor_current', 'sensor_limit_low', 'sensor_limit', 'entPhysicalIndex']);
            $needle = strtolower($ifName);
            foreach ($rows as $s) {
                $descr = (string) ($s->sensor_descr ?? '');
                if ($needle !== '' && ! str_contains(strtolower($descr), $needle)) {
                    continue;
                }
                $val = is_numeric($s->sensor_current ?? null) ? round((float) $s->sensor_current, 2) : null;
                $opticalSensors[] = [
                    'descr' => $descr,
                    'current' => $val,
                    'low' => is_numeric($s->sensor_limit_low ?? null) ? (float) $s->sensor_limit_low : null,
                    'high' => is_numeric($s->sensor_limit ?? null) ? (float) $s->sensor_limit : null,
                ];
                if ($val !== null && ($lowestOpticalDbm === null || $val < $lowestOpticalDbm)) {
                    $lowestOpticalDbm = $val;
                }
            }
        } catch (\Throwable) {
            $opticalSensors = [];
        }

        // 2. LLDP/CDP neighbors on this port
        $neighbors = [];
        try {
            if (class_exists(Link::class)) {
                $links = Link::query()
                    ->where('local_port_id', (int) $port->port_id)
                    ->limit(10)
                    ->get(['remote_hostname', 'remote_port', 'remote_device_id', 'protocol']);
                foreach ($links as $lnk) {
                    $neighbors[] = [
                        'hostname' => (string) ($lnk->remote_hostname ?? ''),
                        'remote_port' => (string) ($lnk->remote_port ?? ''),
                        'remote_device_id' => $lnk->remote_device_id ? (int) $lnk->remote_device_id : null,
                        'protocol' => strtoupper((string) ($lnk->protocol ?? 'LLDP')),
                    ];
                }
            }
        } catch (\Throwable) {
            $neighbors = [];
        }

        // 3. MAC address table (FDB) learned on this port
        $macTable = [];
        try {
            if (class_exists(PortsFdb::class)) {
                $fdbRows = PortsFdb::query()
                    ->where('port_id', (int) $port->port_id)
                    ->with(['vlan' => static fn ($q) => $q->select(['vlan_id', 'vlan_vlan', 'vlan_name'])])
                    ->limit(25)
                    ->get(['mac_address', 'vlan_id', 'updated_at']);
                foreach ($fdbRows as $r) {
                    $rawMac = strtolower(preg_replace('/[:.\-]/', '', (string) ($r->mac_address ?? '')) ?? '');
                    $fmtMac = (strlen($rawMac) === 12 && ctype_xdigit($rawMac)) ? implode(':', str_split($rawMac, 2)) : (string) ($r->mac_address ?? '');
                    $macTable[] = [
                        'mac' => $fmtMac,
                        'vlan' => $r->vlan->vlan_vlan ?? null,
                        'vendor' => IpInvestigatorService::lookupOuiVendor($fmtMac),
                        'updated_at' => isset($r->updated_at) ? (string) $r->updated_at : null,
                    ];
                }
            }
        } catch (\Throwable) {
            $macTable = [];
        }

        // 4. NAC authentication info on this port
        $nacEntries = [];
        try {
            $nacRows = DB::table('ports_nac')
                ->where('port_id', (int) $port->port_id)
                ->limit(15)
                ->get(['mac_address', 'authc_status', 'authz_status', 'method', 'username', 'domain', 'vlan']);
            foreach ($nacRows as $nr) {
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
        } catch (\Throwable) {
            $nacEntries = [];
        }

        // 5. Akvorado flow attribution & top conversations on this port
        $conversations = [];
        $flowAvgBps = 0.0;
        $flowAvailable = false;
        $recordMode = RecordMode::forDevice($device);
        $portScope = RecordMode::resolvePortScope($device, $port, $recordMode, false);
        $resolved = $this->resolver->resolve($device);
        if ($resolved !== null && ! empty($resolved['ip']) && is_string($port->ifName) && trim($port->ifName) !== '') {
            $exporterIp = (string) $resolved['ip'];
            $inScope = $portScope['inInterfaces'];
            $outArg = ($portScope['outInterfaces'] !== $inScope) ? $portScope['outInterfaces'] : null;
            $dir = ! $portScope['outAvailable'] ? 'in' : 'both';
            $filter = FlowQuery::filter($exporterIp, $inScope, $dir, [], $recordMode, $outArg);
            if ($bounds !== null && isset($bounds['start'], $bounds['end'])) {
                $startTs = $bounds['start'] instanceof \DateTimeInterface ? $bounds['start']->getTimestamp() : (int) $bounds['start'];
                $endTs = $bounds['end'] instanceof \DateTimeInterface ? $bounds['end']->getTimestamp() : (int) $bounds['end'];
                $startIso = gmdate('Y-m-d\TH:i:s\Z', $startTs);
                $endIso = gmdate('Y-m-d\TH:i:s\Z', $endTs);
            } else {
                $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
                $endTs = $now->getTimestamp();
                $startDt = $now->sub(new \DateInterval('PT'.max(5, $minutes).'M'));
                $startTs = $startDt->getTimestamp();
                $endIso = $now->format('Y-m-d\TH:i:s\Z');
                $startIso = $startDt->format('Y-m-d\TH:i:s\Z');
            }
            $convLimit = $this->client->boundedLimit(12);
            try {
                $res = $this->client->postPool([
                    'line' => [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => $filter, 'dimensions' => [],
                            'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 60,
                        ],
                    ],
                    'convs' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => $filter, 'dimensions' => ['SrcAddr', 'DstAddr'],
                            'limit' => $convLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ],
                ]);
                if (! empty($res['line']['ok']) && is_array($res['line']['data'] ?? null)) {
                    $flowAvailable = true;
                    $flowAvgBps = (float) (FlowFormatter::line($res['line']['data'], 'l3bps', $minutes, $bounds !== null, $endTs, $startTs)['avg'] ?? 0.0);
                }
                if (! empty($res['convs']['ok']) && is_array($res['convs']['data'] ?? null)) {
                    $conversations = FlowFormatter::conversations($res['convs']['data'], $convLimit);
                }
            } catch (\Throwable $e) {
                Log::warning('Akvorado plugin: LAN port investigation flow query failed', ['exception_type' => get_class($e)]);
            }
        }

        $flowAttributionPct = ($peakSnmpBps > 0.0 && $flowAvailable)
            ? min(100.0, round(100.0 * $flowAvgBps / $peakSnmpBps, 1))
            : null;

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
            'duplex' => $duplex,
            'opticalDbm' => $lowestOpticalDbm,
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
            'flowAvgBps' => $flowAvgBps,
            'flowAttributionPct' => $flowAttributionPct,
            'opticalSensors' => $opticalSensors,
            'neighbors' => $neighbors,
            'macTable' => $macTable,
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
