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
    private const POST_ENDPOINTS = ['graph/line', 'graph/sankey', 'filter/validate'];

    /** Fetch allowlisted read-only Console metadata. */
    public function get(string $endpoint): array
    {
        if (! in_array($endpoint, ['widget/exporters', 'configuration'], true)) {
            throw new RuntimeException('Unsupported Akvorado endpoint');
        }
        $response = $this->httpRequest()->get($this->baseUrl().'/api/v0/console/'.$endpoint);
        return $this->responseJson($response);
    }

    public function investigationDimensions(): array
    {
        $key = 'akvorado-investigation-dimensions-v1:'.hash('sha256', (string) config('akvorado-flow.url'));
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        try {
            $dimensions = $this->get('configuration')['dimensions'] ?? null;
            $result = is_array($dimensions) && array_is_list($dimensions)
                ? array_values(array_filter($dimensions, 'is_string')) : [];
            Cache::put($key, $result, 300);

            return $result;
        } catch (RuntimeException|ConnectionException) {
            // Do not cache transient failures; returning [] temporarily avoids hiding L2 filters for 5 minutes.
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
