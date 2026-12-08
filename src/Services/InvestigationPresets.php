<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

/**
 * Schema-aware one-click investigation presets and port-based application
 * category / packet-size / scanning-heuristic helpers.
 */
final class InvestigationPresets
{
    /**
     * Build schema-safe one-click investigation presets for a device/port view.
     *
     * @param array<string,string> $advertisedDimensions Keyed by dimension name (from FlowQuery::dimensionOptions)
     * @return list<array{id:string,label:string,description:string,params:array<string,string|int>,route?:string}>
     */
    public static function forDevice(array $advertisedDimensions, bool $hasLagMembers = false): array
    {
        $has = static fn (string $dim): bool => isset($advertisedDimensions[$dim]);

        $presets = [
            [
                'id' => 'high-bandwidth',
                'label' => 'High bandwidth',
                'description' => 'Peak L3 bitrate ranked by top sources over 1h',
                'params' => ['period' => 60, 'metric' => 'l3bps', 'dimension' => 'SrcAddr', 'limit_type' => 'max'],
            ],
            [
                'id' => 'elephant-flows',
                'label' => 'Elephant flows',
                'description' => 'Sustained high-volume conversations over 1h',
                'params' => ['period' => 60, 'metric' => 'l3bps', 'dimension' => 'SrcAddr', 'limit_type' => 'avg', 'section' => 'flows'],
            ],
            [
                'id' => 'mice-bursts',
                'label' => 'Mice & scan bursts',
                'description' => 'Flow-rate (fps) bursts over 15m to spot scans and connection storms',
                'params' => ['period' => 15, 'metric' => 'fps', 'dimension' => 'SrcAddr', 'limit_type' => 'max'],
            ],
            [
                'id' => 'dns',
                'label' => 'DNS analysis',
                'description' => 'Destination port 53 traffic by source IP',
                'params' => ['period' => 60, 'metric' => 'l3bps', 'dimension' => 'SrcAddr', 'dst_port' => '53'],
            ],
            [
                'id' => 'backup',
                'label' => 'Backup / SMB',
                'description' => 'SMB/file-transfer traffic (port 445) over 6h',
                'params' => ['period' => 360, 'metric' => 'l3bps', 'dimension' => 'SrcAddr', 'dst_port' => '445'],
            ],
            [
                'id' => 'multicast',
                'label' => 'Multicast (OT)',
                'description' => 'IPv4 multicast groups (224.0.0.0/4) by destination group',
                'params' => ['period' => 60, 'metric' => 'l3bps', 'dimension' => 'DstAddr', 'dst' => '224.0.0.0/4'],
            ],
            [
                'id' => 'voice-video',
                'label' => 'Voice & video',
                'description' => 'UDP real-time traffic grouped by DSCP or destination port',
                'params' => array_filter([
                    'period' => 60,
                    'metric' => 'l3bps',
                    'proto' => '17',
                    'dimension' => $has('Dscp') ? 'Dscp' : 'DstPort',
                ]),
            ],
        ];

        if ($has('OutIfBoundary') || $has('DstAS') || $has('DstCountry')) {
            $egressParams = [
                'period' => 60,
                'metric' => 'l3bps',
                'dimension' => $has('DstAS') ? 'DstAS' : ($has('DstCountry') ? 'DstCountry' : 'DstAddr'),
            ];
            if ($has('OutIfBoundary')) {
                $egressParams['out_boundary'] = 'external';
            }
            $presets[] = [
                'id' => 'internet-egress',
                'label' => 'Internet egress',
                'description' => 'External-boundary egress traffic by destination AS / country',
                'params' => $egressParams,
            ];
        }

        if ($has('Dscp')) {
            $presets[] = [
                'id' => 'qos',
                'label' => 'QoS / DSCP',
                'description' => 'Traffic grouped by DSCP marking classes',
                'params' => ['period' => 60, 'metric' => 'l3bps', 'dimension' => 'Dscp'],
            ];
        }

        if ($has('TCPFlags')) {
            $presets[] = [
                'id' => 'tcp-flags',
                'label' => 'TCP flags',
                'description' => 'TCP SYN/ACK/RST/FIN distribution (fps)',
                'params' => ['period' => 60, 'metric' => 'fps', 'proto' => '6', 'dimension' => 'TCPFlags'],
            ];
        }

        if ($has('EType')) {
            $presets[] = [
                'id' => 'ipv4-vs-ipv6',
                'label' => 'IPv4 vs IPv6',
                'description' => 'EtherType adoption breakdown over 24h',
                'params' => ['period' => 1440, 'metric' => 'l3bps', 'dimension' => 'EType'],
            ];
        }

        if ($hasLagMembers) {
            $presets[] = [
                'id' => 'lag-imbalance',
                'label' => 'LAG imbalance',
                'description' => 'Per-member LAG load distribution and N-1 capacity',
                'params' => ['section' => 'lag-analysis'],
            ];
        }

        return $presets;
    }

    /**
     * Group port-breakdown entries into high-level application categories (port-based estimate).
     *
     * @param list<array{label:string,value:float,service:?string,proto:?string,port:string}> $portBreakdown
     * @return list<array{category:string,bps:float,share_pct:float}>
     */
    public static function applicationCategories(array $portBreakdown): array
    {
        $totals = [];
        $sum = 0.0;
        foreach ($portBreakdown as $row) {
            $bps = max(0.0, (float) ($row['value'] ?? 0.0));
            if ($bps <= 0.0) {
                continue;
            }
            $port = trim((string) ($row['port'] ?? ''));
            $cat = self::categoryForPort($port);
            $totals[$cat] = ($totals[$cat] ?? 0.0) + $bps;
            $sum += $bps;
        }
        arsort($totals, SORT_NUMERIC);
        $out = [];
        foreach ($totals as $cat => $bps) {
            $out[] = [
                'category' => $cat,
                'bps' => $bps,
                'share_pct' => $sum > 0.0 ? round(100.0 * $bps / $sum, 1) : 0.0,
            ];
        }

        return $out;
    }

    /** Map a destination port to a high-level application category (estimate, not DPI). */
    public static function categoryForPort(string $port): string
    {
        return match ($port) {
            '102', '502', '1883', '2222', '2404', '4840', '8883', '20000', '34962', '34963', '34964', '44818', '47808' => 'Industrial / OT',
            '445', '873', '2049', '3260' => 'Backup & File Transfer',
            '5060', '5061', '16384', '3478', '3479' => 'Voice & Video',
            '22', '23', '161', '162', '514', '3389', '5900' => 'Management & Remote Access',
            '53', '67', '68', '123', '179', '389', '636', '1812', '1813' => 'Core Infrastructure',
            '80', '443', '8080', '8443', '25', '465', '587', '993', '995', '1433', '1521', '3306', '5432' => 'Business & Web',
            default => 'Other / Ephemeral',
        };
    }

    /**
     * Compute average packet size (bytes) from L3 bitrate and packet rate,
     * classifying traffic profile as Mice/Small-Packet, Balanced, or Elephant/Bulk.
     *
     * @return array{bytes:?float,profile:string}
     */
    public static function packetSizeProfile(float $avgBps, float $avgPps): array
    {
        if ($avgBps <= 0.0 || $avgPps <= 0.0) {
            return ['bytes' => null, 'profile' => 'Unavailable'];
        }
        $bytes = round(($avgBps / 8.0) / $avgPps, 0);
        $profile = match (true) {
            $bytes < 250.0 => 'Small-packet / Mice-heavy',
            $bytes >= 1000.0 => 'Large-packet / Bulk-heavy',
            default => 'Mixed packet profile',
        };

        return ['bytes' => $bytes, 'profile' => $profile];
    }
}
