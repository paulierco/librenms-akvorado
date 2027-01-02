<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\Port;
use Illuminate\Support\Facades\Log;

/**
 * 4.2 Broadcast, Unknown Unicast & Multicast (BUM) Troubleshooting.
 *
 * Correlates LibreNMS SNMP broadcast/multicast packet counters with Akvorado sampled
 * flows (multicast groups, broadcast destinations, mDNS, SSDP, IPv6 ND, and industrial
 * discovery protocols) and detects possible broadcast storms.
 */
if (! class_exists(RecordMode::class, false) && is_file(__DIR__.'/RecordMode.php')) {
    require_once __DIR__.'/RecordMode.php';
}

if (! class_exists(OptionalDbLookup::class, false) && is_file(__DIR__.'/OptionalDbLookup.php')) {
    require_once __DIR__.'/OptionalDbLookup.php';
}

final class BroadcastMulticastService
{
    public const STORM_WARN_PPS = 1000.0;
    public const STORM_CRIT_PPS = 5000.0;

    /** @var array<int,array{name:string,category:string}> */
    public const DISCOVERY_PORTS = [
        '5353' => ['name' => 'mDNS', 'category' => 'Local discovery'],
        '1900' => ['name' => 'SSDP / UPnP', 'category' => 'Local discovery'],
        '137' => ['name' => 'NetBIOS-NS', 'category' => 'Broadcast discovery'],
        '138' => ['name' => 'NetBIOS-DGM', 'category' => 'Broadcast discovery'],
        '67' => ['name' => 'DHCP', 'category' => 'Broadcast discovery'],
        '68' => ['name' => 'DHCP', 'category' => 'Broadcast discovery'],
        '5355' => ['name' => 'LLMNR', 'category' => 'Local discovery'],
        '34964' => ['name' => 'PROFINET-CM', 'category' => 'Industrial discovery'],
        '44818' => ['name' => 'EtherNet/IP', 'category' => 'Industrial discovery'],
        '47808' => ['name' => 'BACnet', 'category' => 'Industrial discovery'],
    ];

    public function __construct(
        private readonly AkvoradoClient $client,
        private readonly ExporterResolver $resolver,
    ) {}

    /**
     * Evaluate SNMP broadcast/multicast packet counters across device ports to flag
     * possible broadcast storms or elevated multicast flooding.
     *
     * @param list<array{port_id:int,ifName:string,ifAlias?:string,bcast_pps:float,mcast_pps:float,ucast_pps:float}> $ports
     * @return array{stormLevel:'none'|'warn'|'crit',stormPorts:list<array<string,mixed>>,topBcastPorts:list<array<string,mixed>>,topMcastPorts:list<array<string,mixed>>,summary:string}
     */
    public static function evaluateSnmpBum(array $ports): array
    {
        $stormPorts = [];
        $bcastList = [];
        $mcastList = [];
        $level = 'none';

        foreach ($ports as $p) {
            $bcast = max(0.0, (float) ($p['bcast_pps'] ?? 0.0));
            $mcast = max(0.0, (float) ($p['mcast_pps'] ?? 0.0));
            $ucast = max(0.0, (float) ($p['ucast_pps'] ?? 0.0));
            $total = $bcast + $mcast + $ucast;
            $bcastShare = $total > 0.0 ? round(100.0 * $bcast / $total, 1) : 0.0;

            $row = [
                'port_id' => (int) ($p['port_id'] ?? 0),
                'ifName' => (string) ($p['ifName'] ?? ''),
                'ifAlias' => (string) ($p['ifAlias'] ?? ''),
                'bcast_pps' => round($bcast, 1),
                'mcast_pps' => round($mcast, 1),
                'bcast_share_pct' => $bcastShare,
            ];

            if ($bcast > 0.0) {
                $bcastList[] = $row;
            }
            if ($mcast > 0.0) {
                $mcastList[] = $row;
            }

            if ($bcast >= self::STORM_CRIT_PPS || ($bcast >= self::STORM_WARN_PPS && $bcastShare >= 50.0)) {
                $level = 'crit';
                $stormPorts[] = $row + ['severity' => 'crit'];
            } elseif ($bcast >= self::STORM_WARN_PPS || ($bcast >= 250.0 && $bcastShare >= 30.0)) {
                if ($level === 'none') {
                    $level = 'warn';
                }
                $stormPorts[] = $row + ['severity' => 'warn'];
            }
        }

        usort($bcastList, static fn (array $a, array $b): int => $b['bcast_pps'] <=> $a['bcast_pps']);
        usort($mcastList, static fn (array $a, array $b): int => $b['mcast_pps'] <=> $a['mcast_pps']);
        usort($stormPorts, static fn (array $a, array $b): int => $b['bcast_pps'] <=> $a['bcast_pps']);

        $summary = match ($level) {
            'crit' => sprintf('Possible broadcast storm detected on %d port(s) exceeding %.0f pps or >50%% broadcast share.', count($stormPorts), self::STORM_CRIT_PPS),
            'warn' => sprintf('Elevated broadcast activity detected on %d port(s). Monitor for L2 loops or noisy discovery protocols.', count($stormPorts)),
            default => 'No broadcast storm detected in current LibreNMS SNMP interface counters.',
        };

        return [
            'stormLevel' => $level,
            'stormPorts' => array_slice($stormPorts, 0, 10),
            'topBcastPorts' => array_slice($bcastList, 0, 10),
            'topMcastPorts' => array_slice($mcastList, 0, 10),
            'summary' => $summary,
        ];
    }

    /**
     * Classify observed protocol/port rows into discovery protocols (mDNS, SSDP, IPv6 ND, industrial discovery).
     *
     * @param list<array{protocol:string,port:string,bps:float}> $protocolPorts
     * @return list<array{protocol:string,port:string,name:string,category:string,bps:float}>
     */
    public static function extractDiscoveryProtocols(array $protocolPorts): array
    {
        $out = [];
        $ndBps = 0.0;
        foreach ($protocolPorts as $row) {
            $proto = strtoupper(trim((string) ($row['protocol'] ?? '')));
            $port = trim((string) ($row['port'] ?? ''));
            $bps = max(0.0, (float) ($row['bps'] ?? 0.0));
            if ($bps <= 0.0) {
                continue;
            }
            if (in_array($proto, ['58', 'ICMPV6', 'IPV6-ICMP'], true)) {
                $ndBps += $bps;
                continue;
            }
            if (isset(self::DISCOVERY_PORTS[$port])) {
                $info = self::DISCOVERY_PORTS[$port];
                $out[] = [
                    'protocol' => $proto,
                    'port' => $port,
                    'name' => $info['name'],
                    'category' => $info['category'],
                    'bps' => $bps,
                ];
            }
        }
        if ($ndBps > 0.0) {
            $out[] = ['protocol' => 'ICMPv6', 'port' => 'ND', 'name' => 'IPv6 Neighbor Discovery', 'category' => 'L2/L3 discovery', 'bps' => $ndBps];
        }
        usort($out, static fn (array $a, array $b): int => $b['bps'] <=> $a['bps']);

        return array_slice($out, 0, 15);
    }

    /**
     * Run combined SNMP + Akvorado BUM analysis for a device (and optional port).
     *
     * @return array<string,mixed>
     */
    public function forDevice(Device $device, ?Port $port = null, int $minutes = 60, ?array $bounds = null): array
    {
        // 1. Collect LibreNMS SNMP broadcast/multicast/unicast counters from `ports_statistics`.
        $portMetrics = [];
        $snmpRes = OptionalDbLookup::run('bum.ports_statistics', static function () use ($device, $port): array {
            $query = \Illuminate\Support\Facades\DB::table('ports')
                ->leftJoin('ports_statistics as ps', 'ports.port_id', '=', 'ps.port_id')
                ->where('ports.device_id', (int) $device->device_id)
                ->where('ports.deleted', 0);
            if ($port !== null) {
                $query->where('ports.port_id', (int) $port->port_id);
            }

            return $query
                ->orderByRaw('(COALESCE(ps.ifInBroadcastPkts_rate, 0) + COALESCE(ps.ifOutBroadcastPkts_rate, 0)) DESC')
                ->get([
                    'ports.port_id', 'ports.ifName', 'ports.ifDescr', 'ports.ifAlias',
                    'ps.ifInBroadcastPkts_rate', 'ps.ifOutBroadcastPkts_rate',
                    'ps.ifInMulticastPkts_rate', 'ps.ifOutMulticastPkts_rate',
                    'ports.ifInUcastPkts_rate', 'ports.ifOutUcastPkts_rate',
                ])
                ->all();
        });

        $snmpAvailable = $snmpRes['ok'];
        $snmpError = $snmpRes['error'];
        $hasAnyCounter = false;
        if ($snmpAvailable) {
            foreach (($snmpRes['data'] ?? []) as $p) {
                $inB = $p->ifInBroadcastPkts_rate ?? null;
                $outB = $p->ifOutBroadcastPkts_rate ?? null;
                $inM = $p->ifInMulticastPkts_rate ?? null;
                $outM = $p->ifOutMulticastPkts_rate ?? null;
                if ($inB !== null || $outB !== null || $inM !== null || $outM !== null) {
                    $hasAnyCounter = true;
                }
                $portMetrics[] = [
                    'port_id' => (int) $p->port_id,
                    'ifName' => trim((string) ($p->ifName ?: ($p->ifDescr ?? 'Port #'.$p->port_id))),
                    'ifAlias' => trim((string) ($p->ifAlias ?? '')),
                    'bcast_pps' => max(0.0, (float) ($inB ?? 0)) + max(0.0, (float) ($outB ?? 0)),
                    'mcast_pps' => max(0.0, (float) ($inM ?? 0)) + max(0.0, (float) ($outM ?? 0)),
                    'ucast_pps' => max(0.0, (float) ($p->ifInUcastPkts_rate ?? 0)) + max(0.0, (float) ($p->ifOutUcastPkts_rate ?? 0)),
                ];
            }
        }

        if (! $snmpAvailable) {
            $snmpBum = [
                'available' => false,
                'stormLevel' => 'unavailable',
                'stormPorts' => [],
                'topBcastPorts' => [],
                'topMcastPorts' => [],
                'summary' => 'Not available: could not read broadcast/multicast counters ('.($snmpError ?? 'database error').').',
            ];
        } elseif ($portMetrics !== [] && ! $hasAnyCounter) {
            $snmpBum = [
                'available' => false,
                'stormLevel' => 'unavailable',
                'stormPorts' => [],
                'topBcastPorts' => [],
                'topMcastPorts' => [],
                'summary' => 'Not available: broadcast/multicast packet counters are not polled for these ports.',
            ];
        } else {
            $snmpBum = self::evaluateSnmpBum($portMetrics) + ['available' => true];
        }

        // 2. Query Akvorado for multicast, broadcast, and discovery protocol flows.
        $mcastGroups = [];
        $bcastFlows = [];
        $discovery = [];
        $resolved = $this->resolver->resolve($device);

        if ($resolved !== null && ! empty($resolved['ip'])) {
            $exporterIp = (string) $resolved['ip'];
            $ifName = ($port !== null && is_string($port->ifName) && trim($port->ifName) !== '') ? trim($port->ifName) : null;
            $baseFilter = FlowQuery::filter($exporterIp, $ifName, 'both', []);

            if ($bounds !== null && isset($bounds['start'], $bounds['end'])) {
                $startTs = $bounds['start'] instanceof \DateTimeInterface ? $bounds['start']->getTimestamp() : (int) $bounds['start'];
                $endTs = $bounds['end'] instanceof \DateTimeInterface ? $bounds['end']->getTimestamp() : (int) $bounds['end'];
                $startIso = gmdate('Y-m-d\TH:i:s\Z', $startTs);
                $endIso = gmdate('Y-m-d\TH:i:s\Z', $endTs);
            } else {
                $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
                $endIso = $now->format('Y-m-d\TH:i:s\Z');
                $startIso = $now->sub(new \DateInterval('PT'.max(5, $minutes).'M'))->format('Y-m-d\TH:i:s\Z');
            }

            $mcastLimit = $this->client->boundedLimit(15);
            $bcastLimit = $this->client->boundedLimit(10);
            $portLimit = $this->client->boundedLimit(50);
            $discPorts = array_values(array_filter(array_map('strval', array_keys(self::DISCOVERY_PORTS)), 'ctype_digit'));
            // Use OR equality instead of `IN (...)` so the filter works on Akvorado 2.0.0+ (IN was added in 2.4.1).
            $discFilter = $discPorts !== []
                ? '('.$baseFilter.') AND ('.implode(' OR ', array_map(static fn (string $p): string => 'DstPort = '.$p, $discPorts)).')'
                : null;

            try {
                $pool = [
                    'mcast' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => '('.$baseFilter.') AND (DstAddr << 224.0.0.0/4 OR DstAddr << ff00::/8)',
                            'dimensions' => ['SrcAddr', 'DstAddr'],
                            'limit' => $mcastLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ],
                    'bcast' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => '('.$baseFilter.') AND DstAddr = 255.255.255.255',
                            'dimensions' => ['SrcAddr', 'DstAddr'],
                            'limit' => $bcastLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ],
                    'ports' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => $baseFilter,
                            'dimensions' => ['Proto', 'DstPort'],
                            'limit' => $portLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ],
                ];
                if ($discFilter !== null) {
                    $pool['discovery'] = [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => $discFilter,
                            'dimensions' => ['Proto', 'DstPort'],
                            'limit' => $portLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ];
                }
                $res = $this->client->postPool($pool);

                if (! empty($res['mcast']['ok']) && is_array($res['mcast']['data'] ?? null)) {
                    $mcastGroups = FlowFormatter::conversations($res['mcast']['data'], $mcastLimit);
                }
                if (! empty($res['bcast']['ok']) && is_array($res['bcast']['data'] ?? null)) {
                    $bcastFlows = FlowFormatter::conversations($res['bcast']['data'], $bcastLimit);
                }
                $discRows = [];
                if (! empty($res['discovery']['ok']) && is_array($res['discovery']['data'] ?? null)) {
                    $discRows = FlowFormatter::protocolPorts($res['discovery']['data'], $portLimit);
                    // Append IPv6-ICMP/ICMPv6 ND rows from the unfiltered top-ports query since the DstPort filter skips them.
                    if (! empty($res['ports']['ok']) && is_array($res['ports']['data'] ?? null)) {
                        foreach (FlowFormatter::protocolPorts($res['ports']['data'], $portLimit) as $pRow) {
                            $pr = strtoupper(trim($pRow['protocol']));
                            if (in_array($pr, ['58', 'ICMPV6', 'IPV6-ICMP'], true)) {
                                $discRows[] = $pRow;
                            }
                        }
                    }
                } elseif (! empty($res['ports']['ok']) && is_array($res['ports']['data'] ?? null)) {
                    $discRows = FlowFormatter::protocolPorts($res['ports']['data'], $portLimit);
                }
                if ($discRows !== []) {
                    $discovery = self::extractDiscoveryProtocols($discRows);
                }
            } catch (\Throwable $e) {
                Log::warning('Akvorado plugin: BUM troubleshooting query failed', ['exception_type' => get_class($e)]);
            }
        }

        $recordMode = RecordMode::forDevice($device);
        $mayDoubleCount = $recordMode !== RecordMode::ALL;

        return [
            'ok' => true,
            'ifName' => $port !== null ? trim((string) ($port->ifName ?: ($port->ifDescr ?? ''))) : null,
            'snmp' => $snmpBum,
            'multicastFlows' => $mcastGroups,
            'broadcastFlows' => $bcastFlows,
            'discoveryProtocols' => $discovery,
            'recordMode' => $recordMode,
            'mayDoubleCount' => $mayDoubleCount,
            'doubleCountNotice' => $mayDoubleCount ? RecordMode::doubleCountNotice() : null,
            'caveat' => 'Sampled L3 flow telemetry (NetFlow/IPFIX/sFlow) may not capture L2-only ARP, unknown unicast flooding, or short broadcast bursts. Always correlate with the LibreNMS SNMP broadcast/multicast counters above.',
        ];
    }
}
