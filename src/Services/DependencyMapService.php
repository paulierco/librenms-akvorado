<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Application Dependency Mapping & Missing-Communication Detection.
 *
 * Builds a historical communication profile for a source IP, CIDR subnet, or
 * LibreNMS device and compares it against recent flow activity to classify
 * dependencies as Expected, Newly observed, or Missing communication
 * (e.g. a production machine that suddenly stopped talking to its Historian).
 */
if (! class_exists(ExporterBatchQuery::class, false) && is_file(__DIR__.'/ExporterBatchQuery.php')) {
    require_once __DIR__.'/ExporterBatchQuery.php';
}
if (! class_exists(RecordMode::class, false) && is_file(__DIR__.'/RecordMode.php')) {
    require_once __DIR__.'/RecordMode.php';
}

final class DependencyMapService
{
    public const CLASS_EXPECTED = 'expected';
    public const CLASS_NEW = 'newly_observed';
    public const CLASS_MISSING = 'missing';

    /** @var array<string,string> */
    public const CLASS_LABELS = [
        self::CLASS_EXPECTED => 'Expected',
        self::CLASS_NEW => 'Newly observed',
        self::CLASS_MISSING => 'Missing communication',
    ];

    public function __construct(
        private readonly AkvoradoClient $client,
        private readonly ExporterResolver $resolver,
        private readonly IpEnricher $enricher,
    ) {}

    /**
     * Extract (destination, protocol, port, bps) tuples from a 3-dimension Sankey payload
     * (`['DstAddr', 'Proto', 'DstPort']`).
     *
     * @param array<string,mixed> $payload
     * @return list<array{destination:string,protocol:string,port:string,ianaName:?string,bps:float}>
     */
    public static function extractDependencies(array $payload, int $limit = 60): array
    {
        if (! class_exists(PortNameResolver::class, false) && is_file(__DIR__.'/PortNameResolver.php')) {
            require_once __DIR__.'/PortNameResolver.php';
        }
        $rows = $payload['rows'] ?? [];
        $rates = $payload['xps'] ?? [];
        if (! is_array($rows) || ! is_array($rates)) {
            return [];
        }

        $agg = [];
        foreach ($rows as $i => $row) {
            if (! is_array($row) || count($row) < 3 || (int) ($payload['axis'][$i] ?? 1) !== 1) {
                continue;
            }
            $dst = trim((string) ($row[0] ?? ''));
            $rawProto = trim((string) ($row[1] ?? ''));
            $rawPort = trim((string) ($row[2] ?? ''));
            $split = PortNameResolver::splitPortLabel($rawPort);
            $port = $split['port'] ?? $rawPort;
            $ianaName = $split['ianaName'];
            $bps = is_numeric($rates[$i] ?? null) ? max(0.0, (float) $rates[$i]) : 0.0;

            if ($dst === '' || strtolower($dst) === 'other' || $bps <= 0.0) {
                continue;
            }
            if ($port === '' || $port === '0' || strtolower($port) === 'other') {
                continue;
            }

            $proto = match (strtolower($rawProto)) {
                '6', 'tcp' => 'TCP',
                '17', 'udp' => 'UDP',
                '1', 'icmp' => 'ICMP',
                '58', 'icmpv6' => 'ICMPv6',
                default => strtoupper($rawProto),
            };
            $key = $dst.'|'.$proto.'|'.$port;
            if (! isset($agg[$key])) {
                $agg[$key] = ['destination' => $dst, 'protocol' => $proto, 'port' => $port, 'ianaName' => $ianaName, 'bps' => 0.0];
            } elseif ($agg[$key]['ianaName'] === null && $ianaName !== null) {
                $agg[$key]['ianaName'] = $ianaName;
            }
            $agg[$key]['bps'] += $bps;
        }

        $list = array_values($agg);
        usort($list, static fn (array $a, array $b): int => $b['bps'] <=> $a['bps']);

        return array_slice($list, 0, max(1, min(100, $limit)));
    }

    /**
     * Identify probable server-to-client reply packets destined to an ephemeral client port
     * (>= 32768) with no recognized well-known or industrial service on that destination port.
     */
    public static function isLikelyEphemeralReply(string $protocol, string $port): bool
    {
        $proto = strtoupper(trim($protocol));
        if (! in_array($proto, ['TCP', 'UDP'], true)) {
            return false;
        }
        $p = trim($port);
        if (! ctype_digit($p) || (int) $p < 32768) {
            return false;
        }
        if (isset(OtSecurityService::OT_PORTS[$p])) {
            return false;
        }

        return FlowFormatter::serviceName($proto, $p) === null;
    }

    /**
     * Compare historical baseline dependencies against recent active dependencies to
     * classify each service relationship as Expected, Newly observed, or Missing communication.
     *
     * @param ?list<array{destination:string,protocol:string,port:string,bps:float}> $baseline Null if baseline query failed
     * @param ?list<array{destination:string,protocol:string,port:string,bps:float}> $recent Null if recent query failed
     * @param float $minBps Minimum bitrate noise floor
     * @return array{
     *     dependencies:list<array<string,mixed>>,
     *     expectedCount:int,
     *     newCount:int,
     *     missingCount:int,
     *     filteredReplyCount:int,
     *     baselineAvailable:bool,
     *     recentAvailable:bool
     * }
     */
    public static function classifyDependencies(
        ?array $baseline,
        ?array $recent,
        float $minBps = 10_000.0,
        int $recentMinutes = 60,
        bool $includeEphemeralReplies = false
    ): array {
        $filteredReplyCount = 0;
        $baseMap = [];
        if ($baseline !== null) {
            foreach ($baseline as $row) {
                if (! $includeEphemeralReplies && self::isLikelyEphemeralReply((string) $row['protocol'], (string) $row['port'])) {
                    $filteredReplyCount++;
                    continue;
                }
                $k = $row['destination'].'|'.$row['protocol'].'|'.$row['port'];
                $baseMap[$k] = $row;
            }
        }

        $recentMap = [];
        if ($recent !== null) {
            foreach ($recent as $row) {
                if (! $includeEphemeralReplies && self::isLikelyEphemeralReply((string) $row['protocol'], (string) $row['port'])) {
                    $filteredReplyCount++;
                    continue;
                }
                $k = $row['destination'].'|'.$row['protocol'].'|'.$row['port'];
                $recentMap[$k] = $row;
            }
        }

        $allKeys = array_unique(array_merge(array_keys($baseMap), array_keys($recentMap)));
        $deps = [];
        $expectedCount = 0;
        $newCount = 0;
        $missingCount = 0;

        foreach ($allKeys as $k) {
            $b = $baseMap[$k] ?? null;
            $r = $recentMap[$k] ?? null;
            $baseBps = $b !== null ? (float) $b['bps'] : 0.0;
            $recBps = $r !== null ? (float) $r['bps'] : 0.0;
            if (max($baseBps, $recBps) < $minBps) {
                continue;
            }

            $ref = $r ?? $b;
            $dst = (string) $ref['destination'];
            $proto = (string) $ref['protocol'];
            $port = (string) $ref['port'];
            $ianaName = is_string($r['ianaName'] ?? null)
                ? $r['ianaName']
                : (is_string($b['ianaName'] ?? null) ? $b['ianaName'] : null);
            if (! class_exists(PortNameResolver::class, false) && is_file(__DIR__.'/PortNameResolver.php')) {
                require_once __DIR__.'/PortNameResolver.php';
            }
            $resolved = PortNameResolver::resolve($proto, $port, $ianaName);
            $service = $resolved['name'];

            if ($baseline === null) {
                $class = self::CLASS_EXPECTED;
                $lastSeen = 'Active (baseline unavailable)';
                $expectedCount++;
            } elseif ($recent === null) {
                $class = self::CLASS_EXPECTED;
                $lastSeen = 'Baseline only (recent query unavailable)';
                $expectedCount++;
            } elseif ($b !== null && $r !== null) {
                $class = self::CLASS_EXPECTED;
                $lastSeen = 'Active in last '.$recentMinutes.'m';
                $expectedCount++;
            } elseif ($b === null && $r !== null) {
                $class = self::CLASS_NEW;
                $lastSeen = 'Now';
                $newCount++;
            } else {
                $class = self::CLASS_MISSING;
                $lastSeen = 'Absent for >'.$recentMinutes.'m';
                $missingCount++;
            }

            $deps[] = [
                'key' => $k,
                'destination' => $dst,
                'protocol' => $proto,
                'port' => $port,
                'ianaName' => $ianaName,
                'service' => $service,
                'service_name' => $service,
                'service_name_source' => $resolved['source'],
                'serviceTooltip' => $resolved['tooltip'],
                'serviceAlternatives' => $resolved['alternatives'],
                'serviceLabel' => PortNameResolver::formatPortLabel($proto, $port, $service),
                'typicalBps' => $baseBps > 0.0 ? $baseBps : $recBps,
                'recentBps' => $recBps,
                'lastSeen' => $lastSeen,
                'classification' => $class,
                'classificationLabel' => self::CLASS_LABELS[$class],
            ];
        }

        // Order: Missing communication first, then Newly observed, then Expected (by bitrate desc).
        $order = [self::CLASS_MISSING => 0, self::CLASS_NEW => 1, self::CLASS_EXPECTED => 2];
        usort($deps, static function (array $a, array $b) use ($order): int {
            $oa = $order[$a['classification']] ?? 9;
            $ob = $order[$b['classification']] ?? 9;
            if ($oa !== $ob) {
                return $oa <=> $ob;
            }

            return $b['typicalBps'] <=> $a['typicalBps'];
        });

        return [
            'dependencies' => array_slice($deps, 0, 50),
            'expectedCount' => $expectedCount,
            'newCount' => $newCount,
            'missingCount' => $missingCount,
            'filteredReplyCount' => $filteredReplyCount,
            'baselineAvailable' => $baseline !== null,
            'recentAvailable' => $recent !== null,
        ];
    }

    /**
     * Resolve a source target (IP, CIDR subnet, or LibreNMS device hostname/ID) and build
     * its historical application dependency map across authorized exporters.
     *
     * @return array<string,mixed>
     */
    public function profile(
        User $viewer,
        string $rawTarget,
        int $recentMinutes = 60,
        int $baselineDays = 7,
        ?int $locationId = null,
        ?int $groupId = null,
        bool $includeEphemeralReplies = false
    ): array {
        $trimmed = trim($rawTarget);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Enter a source IP address, CIDR subnet, or LibreNMS device hostname.');
        }

        $recentMinutes = in_array($recentMinutes, [15, 30, 60, 180, 360], true) ? $recentMinutes : 60;
        $baselineDays = in_array($baselineDays, [1, 3, 7, 14], true) ? $baselineDays : 7;

        // Resolve source target: IP / CIDR directly, or look up authorized LibreNMS device hostname/ID.
        $srcFilterValue = null;
        $targetDisplay = $trimmed;
        $resolvedDevice = null;

        if (IpEnricher::normalizeIp($trimmed) !== null) {
            $srcFilterValue = IpEnricher::normalizeIp($trimmed);
            $targetDisplay = $srcFilterValue;
        } elseif (str_contains($trimmed, '/')) {
            $parsed = IpInvestigatorService::parseTarget($trimmed);
            $srcFilterValue = $parsed['value'];
            $targetDisplay = $parsed['display'];
        } else {
            $devQuery = Device::query()->hasAccess($viewer);
            if (ctype_digit($trimmed)) {
                $devQuery->where('device_id', (int) $trimmed);
            } else {
                $devQuery->where(static function ($q) use ($trimmed): void {
                    $q->where('hostname', $trimmed)->orWhere('display', $trimmed);
                });
            }
            $dev = $devQuery->first(['device_id', 'hostname', 'display', 'ip', 'location_id']);
            if ($dev === null) {
                throw new InvalidArgumentException('Target must be a valid IPv4/IPv6 address, CIDR subnet, or an authorized LibreNMS device hostname.');
            }
            $devIp = IpEnricher::normalizeIp($dev->ip ?? $dev->hostname ?? null);
            if ($devIp === null) {
                throw new InvalidArgumentException('Could not determine a valid IP address for device "'.$trimmed.'".');
            }
            $srcFilterValue = $devIp;
            $targetDisplay = trim((string) ($dev->display ?: $dev->hostname)).' ('.$devIp.')';
            $resolvedDevice = ['device_id' => (int) $dev->device_id, 'name' => trim((string) ($dev->display ?: $dev->hostname))];
        }

        // Collect ALL authorized exporter IPs in scope (chunked; no 500 or 50 limit).
        $deviceQuery = Device::query()->where('disabled', 0)->hasAccess($viewer);
        DeviceScope::applyToDeviceQuery($deviceQuery, $locationId, $groupId, null, null);
        $exporterIps = [];
        $exporterEntries = [];
        $deviceQuery
            ->select(['device_id', 'hostname', 'ip', 'sysName'])
            ->orderBy('device_id')
            ->chunkById(500, function ($devices) use ($viewer, &$exporterIps, &$exporterEntries): void {
                foreach ($devices as $d) {
                    if (! Gate::forUser($viewer)->allows('view', $d)) {
                        continue;
                    }
                    $res = $this->resolver->resolve($d);
                    if ($res !== null && ! empty($res['ip'])) {
                        $ipStr = (string) $res['ip'];
                        if (! isset($exporterEntries[$ipStr])) {
                            $exporterIps[] = $ipStr;
                            $exporterEntries[$ipStr] = ['ip' => $ipStr, 'device_id' => (int) $d->device_id];
                        }
                    }
                }
            }, 'device_id');
        $exporterIps = array_values(array_unique($exporterIps));
        if ($exporterIps === []) {
            return ['ok' => false, 'message' => ExporterBatchQuery::NO_SWITCH_MESSAGE, 'totalExporters' => 0, 'includedExporters' => 0];
        }

        $selectedEntries = array_values($exporterEntries);
        $modesByIp = RecordMode::modesByExporterIp($selectedEntries);
        $mayDoubleCount = $modesByIp !== [];
        $scopeFilter = FlowQuery::multiExporterFilter($exporterIps, [], $modesByIp);
        $isCidrTarget = str_contains($srcFilterValue, '/');
        $measuredAt = null;
        $measuredAtLabel = null;
        $measurementMode = $isCidrTarget ? 'cidr_sum' : 'single_switch';
        $observingExporters = [];
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $endIso = $now->format('Y-m-d\TH:i:s\Z');
        $recentStartDt = $now->sub(new \DateInterval('PT'.$recentMinutes.'M'));
        $recentStartIso = $recentStartDt->format('Y-m-d\TH:i:s\Z');
        $baseStartIso = $recentStartDt->sub(new \DateInterval('P'.$baselineDays.'D'))->format('Y-m-d\TH:i:s\Z');

        $measureExporterIps = $exporterIps;
        $measureModesByIp = $modesByIp;
        if (! $isCidrTarget && count($exporterIps) > 1) {
            try {
                $expLimit = $this->client->boundedLimit(25);
                $probeRes = ExporterBatchQuery::pool($this->client, [
                    'exps' => [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $recentStartIso, 'end' => $endIso,
                            'filter' => '('.$scopeFilter.') AND SrcAddr = '.$srcFilterValue,
                            'dimensions' => ['ExporterAddress'],
                            'limit' => $expLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 6,
                        ],
                    ],
                ], $scopeFilter, $exporterIps, $modesByIp);
                if (! empty($probeRes['exps']['ok']) && is_array($probeRes['exps']['data'] ?? null)) {
                    $metaByCanon = [];
                    foreach ($selectedEntries as $se) {
                        $c = ExporterResolver::canonicalIp((string) $se['ip']);
                        if ($c !== null) {
                            $metaByCanon[$c] = $se;
                        }
                    }
                    foreach (FlowFormatter::rankings($probeRes['exps']['data'], 'l3bps', $expLimit, 'ExporterAddress', $now->getTimestamp(), $recentStartDt->getTimestamp()) as $row) {
                        if (! empty($row['isOther']) || (float) ($row['value'] ?? 0) <= 0.0) {
                            continue;
                        }
                        $c = ExporterResolver::canonicalIp((string) $row['label']);
                        $m = $c !== null ? ($metaByCanon[$c] ?? null) : null;
                        if ($c === null || $m === null) {
                            continue;
                        }
                        $observingExporters[] = [
                            'ip' => $m['ip'],
                            'value' => (float) $row['value'],
                            'device_id' => $m['device_id'],
                        ];
                    }
                    usort($observingExporters, static fn (array $a, array $b): int => $b['value'] <=> $a['value']);
                    if ($observingExporters !== []) {
                        $topExp = $observingExporters[0];
                        $chosenIp = (string) $topExp['ip'];
                        $chosenMode = $modesByIp[$chosenIp] ?? RecordMode::ALL;
                        $measureExporterIps = [$chosenIp];
                        $measureModesByIp = $chosenMode !== RecordMode::ALL ? [$chosenIp => $chosenMode] : [];
                        $mayDoubleCount = $chosenMode === RecordMode::ALL;
                        $measuredAt = [
                            'device_id' => $topExp['device_id'],
                            'ip' => $chosenIp,
                            'record_mode' => $chosenMode,
                            'reason' => 'this switch sees the most traffic of this device',
                        ];
                        $measuredAtLabel = sprintf('Measured at %s (this switch sees the most traffic of this device)', $chosenIp);
                    }
                }
            } catch (\Throwable) {
                $measurementMode = 'all_switches';
            }
        }

        $measureScopeFilter = FlowQuery::multiExporterFilter($measureExporterIps, [], $measureModesByIp);
        $fullFilter = '('.$measureScopeFilter.') AND SrcAddr = '.$srcFilterValue;

        $depLimit = $this->client->boundedLimit(60);

        $cacheTtl = max(30, min(300, (int) config('akvorado-flow.cache_seconds', 60)));
        $cacheKey = 'akvorado-flow-v0346-deps:'.hash('sha256', json_encode([
            'url' => (string) config('akvorado-flow.url', ''),
            'filter' => $fullFilter,
            'recent' => $recentMinutes,
            'baseDays' => $baselineDays,
            'limit' => $depLimit,
        ]));

        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                $raw = $cached;
            } else {
                $res = ExporterBatchQuery::pool($this->client, [
                    'baseline' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $baseStartIso, 'end' => $recentStartIso,
                            'filter' => $fullFilter, 'dimensions' => ['DstAddr', 'Proto', 'DstPort'],
                            'limit' => $depLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ],
                    'recent' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $recentStartIso, 'end' => $endIso,
                            'filter' => $fullFilter, 'dimensions' => ['DstAddr', 'Proto', 'DstPort'],
                            'limit' => $depLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ],
                ], $measureScopeFilter, $measureExporterIps, $measureModesByIp);
                $raw = [
                    'baseline' => ! empty($res['baseline']['ok']) ? $res['baseline']['data'] : null,
                    'recent' => ! empty($res['recent']['ok']) ? $res['recent']['data'] : null,
                ];
                $ttl = in_array(null, $raw, true) ? AnomalyDetectionService::NEGATIVE_CACHE_TTL : $cacheTtl;
                if ($ttl > 0) {
                    Cache::put($cacheKey, $raw, $ttl);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: dependency map query failed', ['exception_type' => get_class($e)]);

            return ['ok' => false, 'message' => 'Could not reach Akvorado for application dependency mapping.'];
        }

        if ($raw['baseline'] === null && $raw['recent'] === null) {
            return ['ok' => false, 'message' => 'Akvorado dependency queries failed (both historical baseline and recent queries returned errors).'];
        }

        $baseRows = $raw['baseline'] !== null ? self::extractDependencies($raw['baseline'], $depLimit) : null;
        $recentRows = $raw['recent'] !== null ? self::extractDependencies($raw['recent'], $depLimit) : null;

        $classified = self::classifyDependencies($baseRows, $recentRows, 10_000.0, $recentMinutes, $includeEphemeralReplies);

        // B8: verify candidate "newly_observed" (in baseline) and "missing" (in recent) rows with
        // targeted queries (points >= 5) so top-N rank shifts never cause false positives.
        if ($baseRows !== null && $recentRows !== null) {
            $verifyReqs = [];
            $verifyMeta = [];
            foreach ($classified['dependencies'] as $idx => $dep) {
                if (count($verifyReqs) >= 16) {
                    break;
                }
                $cls = $dep['classification'] ?? '';
                if (! in_array($cls, [self::CLASS_NEW, self::CLASS_MISSING], true)) {
                    continue;
                }
                $dst = (string) ($dep['destination'] ?? '');
                $pNum = (string) ($dep['port'] ?? '');
                $pr = strtoupper((string) ($dep['protocol'] ?? ''));
                if (filter_var($dst, FILTER_VALIDATE_IP) === false || ! ctype_digit($pNum)) {
                    continue;
                }
                $prClause = match ($pr) {
                    'TCP' => ' AND Proto = 6',
                    'UDP' => ' AND Proto = 17',
                    default => '',
                };
                $checkStart = $cls === self::CLASS_NEW ? $baseStartIso : $recentStartIso;
                $checkEnd = $cls === self::CLASS_NEW ? $recentStartIso : $endIso;
                $rk = 'dep::'.$idx;
                $verifyMeta[$rk] = ['idx' => $idx, 'cls' => $cls];
                $verifyReqs[$rk] = [
                    'endpoint' => 'graph/line',
                    'payload' => [
                        'start' => $checkStart,
                        'end' => $checkEnd,
                        'filter' => '('.$fullFilter.') AND DstAddr = '.$dst.$prClause.' AND DstPort = '.(int) $pNum,
                        'dimensions' => [],
                        'limit' => 1,
                        'limitType' => 'avg',
                        'units' => 'l3bps',
                        'points' => 5,
                    ],
                ];
            }

            if ($verifyReqs !== []) {
                try {
                    $vRes = $this->client->postPool($verifyReqs);
                    foreach ($verifyMeta as $rk => $meta) {
                        $idx = $meta['idx'];
                        $r = $vRes[$rk] ?? null;
                        if (! is_array($r) || empty($r['ok']) || ! is_array($r['data'] ?? null)) {
                            $classified['dependencies'][$idx]['verified'] = false;
                            $classified['dependencies'][$idx]['verification_note'] = 'Not verified';
                            continue;
                        }
                        $seen = false;
                        foreach (AnomalyDetectionService::extractLinePoints($r['data']) as $pt) {
                            if ($pt['value'] > 0.0) {
                                $seen = true;
                                break;
                            }
                        }
                        $classified['dependencies'][$idx]['verified'] = true;
                        if ($seen) {
                            $classified['dependencies'][$idx]['classification'] = self::CLASS_EXPECTED;
                            $classified['dependencies'][$idx]['classificationLabel'] = self::CLASS_LABELS[self::CLASS_EXPECTED];
                            $classified['dependencies'][$idx]['lastSeen'] = 'Confirmed via targeted check';
                        }
                    }
                } catch (\Throwable) {
                    foreach ($verifyMeta as $meta) {
                        $classified['dependencies'][$meta['idx']]['verified'] = false;
                        $classified['dependencies'][$meta['idx']]['verification_note'] = 'Not verified';
                    }
                }
            }

            // Recompute counts and mark any unverified new/missing rows beyond cap.
            $expectedCnt = 0;
            $newCnt = 0;
            $missingCnt = 0;
            foreach ($classified['dependencies'] as $idx => $dep) {
                $cls = $dep['classification'] ?? '';
                if (in_array($cls, [self::CLASS_NEW, self::CLASS_MISSING], true) && ! isset($dep['verified'])) {
                    $classified['dependencies'][$idx]['verified'] = false;
                    $classified['dependencies'][$idx]['verification_note'] = 'Not verified';
                }
                if ($cls === self::CLASS_EXPECTED) {
                    $expectedCnt++;
                } elseif ($cls === self::CLASS_NEW) {
                    $newCnt++;
                } elseif ($cls === self::CLASS_MISSING) {
                    $missingCnt++;
                }
            }
            $classified['expectedCount'] = $expectedCnt;
            $classified['newCount'] = $newCnt;
            $classified['missingCount'] = $missingCnt;
        }

        $dstIps = array_values(array_unique(array_column($classified['dependencies'], 'destination')));
        $ipDevices = $this->enricher->resolve($dstIps, $viewer, $locationId);

        return [
            'ok' => true,
            'partialNotice' => ExporterBatchQuery::noticeFor($raw),
            'targetDisplay' => $targetDisplay,
            'sourceFilter' => $srcFilterValue,
            'resolvedDevice' => $resolvedDevice,
            'recentMinutes' => $recentMinutes,
            'baselineDays' => $baselineDays,
            'queryLimit' => $depLimit,
            'totalExporters' => count($exporterIps),
            'includedExporters' => count($selectedEntries),
            'truncated' => (is_array($baseRows) && count($baseRows) >= $depLimit) || (is_array($recentRows) && count($recentRows) >= $depLimit),
            'dependencies' => $classified['dependencies'],
            'expectedCount' => $classified['expectedCount'],
            'newCount' => $classified['newCount'],
            'filteredReplyCount' => $classified['filteredReplyCount'],
            'includeEphemeral' => $includeEphemeralReplies,
            'missingCount' => $classified['missingCount'],
            'baselineAvailable' => $classified['baselineAvailable'],
            'recentAvailable' => $classified['recentAvailable'],
            'ipDevices' => $ipDevices,
            'measurementMode' => $measurementMode,
            'measuredAt' => $measuredAt,
            'measuredAtLabel' => $measuredAtLabel,
            'observingExporters' => $observingExporters,
            'mayDoubleCount' => $mayDoubleCount,
            'doubleCountNotice' => $mayDoubleCount ? RecordMode::doubleCountNotice() : null,
            'generatedAt' => $now->format('Y-m-d H:i').' UTC',
        ];
    }
}
