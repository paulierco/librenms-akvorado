<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class AkvoradoClient
{
    private const POST_ENDPOINTS = ['graph/line', 'graph/sankey', 'filter/validate', 'filter/complete'];
    private const CONFIG_CACHE_TTL = 300;
    private const CONFIG_FAILURE_TTL = 30;

    /** @var array<string,array{result:array{ok:bool,dimensions:list<string>,dimensionsLimit:int},persisted:bool}> */
    private array $failedConfigByUrl = [];

    /** Fetch allowlisted read-only Console metadata. */
    public function get(string $endpoint): array
    {
        if (! in_array($endpoint, ['widget/exporters', 'widget/flow-last', 'configuration'], true)) {
            throw new RuntimeException('Unsupported Akvorado endpoint');
        }
        $response = $this->httpRequest()->get($this->baseUrl().'/api/v0/console/'.$endpoint);
        return $this->responseJson($response);
    }

    /**
     * Fetch cached Console configuration metadata (advertised dimensions & dimensions-limit).
     * Failures are memoized for the remainder of the request and cached for 30s under a
     * separate key so a valid cached configuration is never overwritten by a failure.
     *
     * @return array{ok:bool,dimensions:list<string>,dimensionsLimit:int}
     */
    public function consoleConfiguration(): array
    {
        $urlHash = hash('sha256', (string) config('akvorado-flow.url'));
        $validKey = 'akvorado-console-config-v1:'.$urlHash;
        $failKey = 'akvorado-console-config-fail-v1:'.$urlHash;

        try {
            $cached = Cache::get($validKey);
            if (is_array($cached) && isset($cached['dimensions'], $cached['dimensionsLimit'])) {
                unset($this->failedConfigByUrl[$urlHash]);

                return $cached;
            }
        } catch (\Throwable) {
            // Fall through when cache backend is unavailable.
        }

        try {
            $failedCached = Cache::get($failKey);
            if (is_array($failedCached) && isset($failedCached['dimensions'], $failedCached['dimensionsLimit'])) {
                return $failedCached;
            }
        } catch (\Throwable) {
            // Fall through to in-request failure memoization.
        }

        if (isset($this->failedConfigByUrl[$urlHash]) && ! $this->failedConfigByUrl[$urlHash]['persisted']) {
            return $this->failedConfigByUrl[$urlHash]['result'];
        }

        try {
            $raw = $this->get('configuration');
            $dimensions = $raw['dimensions'] ?? null;
            $dimList = is_array($dimensions) && array_is_list($dimensions)
                ? array_values(array_filter($dimensions, 'is_string')) : [];
            $rawLimit = $raw['dimensions-limit'] ?? ($raw['dimensionsLimit'] ?? 50);
            $limit = is_numeric($rawLimit) ? max(10, min(250, (int) $rawLimit)) : 50;
            $result = ['ok' => true, 'dimensions' => $dimList, 'dimensionsLimit' => $limit];
            unset($this->failedConfigByUrl[$urlHash]);
            try {
                Cache::put($validKey, $result, self::CONFIG_CACHE_TTL);
                if (method_exists(Cache::class, 'forget')) {
                    Cache::forget($failKey);
                }
            } catch (\Throwable) {
                // Ignore cache write errors; valid result is still usable.
            }

            return $result;
        } catch (RuntimeException|ConnectionException) {
            $failed = ['ok' => false, 'dimensions' => [], 'dimensionsLimit' => 50];
            $persisted = false;
            try {
                Cache::put($failKey, $failed, self::CONFIG_FAILURE_TTL);
                $persisted = is_array(Cache::get($failKey));
            } catch (\Throwable) {
                $persisted = false;
            }
            $this->failedConfigByUrl[$urlHash] = ['result' => $failed, 'persisted' => $persisted];

            return $failed;
        }
    }

    public function investigationDimensions(): array
    {
        return $this->consoleConfiguration()['dimensions'];
    }

    /** @return list<string> */
    public function advertisedDimensions(): array
    {
        return $this->investigationDimensions();
    }

    public function dimensionsLimit(): int
    {
        return $this->consoleConfiguration()['dimensionsLimit'];
    }

    /** Clamp a requested graph/line or graph/sankey limit to Akvorado's console.dimensions-limit. */
    public function boundedLimit(int $wanted): int
    {
        return max(1, min($wanted, $this->dimensionsLimit()));
    }

    /** Return the newest ingested flow unix timestamp (UTC seconds), or null if unavailable. */
    public function flowLastTimestamp(): ?int
    {
        $info = $this->latestFlowInfo();
        if (empty($info['ok']) || empty($info['timestamp'])) {
            return null;
        }

        return FlowFormatter::unixTime($info['timestamp']);
    }

    /**
     * Query Akvorado's latest ingested flow widget to verify collector pipeline liveness.
     * @return array{ok:bool,timestamp:?string}
     */
    public function latestFlowInfo(): array
    {
        $key = 'akvorado-flow-last-v1:'.hash('sha256', (string) config('akvorado-flow.url'));
        $cached = Cache::get($key);
        if (is_array($cached) && array_key_exists('ok', $cached)) {
            return $cached;
        }
        try {
            $raw = $this->get('widget/flow-last');
            $ts = self::extractFlowTimestamp($raw);
            $result = ['ok' => true, 'timestamp' => $ts];
            Cache::put($key, $result, 30);

            return $result;
        } catch (RuntimeException|ConnectionException) {
            return ['ok' => false, 'timestamp' => null];
        }
    }

    /** Extract a UTC timestamp string from Akvorado's widget/flow-last payload. */
    public static function extractFlowTimestamp(array $payload): ?string
    {
        $candidates = [
            $payload['TimeReceived'] ?? null,
            $payload['timeReceived'] ?? null,
            $payload['timestamp'] ?? null,
            $payload['last'] ?? null,
            $payload['flow']['TimeReceived'] ?? null,
            $payload['flow']['timeReceived'] ?? null,
        ];
        foreach ($candidates as $val) {
            if (is_int($val) || (is_string($val) && ctype_digit($val))) {
                $num = (int) $val;
                if ($num > 1000000000000) {
                    $num = intdiv($num, 1000);
                }
                if ($num > 946684800 && $num < 4102444800) {
                    return gmdate('Y-m-d H:i:s', $num).' UTC';
                }
            } elseif (is_string($val) && trim($val) !== '') {
                $parsed = strtotime($val);
                if ($parsed !== false && $parsed > 946684800) {
                    return gmdate('Y-m-d H:i:s', $parsed).' UTC';
                }
            }
        }

        return null;
    }

    /**
     * Validate an Akvorado filter expression server-side via /api/v0/console/filter/validate.
     *
     * Akvorado returns HTTP 200 with `{"message":"ok"}` for valid expressions and HTTP 200
     * with `{"message":"...","errors":[...]}` for invalid ones — only `message === "ok"`
     * with empty `errors` is accepted.
     *
     * @return array{valid:bool,error:?string}
     */
    public function validateFilter(string $expression): array
    {
        $expr = trim($expression);
        if ($expr === '' || strlen($expr) > 256 || preg_match('/[\x00-\x1F\x7F]/', $expr)) {
            return ['valid' => false, 'error' => 'Filter expression must be 1–256 printable characters.'];
        }
        if (! FlowQuery::hasBalancedRawFilter($expr)) {
            return ['valid' => false, 'error' => 'Filter expression has unbalanced parentheses, unclosed quotes, or disallowed comments.'];
        }
        try {
            $response = $this->httpRequest()->post($this->baseUrl().'/api/v0/console/filter/validate', ['filter' => $expr]);
            $json = $response->json();
            if ($response->successful() && is_array($json)) {
                $message = $json['message'] ?? null;
                $errors = $json['errors'] ?? [];
                if ($message === 'ok' && (! is_array($errors) || $errors === [])) {
                    return ['valid' => true, 'error' => null];
                }

                return ['valid' => false, 'error' => self::extractFilterValidationError($json)];
            }
            $msg = is_array($json)
                ? self::extractFilterValidationError($json)
                : 'Akvorado rejected this filter expression (HTTP '.$response->status().').';

            return ['valid' => false, 'error' => substr($msg, 0, 200)];
        } catch (\Throwable) {
            return ['valid' => false, 'error' => 'Could not reach Akvorado to validate this filter.'];
        }
    }

    /**
     * Enforce the advanced-filter feature flag and server-side validation for any `raw_filter`
     * present in a parsed focus array. Shared across Web UI and REST API v1 controllers.
     *
     * @param array<string,string> $focus
     * @return array{valid:bool,error:?string}
     */
    public function validateFocusRawFilter(array $focus): array
    {
        if (! isset($focus['raw_filter']) || $focus['raw_filter'] === '') {
            return ['valid' => true, 'error' => null];
        }
        if (! config('akvorado-flow.advanced_filter', false)) {
            return ['valid' => false, 'error' => 'Advanced Akvorado filters are disabled.'];
        }

        return $this->validateFilter($focus['raw_filter']);
    }

    /**
     * Extract a human-readable error message from an Akvorado `/filter/validate` JSON body.
     *
     * @param array<string,mixed> $json
     */
    public static function extractFilterValidationError(array $json): string
    {
        if (isset($json['errors']) && is_array($json['errors']) && $json['errors'] !== []) {
            $first = $json['errors'][0];
            if (is_string($first) && trim($first) !== '') {
                return substr(trim($first), 0, 200);
            }
            if (is_array($first) && is_string($first['message'] ?? null) && trim($first['message']) !== '') {
                return substr(trim($first['message']), 0, 200);
            }
        }
        if (is_string($json['error'] ?? null) && trim($json['error']) !== '') {
            return substr(trim($json['error']), 0, 200);
        }
        if (is_string($json['message'] ?? null) && trim($json['message']) !== '' && $json['message'] !== 'ok') {
            return substr(trim($json['message']), 0, 200);
        }

        return 'Akvorado rejected this filter expression.';
    }

    /**
     * Build the structured payload expected by Akvorado's `/api/v0/console/filter/complete` endpoint:
     * `{ what: "column"|"operator"|"value", column?: string, operator?: string, prefix: string }`.
     *
     * @return array{payload:array<string,string>,basePrefix:string}
     */
    public static function buildCompletePayload(string $expression): array
    {
        $expr = ltrim($expression);

        // 1. Value completion: "... <Column> <Operator> <valuePrefix>"
        if (preg_match('/^(.*?)([A-Za-z][A-Za-z0-9_]*)\s*(=|!=|<=|>=|<|>|=~|!~|\bIN\b|\bNOT\s+IN\b)\s*([^\s()]*)$/i', $expr, $m) === 1) {
            $base = $m[1].$m[2].' '.strtoupper(preg_replace('/\s+/', ' ', $m[3]) ?? $m[3]).' ';
            return [
                'payload' => [
                    'what' => 'value',
                    'column' => $m[2],
                    'operator' => strtoupper(preg_replace('/\s+/', ' ', $m[3]) ?? $m[3]),
                    'prefix' => $m[4],
                ],
                'basePrefix' => $base,
            ];
        }

        // 2. Operator completion: "... <Column> <partialOperator>"
        if (preg_match('/^(.*?)([A-Za-z][A-Za-z0-9_]*)\s+([=!<>~]{0,2})$/', $expr, $m) === 1
            && ! in_array(strtoupper($m[2]), ['AND', 'OR', 'NOT'], true)) {
            $base = $m[1].$m[2].' ';
            return [
                'payload' => [
                    'what' => 'operator',
                    'column' => $m[2],
                    'prefix' => $m[3],
                ],
                'basePrefix' => $base,
            ];
        }

        // 3. Column completion: "... <partialColumn>"
        if (preg_match('/^(.*?)([A-Za-z0-9_]*)$/', $expr, $m) === 1) {
            return [
                'payload' => [
                    'what' => 'column',
                    'prefix' => $m[2],
                ],
                'basePrefix' => $m[1],
            ];
        }

        return [
            'payload' => ['what' => 'column', 'prefix' => ''],
            'basePrefix' => $expr,
        ];
    }

    /**
     * Fetch bounded autocomplete suggestions for an Akvorado filter expression.
     * @return list<string>
     */
    public function completeFilter(string $expression): array
    {
        if (strlen($expression) > 256 || preg_match('/[\x00-\x1F\x7F]/', $expression)) {
            return [];
        }
        $spec = self::buildCompletePayload($expression);
        try {
            $raw = $this->post('filter/complete', $spec['payload']);
            $items = $raw['completions'] ?? ($raw['suggestions'] ?? (array_is_list($raw) ? $raw : []));
            if (! is_array($items)) {
                return [];
            }
            $out = [];
            foreach ($items as $item) {
                $token = is_string($item)
                    ? $item
                    : (is_array($item) && is_string($item['label'] ?? ($item['value'] ?? null))
                        ? (string) ($item['label'] ?? $item['value'])
                        : null);
                if ($token !== null && $token !== '' && strlen($token) <= 120) {
                    $full = $spec['basePrefix'].$token;
                    if (strlen($full) <= 256) {
                        $out[] = $full;
                    }
                }
                if (count($out) >= 20) {
                    break;
                }
            }

            return array_values(array_unique($out));
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array<string,mixed> */
    public function post(string $endpoint, array $payload): array
    {
        if (! in_array($endpoint, self::POST_ENDPOINTS, true)) {
            throw new RuntimeException('Unsupported Akvorado endpoint');
        }
        $response = $this->httpRequest()->post($this->baseUrl().'/api/v0/console/'.$endpoint, $payload);
        return $this->responseJson($response);
    }

    /**
     * Execute multiple allowlisted read-only POST queries concurrently via Http::pool().
     *
     * @param array<string,array{endpoint:string,payload:array<string,mixed>}> $requests
     * @return array<string,array{ok:bool,data?:array<string,mixed>,error?:\Throwable}>
     */
    public function postPool(array $requests): array
    {
        if ($requests === []) {
            return [];
        }
        $baseUrl = $this->baseUrl();
        foreach ($requests as $spec) {
            if (! in_array($spec['endpoint'] ?? '', self::POST_ENDPOINTS, true)) {
                throw new RuntimeException('Unsupported Akvorado endpoint');
            }
        }
        $timeout = $this->timeoutSeconds();
        $token = (string) config('akvorado-flow.bearer_token', '');
        $responses = Http::pool(static function (Pool $pool) use ($requests, $baseUrl, $timeout, $token): void {
            foreach ($requests as $key => $spec) {
                $pending = $pool->as((string) $key)
                    ->acceptJson()->asJson()
                    ->withOptions(['allow_redirects' => false])
                    ->connectTimeout(2)
                    ->timeout($timeout);
                if ($token !== '') {
                    $pending = $pending->withToken($token);
                }
                $pending->post($baseUrl.'/api/v0/console/'.$spec['endpoint'], $spec['payload']);
            }
        });

        $results = [];
        foreach ($requests as $key => $_) {
            $response = $responses[$key] ?? null;
            if ($response instanceof \Throwable) {
                $results[$key] = ['ok' => false, 'error' => $response];
                continue;
            }
            if (! $response instanceof Response) {
                $results[$key] = ['ok' => false, 'error' => new RuntimeException('Missing Akvorado pooled response')];
                continue;
            }
            try {
                $results[$key] = ['ok' => true, 'data' => $this->responseJson($response)];
            } catch (\Throwable $e) {
                $results[$key] = ['ok' => false, 'error' => $e];
            }
        }

        return $results;
    }

    /** True when an exception represents an HTTP 400, 413, or 414 query-size refusal. */
    public static function isQuerySizeRefused(\Throwable $e): bool
    {
        return preg_match('/HTTP\s+(400|413|414)\b/i', $e->getMessage()) === 1;
    }

    private function timeoutSeconds(): int
    {
        return max(1, min(60, (int) config('akvorado-flow.timeout_seconds', 7)));
    }

    private function baseUrl(): string
    {
        $url = rtrim((string) config('akvorado-flow.url', ''), '/');
        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (! $url || ! in_array($scheme, ['https', 'http'], true)
            || parse_url($url, PHP_URL_USER) !== null
            || parse_url($url, PHP_URL_PASS) !== null
            || ($scheme !== 'https' && ! config('akvorado-flow.allow_http', false))) {
            throw new RuntimeException('Set a trusted HTTPS AKVORADO_FLOW_URL (or explicitly opt in to lab HTTP)');
        }
        return $url;
    }

    private function httpRequest(): \Illuminate\Http\Client\PendingRequest
    {
        $this->baseUrl();
        $request = Http::acceptJson()->asJson()
            ->withOptions(['allow_redirects' => false])
            ->connectTimeout(2)
            ->timeout($this->timeoutSeconds());
        $token = (string) config('akvorado-flow.bearer_token', '');
        return $token !== '' ? $request->withToken($token) : $request;
    }

    /** @return array<string,mixed> */
    private function responseJson(Response $response): array
    {
        if (! $response->successful()) {
            throw new RuntimeException('Akvorado API request failed (HTTP '.$response->status().')');
        }
        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException('Invalid Akvorado JSON response');
        }
        return $json;
    }
}
