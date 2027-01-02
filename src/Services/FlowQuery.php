<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use InvalidArgumentException;

if (! class_exists(RecordMode::class, false) && is_file(__DIR__.'/RecordMode.php')) {
    require_once __DIR__.'/RecordMode.php';
}

/** Query builder; inputs are validated and no raw user filter reaches Akvorado. */
final class FlowQuery
{
    public const CONVERSATION_RECHECK_LIMIT = 8;
    public const CONVERSATION_RANK_LIMIT = 24;
    public const DETAILED_FLOW_LIMIT = 25;
    public const CONVERSATION_IF_LIMIT = 30;
    public const IP_IF_LIMIT = 50;
    public const MAP_RANK_LIMIT = 14;

    private const BASE_DIMENSIONS = ['SrcAddr' => 'Source IP', 'DstAddr' => 'Destination IP', 'DstPort' => 'Destination port', 'SrcAS' => 'Source AS'];
    private const OPTIONAL_DIMENSIONS = [
        'SrcPort' => 'Source port',
        'Proto' => 'Protocol',
        'EType' => 'EtherType (IPv4 / IPv6)',
        'InIfName' => 'Input interface',
        'OutIfName' => 'Output interface',
        'DstAS' => 'Destination AS',
        'SrcCountry' => 'Source country',
        'DstCountry' => 'Destination country',
        'InIfBoundary' => 'Ingress boundary',
        'OutIfBoundary' => 'Egress boundary',
        'InIfConnectivity' => 'Ingress connectivity',
        'OutIfConnectivity' => 'Egress connectivity',
        'InIfDescription' => 'Ingress interface description',
        'OutIfDescription' => 'Egress interface description',
        'InIfProvider' => 'Ingress provider',
        'OutIfProvider' => 'Egress provider',
        'NextHop' => 'Next hop',
        'BGPNextHop' => 'BGP next hop',
        'ASPath' => 'BGP AS path',
        'BGPCommunities' => 'BGP communities',
        'TCPFlags' => 'TCP flags',
        'ForwardingStatus' => 'Forwarding status',
        'Dscp' => 'QoS / DSCP',
        'IPTTL' => 'IP TTL',
        'SrcNetPrefix' => 'Reported source prefix',
        'DstNetPrefix' => 'Reported destination prefix',
        'SrcVlan' => 'Source VLAN',
        'DstVlan' => 'Destination VLAN',
        'SrcMAC' => 'Source MAC',
        'DstMAC' => 'Destination MAC',
    ];
    private const L2_FIELDS = ['src_vlan' => 'SrcVlan', 'dst_vlan' => 'DstVlan', 'src_mac' => 'SrcMAC', 'dst_mac' => 'DstMAC'];
    private const OPTIONAL_ENRICHMENT_FIELDS = [
        'src_port' => ['dimension' => 'SrcPort', 'label' => 'Src port'],
        'etype' => ['dimension' => 'EType', 'label' => 'EtherType'],
        'dst_as' => ['dimension' => 'DstAS', 'label' => 'Destination AS'],
        'src_country' => ['dimension' => 'SrcCountry', 'label' => 'Source country'],
        'dst_country' => ['dimension' => 'DstCountry', 'label' => 'Destination country'],
        'in_boundary' => ['dimension' => 'InIfBoundary', 'label' => 'Ingress boundary'],
        'out_boundary' => ['dimension' => 'OutIfBoundary', 'label' => 'Egress boundary'],
        'next_hop' => ['dimension' => 'NextHop', 'label' => 'Next hop'],
        'dscp' => ['dimension' => 'Dscp', 'label' => 'DSCP'],
        'ip_ttl' => ['dimension' => 'IPTTL', 'label' => 'IP TTL'],
    ];
    private const LIMIT_TYPES = [
        'avg' => 'Average (sustained)',
        'max' => 'Peak burst (max)',
        'last' => 'Latest bucket',
    ];

    public static function filter(
        string $ip,
        string|array|null $interfaceName = null,
        string $direction = 'both',
        array $focus = [],
        string $recordMode = RecordMode::ALL,
        string|array|null $outInterfaceName = null
    ): string {
        if (! filter_var($ip, FILTER_VALIDATE_IP)) { throw new InvalidArgumentException('Invalid exporter address'); }
        $mode = RecordMode::normalize($recordMode);
        $filter = 'ExporterAddress = '.$ip;
        if ($interfaceName !== null) {
            // Only names discovered through LibreNMS may enter multi-interface
            // mode. Each name is still validated/escaped independently.
            $names = is_array($interfaceName) ? $interfaceName : [$interfaceName];
            if (count($names) < 1 || count($names) > 13) {
                throw new InvalidArgumentException('Invalid interface count');
            }
            $quoted = self::quotedInterfaces($names);
            $in = array_map(static fn ($q) => 'InIfName = '.$q, $quoted);
            $inExpr = count($in) === 1 ? $in[0] : '('.implode(' OR ', $in).')';

            $outNames = $outInterfaceName !== null
                ? (is_array($outInterfaceName) ? $outInterfaceName : [$outInterfaceName])
                : $names;
            if (count($outNames) < 1 || count($outNames) > 13) {
                throw new InvalidArgumentException('Invalid interface count');
            }
            $outQuoted = ($outInterfaceName === null) ? $quoted : self::quotedInterfaces($outNames);
            $out = array_map(static fn ($q) => 'OutIfName = '.$q, $outQuoted);
            $outExpr = count($out) === 1 ? $out[0] : '('.implode(' OR ', $out).')';

            if ($mode === RecordMode::LEAVING) {
                $part = match ($direction) {
                    'in' => $inExpr,
                    'out' => '(InIfName = "" AND '.$outExpr.')',
                    'both' => '('.$inExpr.' OR (InIfName = "" AND '.$outExpr.'))',
                    default => throw new InvalidArgumentException('Invalid direction'),
                };
            } elseif ($mode === RecordMode::ENTERING) {
                $part = match ($direction) {
                    'in' => $inExpr,
                    'out' => '(InIfName != "" AND '.$outExpr.')',
                    'both' => '(InIfName != "" AND ('.implode(' OR ', [...$in, ...$out]).'))',
                    default => throw new InvalidArgumentException('Invalid direction'),
                };
            } else {
                $part = match ($direction) {
                    'in' => $inExpr,
                    'out' => $outExpr,
                    'both' => '('.implode(' OR ', [...$in, ...$out]).')',
                    default => throw new InvalidArgumentException('Invalid direction'),
                };
            }
            $filter .= ' AND '.$part;
        } else {
            if ($direction !== 'both') { throw new InvalidArgumentException('Direction requires port'); }
            if ($mode === RecordMode::LEAVING) {
                $filter .= ' AND InIfName = ""';
            } elseif ($mode === RecordMode::ENTERING) {
                $filter .= ' AND InIfName != ""';
            }
        }
        foreach (self::focusClauses($focus) as $clause) {
            $filter .= ' AND '.$clause;
        }
        return $filter;
    }

    public static function validInterfaceName(mixed $name): bool
    {
        return is_string($name) && $name !== '' && strlen($name) <= 255
            && ! preg_match('/[\x00-\x1F\x7F]/', $name);
    }

    /** @return list<string> */
    private static function quotedInterfaces(array $names): array
    {
        $quoted = [];
        foreach ($names as $name) {
            if (! self::validInterfaceName($name)) {
                throw new InvalidArgumentException('Invalid interface name');
            }
            $quoted[] = '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $name).'"';
        }
        if (count(array_unique($quoted)) !== count($quoted)) {
            throw new InvalidArgumentException('Duplicate interface name');
        }

        return $quoted;
    }

    /** Validate user-controlled traffic filters; raw_filter is only allowed when explicitly enabled and server-validated. */
    public static function focus(array $input): array
    {
        $result = [];
        foreach (['src', 'dst', 'host', 'exclude_host'] as $field) {
            $value = $input[$field] ?? null;
            if ($value === null || $value === '') { continue; }
            if (! is_string($value) || ($address = self::addressOrPrefix($value)) === null) {
                throw new InvalidArgumentException('Invalid '.$field.' IP address or CIDR');
            }
            $result[$field] = $address;
        }
        if (isset($input['next_hop']) && $input['next_hop'] !== '') {
            $nh = $input['next_hop'];
            if (! is_string($nh) || ! filter_var(trim($nh), FILTER_VALIDATE_IP)) {
                throw new InvalidArgumentException('Invalid next_hop IP address');
            }
            $result['next_hop'] = trim($nh);
        }
        $portFields = ['src_port', 'dst_port', 'exclude_port'];
        foreach (['src_port' => 65535, 'dst_port' => 65535, 'exclude_port' => 65535, 'proto' => 255, 'dscp' => 63, 'ip_ttl' => 255, 'src_vlan' => 4094, 'dst_vlan' => 4094] as $field => $max) {
            $value = $input[$field] ?? null;
            if ($value === null || $value === '') { continue; }
            if (! is_string($value) && ! is_int($value)) { throw new InvalidArgumentException('Invalid numeric filter'); }
            $value = (string) $value;
            if (in_array($field, $portFields, true)) {
                // Accept Akvorado port labels (e.g. "2233/infocrypt" or "443/https") in deep links.
                $value = FlowFormatter::normalizePort($value) ?? throw new InvalidArgumentException('Invalid numeric filter');
            } elseif (! preg_match('/\A[0-9]{1,5}\z/D', $value) || (int) $value > $max
                || ((int) $value === 0 && isset(self::L2_FIELDS[$field]))) {
                throw new InvalidArgumentException('Invalid numeric filter');
            }
            $result[$field] = (string) (int) $value;
        }
        if (isset($input['etype']) && $input['etype'] !== '') {
            $et = is_scalar($input['etype']) ? strtolower(trim((string) $input['etype'])) : '';
            $mapped = match ($et) {
                'ipv4', '2048', '0x0800' => 'IPv4',
                'ipv6', '34525', '0x86dd' => 'IPv6',
                default => null,
            };
            if ($mapped === null) {
                throw new InvalidArgumentException('Invalid EtherType filter');
            }
            $result['etype'] = $mapped;
        }
        foreach (['in_boundary', 'out_boundary'] as $field) {
            $value = $input[$field] ?? null;
            if ($value === null || $value === '') { continue; }
            $val = is_string($value) ? strtolower(trim($value)) : '';
            if (! in_array($val, ['external', 'internal', 'undefined'], true)) {
                throw new InvalidArgumentException('Invalid interface boundary filter');
            }
            $result[$field] = $val;
        }
        foreach (['src_as', 'dst_as'] as $field) {
            $value = $input[$field] ?? null;
            if ($value === null || $value === '') { continue; }
            if (! is_string($value) && ! is_int($value)) { throw new InvalidArgumentException('Invalid AS number'); }
            $value = trim((string) $value);
            if (! preg_match('/\A[1-9][0-9]{0,9}\z/D', $value) || (int) $value > 4294967295) {
                throw new InvalidArgumentException('Invalid AS number');
            }
            $result[$field] = (string) (int) $value;
        }
        foreach (['src_country', 'dst_country'] as $field) {
            $value = $input[$field] ?? null;
            if ($value === null || $value === '') { continue; }
            if (! is_string($value) || ! preg_match('/\A[A-Za-z]{2}\z/D', trim($value))) {
                throw new InvalidArgumentException('Invalid country code');
            }
            $result[$field] = strtoupper(trim($value));
        }
        foreach (['src_mac', 'dst_mac'] as $field) {
            $value = $input[$field] ?? null;
            if ($value === null || $value === '') { continue; }
            if (! is_string($value) || ! preg_match('/\A(?:[0-9a-f]{2}(?::[0-9a-f]{2}){5}|[0-9a-f]{2}(?:-[0-9a-f]{2}){5}|[0-9a-f]{4}(?:\.[0-9a-f]{4}){2})\z/i', $value)) {
                throw new InvalidArgumentException('Invalid MAC address');
            }
            $result[$field] = implode(':', str_split(strtolower(str_replace([':', '-', '.'], '', $value)), 2));
        }
        if (array_key_exists('hide_non_ip', $input)) {
            $raw = $input['hide_non_ip'];
            if ($raw === '1' || $raw === 1 || $raw === true) {
                $result['hide_non_ip'] = '1';
            } elseif ($raw !== null && $raw !== '' && $raw !== '0' && $raw !== 0 && $raw !== false) {
                throw new InvalidArgumentException('Invalid hide_non_ip flag');
            }
        }
        if (isset($input['raw_filter']) && $input['raw_filter'] !== '') {
            $expr = $input['raw_filter'];
            if (! is_string($expr)) {
                throw new InvalidArgumentException('Invalid advanced filter');
            }
            $expr = trim($expr);
            if ($expr !== '') {
                if (strlen($expr) > 256 || preg_match('/[\x00-\x1F\x7F]/', $expr) || ! self::hasBalancedRawFilter($expr)) {
                    throw new InvalidArgumentException('Invalid advanced filter');
                }
                $result['raw_filter'] = $expr;
            }
        }
        return $result;
    }

    /**
     * Verify that an advanced filter expression cannot break out of an outer `(...)`
     * scope wrapper: rejects SQL/Akvorado comments (`--`, `/*`), unmatched quotes,
     * and unbalanced parentheses (including premature `)` that drops nesting below 0).
     */
    public static function hasBalancedRawFilter(string $expression): bool
    {
        $len = strlen($expression);
        $depth = 0;
        $quote = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $expression[$i];
            if ($quote !== null) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ($ch === '"' || $ch === "'") {
                $quote = $ch;
                continue;
            }
            if ($ch === '-' && $i + 1 < $len && $expression[$i + 1] === '-') {
                return false;
            }
            if ($ch === '/' && $i + 1 < $len && $expression[$i + 1] === '*') {
                return false;
            }
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
                if ($depth < 0) {
                    return false;
                }
            }
        }

        return $quote === null && $depth === 0;
    }

    public static function addressOrPrefix(string $value): ?string
    {
        if (strlen($value) > 49) {
            return null;
        }
        [$address, $length] = array_pad(explode('/', $value, 2), 2, null);
        if (! filter_var($address, FILTER_VALIDATE_IP)) {
            return null;
        }
        if ($length === null) {
            return $address;
        }
        $packed = inet_pton($address);
        if (! preg_match('/\A[0-9]{1,3}\z/', $length) || (int) $length > strlen($packed) * 8) {
            return null;
        }
        $bits = (int) $length;
        $bytes = strlen($packed);
        $full = intdiv($bits, 8);
        $network = substr($packed, 0, $full);
        if ($bits % 8 !== 0) {
            $network .= chr(ord($packed[$full]) & (0xff << (8 - $bits % 8)));
        }

        return inet_ntop(str_pad($network, $bytes, "\0")).'/'.$bits;
    }

    private static function focusClauses(array $focus): array
    {
        $safe = self::focus($focus);
        $parts = [];
        if (isset($safe['host'])) {
            $hOp = str_contains((string) $safe['host'], '/') ? '<<' : '=';
            $parts[] = '(SrcAddr '.$hOp.' '.$safe['host'].' OR DstAddr '.$hOp.' '.$safe['host'].')';
        }
        foreach ([
            'src' => 'SrcAddr', 'dst' => 'DstAddr', 'src_port' => 'SrcPort', 'dst_port' => 'DstPort',
            'proto' => 'Proto', 'etype' => 'EType', 'src_as' => 'SrcAS', 'dst_as' => 'DstAS',
            'in_boundary' => 'InIfBoundary', 'out_boundary' => 'OutIfBoundary',
            'next_hop' => 'NextHop', 'dscp' => 'Dscp', 'ip_ttl' => 'IPTTL',
        ] + self::L2_FIELDS as $key => $column) {
            if (isset($safe[$key])) {
                $op = in_array($key, ['src', 'dst'], true) && str_contains((string) $safe[$key], '/') ? '<<' : '=';
                $parts[] = $column.' '.$op.' '.$safe[$key];
            }
        }
        foreach (['src_country' => 'SrcCountry', 'dst_country' => 'DstCountry'] as $key => $column) {
            if (isset($safe[$key])) { $parts[] = $column.' = "'.$safe[$key].'"'; }
        }
        if (isset($safe['exclude_host'])) {
            $exOp = str_contains((string) $safe['exclude_host'], '/') ? '!<<' : '!=';
            $parts[] = '(SrcAddr '.$exOp.' '.$safe['exclude_host'].' AND DstAddr '.$exOp.' '.$safe['exclude_host'].')';
        }
        if (isset($safe['exclude_port'])) {
            $parts[] = 'DstPort != '.$safe['exclude_port'];
        }
        if (isset($safe['hide_non_ip'])) {
            $parts[] = '(SrcAddr != :: AND DstAddr != ::)';
        }
        if (isset($safe['raw_filter'])) {
            // Always parenthesize with a trailing newline so OR expressions or line
            // comments inside raw_filter can never escape the outer ExporterAddress scope.
            $parts[] = '('.$safe['raw_filter']."\n)";
        }
        return $parts;
    }

    /** Configured historical lookback retention in days (default 8, up to 365). */
    public static function retentionDays(): int
    {
        $raw = 8;
        if (function_exists('config')) {
            try {
                $raw = (int) config('akvorado-flow.retention_days', 8);
            } catch (\Throwable) {
                $raw = 8;
            }
        }

        return max(1, min(365, $raw));
    }

    /** Configured maximum custom range span in days (default 7, up to 90 and <= retentionDays). */
    public static function maxRangeDays(): int
    {
        $raw = 7;
        if (function_exists('config')) {
            try {
                $raw = (int) config('akvorado-flow.max_range_days', 7);
            } catch (\Throwable) {
                $raw = 7;
            }
        }

        return max(1, min(90, $raw, self::retentionDays()));
    }

    public static function retentionSeconds(): int
    {
        return self::retentionDays() * 86400;
    }

    public static function maxRangeSeconds(): int
    {
        return self::maxRangeDays() * 86400;
    }

    /** Optional fixed zoom bounds; reject oversize, future or too-short windows. */
    public static function bounds(mixed $start, mixed $end, int $now = 0, ?int $maxRangeDays = null, ?int $retentionDays = null): ?array
    {
        if (($start === null || $start === '') && ($end === null || $end === '')) { return null; }
        if (! is_string($start) || ! is_string($end)
            || ! preg_match('/\A[0-9]{10}\z/D', $start)
            || ! preg_match('/\A[0-9]{10}\z/D', $end)) {
            throw new InvalidArgumentException('Invalid zoom timestamps');
        }
        $now = $now ?: time();
        $retDays = $retentionDays !== null ? max(1, min(365, $retentionDays)) : self::retentionDays();
        $spanDays = $maxRangeDays !== null ? max(1, min(90, $maxRangeDays, $retDays)) : min(self::maxRangeDays(), $retDays);
        $maxSpanSec = $spanDays * 86400;
        $retentionSec = $retDays * 86400;

        $first = (int) $start; $last = (int) $end;
        if ($last <= $first || $last - $first < 300 || $last - $first > $maxSpanSec
            || $first < $now - $retentionSec || $last > $now + 60) {
            throw new InvalidArgumentException(sprintf('Zoom interval must be 5 minutes–%d days and within the last %d days', $spanDays, $retDays));
        }
        return [
            'start' => (new \DateTimeImmutable('@'.$first))->setTimezone(new \DateTimeZone('UTC')),
            'end' => (new \DateTimeImmutable('@'.$last))->setTimezone(new \DateTimeZone('UTC')),
        ];
    }

    public static function enteredBounds(mixed $start, mixed $end, int $now = 0): array
    {
        return self::bounds((string)self::utcTimestamp($start), (string)self::utcTimestamp($end), $now);
    }

    private static function utcTimestamp(mixed $value): int
    {
        if (! is_string($value) || ! preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(?::[0-9]{2})?\z/', $value)) {
            throw new InvalidArgumentException('Enter both dates in UTC');
        }
        $value = strlen($value) === 16 ? $value.':00' : $value;
        $format = 'Y-m-d\TH:i:s';
        $time = \DateTimeImmutable::createFromFormat('!'.$format, $value, new \DateTimeZone('UTC'));
        if ($time === false || $time->format($format) !== $value) {
            throw new InvalidArgumentException('Invalid UTC calendar date');
        }

        return $time->getTimestamp();
    }

    public static function window(int $minutes): int
    {
        return in_array($minutes, [15, 60, 360, 1440, 10080], true) ? $minutes : 60;
    }

    /** Client-side display modes; bytes means L3 volume estimated from an L3 rate, not a native API unit. */
    public static function metric(string $metric): string
    {
        return in_array($metric, ['l3bps', 'l2bps', 'pps', 'fps', 'bytes'], true) ? $metric : 'l3bps';
    }

    /** Akvorado ranking mode for top-N selection: sustained average, peak burst, or latest bucket. */
    public static function limitType(string $value): string
    {
        return isset(self::LIMIT_TYPES[$value]) ? $value : 'avg';
    }

    /** @return array<string,string> */
    public static function limitTypeOptions(): array
    {
        return self::LIMIT_TYPES;
    }

    public static function dimension(string $dimension): string
    {
        return isset(self::BASE_DIMENSIONS[$dimension]) || isset(self::OPTIONAL_DIMENSIONS[$dimension]) ? $dimension : 'SrcAddr';
    }

    public static function dimensionOptions(array $advertised): array
    {
        return self::BASE_DIMENSIONS + array_filter(self::OPTIONAL_DIMENSIONS,
            static fn ($field) => in_array($field, $advertised, true), ARRAY_FILTER_USE_KEY);
    }

    /** Plain-English plural chart heading for a ranked dimension (e.g. "Top source IPs over time"). */
    public static function dimensionSeriesHeading(string $dimension): string
    {
        return match ($dimension) {
            'SrcAddr' => 'Top source IPs over time',
            'DstAddr' => 'Top destination IPs over time',
            'DstPort' => 'Top destination ports over time',
            'SrcPort' => 'Top source ports over time',
            'SrcAS' => 'Top source ASNs over time',
            'DstAS' => 'Top destination ASNs over time',
            'Proto' => 'Top protocols over time',
            'EType' => 'Top EtherTypes over time',
            'InIfName' => 'Top input interfaces over time',
            'OutIfName' => 'Top output interfaces over time',
            'SrcCountry' => 'Top source countries over time',
            'DstCountry' => 'Top destination countries over time',
            'InIfBoundary' => 'Top ingress boundaries over time',
            'OutIfBoundary' => 'Top egress boundaries over time',
            'InIfConnectivity' => 'Top ingress connectivity types over time',
            'OutIfConnectivity' => 'Top egress connectivity types over time',
            'InIfDescription' => 'Top ingress interface descriptions over time',
            'OutIfDescription' => 'Top egress interface descriptions over time',
            'InIfProvider' => 'Top ingress providers over time',
            'OutIfProvider' => 'Top egress providers over time',
            'NextHop' => 'Top next hops over time',
            'BGPNextHop' => 'Top BGP next hops over time',
            'ASPath' => 'Top BGP AS paths over time',
            'BGPCommunities' => 'Top BGP communities over time',
            'TCPFlags' => 'Top TCP flags over time',
            'ForwardingStatus' => 'Top forwarding statuses over time',
            'Dscp' => 'Top QoS / DSCP classes over time',
            'IPTTL' => 'Top IP TTL values over time',
            'SrcNetPrefix' => 'Top source prefixes over time',
            'DstNetPrefix' => 'Top destination prefixes over time',
            'SrcVlan' => 'Top source VLANs over time',
            'DstVlan' => 'Top destination VLANs over time',
            'SrcMAC' => 'Top source MACs over time',
            'DstMAC' => 'Top destination MACs over time',
            default => 'Top groups over time',
        };
    }

    public static function layer2Options(array $dimensions): array
    {
        $options = [];
        foreach (self::L2_FIELDS as $field => $column) {
            if (isset($dimensions[$column])) {
                $options[$field] = $dimensions[$column];
            }
        }

        return $options;
    }

    public static function filterLabels(?array $dimensions = null): array
    {
        $dims = $dimensions ?? (self::BASE_DIMENSIONS + self::OPTIONAL_DIMENSIONS);
        $optional = [];
        foreach (self::OPTIONAL_ENRICHMENT_FIELDS as $field => $meta) {
            if (isset($dims[$meta['dimension']])) {
                $optional[$field] = $meta['label'];
            }
        }

        return [
            'host' => 'Host', 'src' => 'Source', 'dst' => 'Destination',
            'dst_port' => 'Dst port', 'proto' => 'Protocol', 'src_as' => 'Source AS',
            'exclude_host' => 'Exclude host', 'exclude_port' => 'Exclude dst port',
            'hide_non_ip' => 'Hide non-IP (::)', 'raw_filter' => 'Advanced filter',
        ] + $optional + self::layer2Options($dims);
    }

    /** Rank drilling uses the same validation as the corresponding filter input. */
    public static function rankingFilter(string $dimension, string $label): array
    {
        $trimmed = trim($label);
        if ($trimmed === '' || strcasecmp($trimmed, 'Other') === 0 || $trimmed === '::') {
            return [];
        }
        if (in_array($dimension, ['SrcAS', 'DstAS'], true)) {
            if (preg_match('/\A(?:AS)?([1-9][0-9]{0,9})(?:\s*:|\z)/i', $trimmed, $m) && (int) $m[1] <= 4294967295) {
                return [$dimension === 'SrcAS' ? 'src_as' : 'dst_as' => (string) (int) $m[1]];
            }
            return [];
        }
        if (in_array($dimension, ['SrcCountry', 'DstCountry'], true)) {
            if (preg_match('/\A([A-Za-z]{2})\z/D', $trimmed, $m)) {
                return [$dimension === 'SrcCountry' ? 'src_country' : 'dst_country' => strtoupper($m[1])];
            }
            return [];
        }
        if ($dimension === 'Proto') {
            $protoMap = ['tcp' => '6', 'udp' => '17', 'icmp' => '1', 'icmpv6' => '58', 'gre' => '47', 'esp' => '50'];
            $low = strtolower($trimmed);
            if (isset($protoMap[$low])) {
                return ['proto' => $protoMap[$low]];
            }
        }
        $fields = [
            'SrcAddr' => 'src', 'DstAddr' => 'dst', 'SrcPort' => 'src_port', 'DstPort' => 'dst_port',
            'Proto' => 'proto', 'EType' => 'etype', 'InIfBoundary' => 'in_boundary', 'OutIfBoundary' => 'out_boundary',
            'NextHop' => 'next_hop', 'Dscp' => 'dscp', 'IPTTL' => 'ip_ttl', 'SrcNetPrefix' => 'src', 'DstNetPrefix' => 'dst',
        ] + array_flip(self::L2_FIELDS);
        if (! isset($fields[$dimension])
            || (in_array($dimension, ['SrcNetPrefix', 'DstNetPrefix'], true) && ! str_contains($trimmed, '/'))) {
            return [];
        }
        try {
            $filter = self::focus([$fields[$dimension] => $trimmed]);
            return in_array(reset($filter), ['::/0', '0.0.0.0/0', '00:00:00:00:00:00'], true) ? [] : $filter;
        } catch (InvalidArgumentException) {
            return [];
        }
    }

    public static function isOptionalDimension(string $dimension): bool
    {
        return isset(self::OPTIONAL_DIMENSIONS[$dimension]);
    }

    /** True when a dimension supports click-to-filter drilling in Top talkers. */
    public static function supportsRankingFilter(string $dimension): bool
    {
        return in_array($dimension, [
            'SrcAddr', 'DstAddr', 'SrcPort', 'DstPort', 'Proto', 'EType',
            'SrcAS', 'DstAS', 'SrcCountry', 'DstCountry', 'InIfBoundary', 'OutIfBoundary',
            'NextHop', 'Dscp', 'IPTTL', 'SrcNetPrefix', 'DstNetPrefix',
        ], true) || in_array($dimension, self::L2_FIELDS, true);
    }

    /**
     * Scoped filter across a validated list of authorized exporter IPs using
     * `ExporterAddress IN (a, b, c)` grouped per record mode (no silent 50-device cap).
     * Never emits an unscoped query. Per-exporter record modes are grouped independently
     * inside the exporter OR clause so user, raw, and exclude filters cannot break scoping.
     *
     * @param list<string> $ips
     * @param array<string,string> $modesByIp Map of exporter IP => RecordMode::*
     */
    public static function multiExporterFilter(array $ips, array $focus = [], array $modesByIp = []): string
    {
        $byMode = [
            RecordMode::LEAVING => [],
            RecordMode::ENTERING => [],
            RecordMode::ALL => [],
        ];
        $seen = [];
        foreach ($ips as $ip) {
            if (! is_string($ip) || ! filter_var($ip, FILTER_VALIDATE_IP)) {
                throw new InvalidArgumentException('Invalid exporter address');
            }
            if (isset($seen[$ip])) {
                continue;
            }
            $seen[$ip] = true;
            $mode = RecordMode::normalize($modesByIp[$ip] ?? RecordMode::ALL);
            $byMode[$mode][] = $ip;
        }
        if ($seen === []) {
            throw new InvalidArgumentException('At least one exporter address is required');
        }

        $formatList = static function (array $addrs): string {
            return count($addrs) === 1
                ? 'ExporterAddress = '.$addrs[0]
                : 'ExporterAddress IN ('.implode(', ', $addrs).')';
        };

        $terms = [];
        if ($byMode[RecordMode::LEAVING] !== []) {
            $terms[] = '(InIfName = "" AND '.$formatList($byMode[RecordMode::LEAVING]).')';
        }
        if ($byMode[RecordMode::ENTERING] !== []) {
            $terms[] = '(InIfName != "" AND '.$formatList($byMode[RecordMode::ENTERING]).')';
        }
        if ($byMode[RecordMode::ALL] !== []) {
            $terms[] = $formatList($byMode[RecordMode::ALL]);
        }

        $filter = count($terms) === 1 ? $terms[0] : '('.implode(' OR ', $terms).')';
        foreach (self::focusClauses($focus) as $clause) {
            $filter .= ' AND '.$clause;
        }

        return $filter;
    }

    /**
     * Network-wide line/ranking query scoped strictly to authorized exporter IPs.
     * @param list<string> $exporterIps
     * @param array<string,string> $modesByIp
     * @return array<string,mixed>
     */
    public static function globalLine(array $exporterIps, int $minutes, \DateTimeImmutable $now, string $units = 'l3bps', ?string $dimension = null, int $limit = 15, array $focus = [], string $limitType = 'avg', array $modesByIp = []): array
    {
        $units = self::metric($units);
        $apiUnit = $units === 'bytes' ? 'l3bps' : $units;
        $now = $now->setTimezone(new \DateTimeZone('UTC'));
        $dims = [];
        if ($dimension === 'ExporterAddress') {
            $dims = ['ExporterAddress'];
        } elseif ($dimension !== null) {
            $dims = [self::dimension($dimension)];
        }

        return [
            'start' => $now->modify('-'.self::window($minutes).' minutes')->format('Y-m-d\TH:i:s\Z'),
            'end' => $now->format('Y-m-d\TH:i:s\Z'),
            'dimensions' => $dims,
            'limit' => $dims === [] ? 1 : max(1, min(25, $limit)),
            'limitType' => self::limitType($limitType),
            'filter' => self::multiExporterFilter($exporterIps, $focus, $modesByIp),
            'units' => $apiUnit,
            'points' => 60,
            'bidirectional' => false,
        ];
    }

    /**
     * Network-wide top conversations query scoped strictly to authorized exporter IPs.
     * @param list<string> $exporterIps
     * @param array<string,string> $modesByIp
     * @return array<string,mixed>
     */
    public static function globalConversations(array $exporterIps, int $minutes, \DateTimeImmutable $now, int $limit = 20, array $focus = [], string $limitType = 'avg', array $modesByIp = []): array
    {
        $now = $now->setTimezone(new \DateTimeZone('UTC'));

        return [
            'start' => $now->modify('-'.self::window($minutes).' minutes')->format('Y-m-d\TH:i:s\Z'),
            'end' => $now->format('Y-m-d\TH:i:s\Z'),
            'dimensions' => ['SrcAddr', 'DstAddr'],
            'limit' => max(1, min(30, $limit)),
            'limitType' => self::limitType($limitType),
            'filter' => self::multiExporterFilter($exporterIps, $focus, $modesByIp),
            'units' => 'l3bps',
            'bidirectional' => false,
        ];
    }

    /** @return array<string,mixed> */
    public static function line(string $ip, string|array|null $interfaceName, int $minutes, \DateTimeImmutable $now, string $units = 'l3bps', string $direction = 'both', ?string $dimension = null, int $limit = 10, array $focus = [], ?\DateTimeImmutable $start = null, string $limitType = 'avg', string $recordMode = RecordMode::ALL, string|array|null $outInterfaceName = null): array
    {
        $units = self::metric($units);
        $apiUnit = $units === 'bytes' ? 'l3bps' : $units;
        $dims = $dimension !== null ? [self::dimension($dimension)] : [];
        return array_replace(self::common($ip, $interfaceName, $minutes, $now, $direction, $focus, $start, $limitType, $recordMode, $outInterfaceName), [
            'units' => $apiUnit, 'points' => 100, 'bidirectional' => false,
            'dimensions' => $dims, 'limit' => $dims === [] ? 1 : max(1, min(20, $limit)),
        ]);
    }

    /**
     * Optional per-member chart query. Grouping is a fixed, server-selected
     * Akvorado enriched interface dimension; never from a user input string.
     * Only physical members are included, not the logical aggregate.
     */
    public static function lagMemberLine(string $ip, array $memberNames, int $minutes, \DateTimeImmutable $now,
        string $direction, array $focus = [], ?\DateTimeImmutable $start = null, string $units = 'l3bps', string $recordMode = RecordMode::ALL): array
    {
        if (! in_array($direction, ['in', 'out'], true)) {
            throw new InvalidArgumentException('Invalid member direction');
        }
        $payload = self::line($ip, $memberNames, $minutes, $now, $units, $direction, null, 1, $focus, $start, 'avg', $recordMode);
        $payload['dimensions'] = [$direction === 'in' ? 'InIfName' : 'OutIfName'];
        $payload['limit'] = min(12, count($memberNames));
        return $payload;
    }

    /**
     * Fixed Sankey presets only: do not let user-controlled dimension names
     * reach the upstream query. Port relationships require enriched In/OutIfName.
     * @return list<string>
     */
    public static function sankeyPreset(string $preset): array
    {
        return match ($preset) {
            'ports' => ['InIfName', 'OutIfName'],
            'services' => ['SrcAddr', 'DstAddr', 'DstPort'],
            'port_services' => ['InIfName', 'DstPort'],
            'as' => ['SrcAS', 'DstAS'],
            'countries' => ['SrcCountry', 'DstCountry'],
            default => ['SrcAddr', 'DstAddr'],
        };
    }

    public static function sankeyMode(string $value): string
    {
        return in_array($value, ['ports', 'ips', 'services', 'port_services', 'as', 'countries'], true) ? $value : 'ports';
    }

    /** @return array<string,mixed> */
    public static function sankey(string $ip, string|array|null $interfaceName, int $minutes, \DateTimeImmutable $now, array $dimensions, int $limit = 16, array $focus = [], ?\DateTimeImmutable $start = null, string $limitType = 'avg', string $recordMode = RecordMode::ALL, string|array|null $outInterfaceName = null, string $direction = 'both'): array
    {
        $allowed = ['SrcAddr', 'DstAddr', 'SrcPort', 'DstPort', 'Proto', 'InIfName', 'OutIfName', 'SrcAS', 'DstAS', 'SrcCountry', 'DstCountry'];
        if (count($dimensions) < 2 || count($dimensions) > 4 || array_diff($dimensions, $allowed) !== []) {
            throw new InvalidArgumentException('Invalid dimensions');
        }
        return array_replace(self::common($ip, $interfaceName, $minutes, $now, $direction, $focus, $start, $limitType, $recordMode, $outInterfaceName), [
            'dimensions' => array_values($dimensions), 'limit' => max(1, min(30, $limit)),
            'bidirectional' => false,
        ]);
    }

    /**
     * Targeted 2-dimension per-IP switch interface lookup (`['SrcAddr', 'InIfName']` or
     * `['DstAddr', 'OutIfName']`), restricted to displayed IPs and excluding unknown
     * interface names. Limit is caller-bounded via AkvoradoClient::boundedLimit().
     *
     * @param list<string> $ips
     * @return array<string,mixed>
     */
    public static function ipInterfaces(
        string $ip,
        string|array|null $interfaceName,
        int $minutes,
        \DateTimeImmutable $now,
        string $direction,
        array $ips,
        int $limit = self::IP_IF_LIMIT,
        array $focus = [],
        ?\DateTimeImmutable $start = null,
        string $limitType = 'avg'
    ): array {
        [$addrField, $ifField] = match ($direction) {
            'source' => ['SrcAddr', 'InIfName'],
            'destination' => ['DstAddr', 'OutIfName'],
            default => throw new InvalidArgumentException('Invalid per-IP interface direction'),
        };
        $valid = [];
        foreach ($ips as $addr) {
            if (! is_string($addr) || $addr === '::' || ! filter_var($addr, FILTER_VALIDATE_IP)) {
                continue;
            }
            $valid[$addr] = true;
            if (count($valid) >= 50) {
                break;
            }
        }
        if ($valid === []) {
            throw new InvalidArgumentException('At least one valid IP address is required');
        }
        $terms = array_map(static fn (string $a): string => $addrField.' = '.$a, array_keys($valid));
        $ipClause = count($terms) === 1 ? $terms[0] : '('.implode(' OR ', $terms).')';
        $base = self::common($ip, $interfaceName, $minutes, $now, 'both', $focus, $start, $limitType);

        return array_replace($base, [
            'dimensions' => [$addrField, $ifField],
            'filter' => $base['filter'].' AND '.$ipClause.' AND '.$ifField.' != "" AND '.$ifField.' != "unknown"',
            'limit' => max(1, min(250, $limit)),
            'bidirectional' => false,
        ]);
    }

    /** Recheck a batch of directed IP pairs without changing the investigation filters. */
    public static function conversationPresence(string $ip, string|array|null $interfaceName, array $focus, array $pairs, \DateTimeImmutable $start, \DateTimeImmutable $end, string $recordMode = RecordMode::ALL, string|array|null $outInterfaceName = null, string $direction = 'both'): array
    {
        if ($pairs === [] || count($pairs) > self::CONVERSATION_RECHECK_LIMIT) {
            throw new InvalidArgumentException('Invalid conversation recheck batch size');
        }
        $query = self::sankey($ip, $interfaceName, 60, $end, ['SrcAddr', 'DstAddr'], count($pairs), $focus, $start, 'avg', $recordMode, $outInterfaceName, $direction);
        $matches = [];
        foreach ($pairs as $pair) {
            $source = $pair['source'] ?? null;
            $destination = $pair['destination'] ?? null;
            if (! filter_var($source, FILTER_VALIDATE_IP) || ! filter_var($destination, FILTER_VALIDATE_IP)) {
                throw new InvalidArgumentException('Conversation recheck requires both endpoints');
            }
            $matches[] = '(SrcAddr = '.$source.' AND DstAddr = '.$destination.')';
        }
        $query['filter'] .= ' AND ('.implode(' OR ', $matches).')';

        return $query;
    }

    /** Restrict each direction to the page of names and request a group for every name. */
    public static function interfaceVisibility(string $ip, array $names, string $direction, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        if ($names === [] || count($names) > 25) {
            throw new InvalidArgumentException('Invalid interface visibility batch size');
        }
        $field = match ($direction) {
            'ingress' => 'InIfName',
            'egress' => 'OutIfName',
            default => throw new InvalidArgumentException('Invalid interface visibility direction'),
        };
        $query = self::line($ip, null, 60, $end, 'pps', start: $start);
        $matches = array_map(static fn (string $name) => $field.' = '.$name, self::quotedInterfaces($names));

        return array_replace($query, [
            'dimensions' => [$field],
            'filter' => $query['filter'].' AND ('.implode(' OR ', $matches).')',
            'limit' => count($names),
            'points' => 5,
        ]);
    }

    /** Backward-compatible alias for tests and integrations. */
    public static function conversations(string $ip, string|array|null $interfaceName, int $minutes, \DateTimeImmutable $now, array $dimensions = ['SrcAddr','DstAddr'], string $direction = 'both', int $limit = 16, array $focus = [], ?\DateTimeImmutable $start = null, string $recordMode = RecordMode::ALL, string|array|null $outInterfaceName = null): array
    {
        $base = self::sankey($ip, $interfaceName, $minutes, $now, $dimensions, $limit, $focus, $start, 'avg', $recordMode, $outInterfaceName, $direction);
        $base['filter'] = self::filter($ip, $interfaceName, $direction, $focus, $recordMode, $outInterfaceName);
        return $base;
    }

    private static function common(string $ip, string|array|null $interfaceName, int $minutes, \DateTimeImmutable $now, string $direction = 'both', array $focus = [], ?\DateTimeImmutable $start = null, string $limitType = 'avg', string $recordMode = RecordMode::ALL, string|array|null $outInterfaceName = null): array
    {
        $now = $now->setTimezone(new \DateTimeZone('UTC'));
        return [
            'start' => ($start ?? $now->modify('-'.self::window($minutes).' minutes'))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'end' => $now->format('Y-m-d\TH:i:s\Z'),
            'dimensions' => [], 'limit' => 1, 'limitType' => self::limitType($limitType),
            'filter' => self::filter($ip, $interfaceName, $direction, $focus, $recordMode, $outInterfaceName), 'units' => 'l3bps',
        ];
    }
}
