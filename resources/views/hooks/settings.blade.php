@php
    $val = static function (string $key, mixed $fallback = '') use ($effective) {
        return old('settings.'.$key, $effective[$key] ?? $fallback);
    };
    $checked = static function (string $key, bool $fallback = false) use ($effective): bool {
        $old = old('settings.'.$key);
        if ($old !== null) {
            return in_array(strtolower((string) $old), ['1', 'true', 'yes', 'on'], true);
        }
        return (bool) ($effective[$key] ?? $fallback);
    };
@endphp
<div class="container-fluid akv-page akv-settings-page">
    <style>
        .akv-settings-page code { overflow-wrap: anywhere; }
        .akv-settings-page .checkbox label { display: inline-flex; flex-wrap: wrap; align-items: baseline; gap: 4px 6px; max-width: 100%; }
        .akv-mcp-snippet-head { display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; margin-bottom: 4px; }
        .akv-mcp-pre { margin: 0 0 12px; font-size: 11.5px; line-height: 1.45; white-space: pre; overflow-x: auto; padding: 8px 10px; border-radius: 4px; }
        .akv-mcp-pre-cli { white-space: pre-wrap; overflow-wrap: anywhere; word-break: normal; }
        .akv-settings-savebar { position:sticky; bottom:0; z-index:20; margin-top:14px; padding:12px 14px; background:#fff; border:1px solid rgba(128,128,128,.28); border-radius:8px; display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:10px; box-shadow:0 -2px 10px rgba(0,0,0,.08); }
        html.dark .akv-settings-savebar, body.dark .akv-settings-savebar, [data-bs-theme="dark"] .akv-settings-savebar { background:#1c2128; border-color:#3e444c; box-shadow:0 -2px 10px rgba(0,0,0,.35); }
        @media (max-width:480px) { .akv-settings-savebar { padding:8px 10px; gap:6px; } .akv-settings-savebar .btn { font-size:12px; padding:4px 8px; } }
    </style>
    @include('akvorado-flow::partials.subnav', ['active' => 'settings'])
    <div class="panel panel-default">
        <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
            <div>
                <strong>Akvorado — Plugin Settings</strong>
                <small class="text-muted"> · Saved in LibreNMS database and override <code>.env</code> immediately (no <code>config:clear</code> needed)</small>
            </div>
            <div>
                @if(!empty($hasStoredOverrides))
                    <span class="label label-info">UI overrides active</span>
                @else
                    <span class="label label-default">Using .env defaults</span>
                @endif
            </div>
        </div>
        <div class="panel-body">

    @if(session('akv_settings_saved'))
        <div class="alert alert-success">{{ session('akv_settings_saved') }}</div>
    @endif
    @if(session('akv_settings_error'))
        <div class="alert alert-danger">{{ session('akv_settings_error') }}</div>
    @endif

    @php
        $akvSecActive = isset($activeSection) && is_string($activeSection) ? $activeSection : null;
        $akvSecList = is_array($settingsSections ?? null) ? $settingsSections : [];
        $akvLayoutLabels = is_array($portPageLayoutLabels ?? null) ? $portPageLayoutLabels : [
            'classic' => 'Classic (current view)',
            'option_a' => 'Option A (Summary dashboard)',
            'option_b' => 'Option B (Port sidebar + stacked hosts)',
        ];
        $akvCurrentLayout = (string) $val('port_page_layout', 'classic');
        $akvMapRows = is_array($exporterMapRows ?? null) ? $exporterMapRows : [];
        $akvResetItems = is_array($resetLossItems ?? null) ? $resetLossItems : [];
    @endphp

    @if($akvSecList !== [])
        <div class="akv-ui-tabs" role="tablist" aria-label="Settings sections" data-akv-settings-nav style="margin-top:0">
            @foreach($akvSecList as $secKey => $secLabel)
                <button type="button" role="tab" class="akv-ui-tab {{ ($akvSecActive === $secKey || ($akvSecActive === null && $secKey === 'connection')) ? 'is-active' : '' }}"
                        aria-selected="{{ ($akvSecActive === $secKey || ($akvSecActive === null && $secKey === 'connection')) ? 'true' : 'false' }}"
                        data-akv-sec-tab="{{ $secKey }}">{{ $secLabel }}</button>
            @endforeach
            <button type="button" class="akv-ui-tab" data-akv-sec-tab="all" aria-selected="false">Show all</button>
        </div>
    @endif

    <form id="akv-settings-form" method="POST" action="{{ route('akvorado.settings.update') }}" data-akv-settings-form>
        @csrf

        <div class="panel panel-default" data-akv-sec-panel="connection">
            <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
                <strong>Connection &amp; Exporter Mapping</strong>
                <button type="button" class="btn btn-default btn-xs" id="akv-test-conn"
                        data-url="{{ route('akvorado.settings.test') }}"
                        data-csrf="{{ csrf_token() }}">
                    <i class="fa fa-plug"></i> Test saved connection
                </button>
            </div>
            <div class="panel-body">
                <div id="akv-test-result" class="alert" style="display:none;margin-bottom:14px"></div>

                <div class="form-group">
                    <label for="akv-set-url">Akvorado Console URL <small class="text-muted"><code>AKVORADO_FLOW_URL</code></small></label>
                    <input id="akv-set-url" type="url" class="form-control" name="settings[url]"
                           placeholder="https://akvorado.example.net"
                           value="{{ $val('url', '') }}" />
                    <p class="help-block">Server-side base URL of the Akvorado Console API (no trailing slash). Must use HTTPS unless plain HTTP is enabled below.</p>
                </div>

                @php
                    $currentTokenMode = (string) old('settings.bearer_token_mode', $tokenMode ?? 'inherit');
                    $sourceBadge = match ($effectiveTokenSource ?? 'none') {
                        'stored' => ['label-success', 'Active: stored UI token (encrypted)'],
                        'env' => ['label-info', 'Active: inherited from .env'],
                        'disabled' => ['label-warning', 'Disabled (ignoring .env)'],
                        default => ['label-default', 'No token configured'],
                    };
                @endphp
                <div class="form-group">
                    <label for="akv-set-token">
                        Bearer Token (optional) <small class="text-muted"><code>AKVORADO_FLOW_TOKEN</code></small>
                        <span class="label {{ $sourceBadge[0] }}" style="margin-left:6px">{{ $sourceBadge[1] }}</span>
                    </label>
                    <div style="display:flex;flex-wrap:wrap;gap:14px;margin:4px 0 8px">
                        <label class="radio-inline">
                            <input type="radio" name="settings[bearer_token_mode]" value="inherit" @checked($currentTokenMode === 'inherit')>
                            Inherit from <code>.env</code>
                        </label>
                        <label class="radio-inline">
                            <input type="radio" name="settings[bearer_token_mode]" value="stored" @checked($currentTokenMode === 'stored')>
                            Use stored UI token
                        </label>
                        <label class="radio-inline">
                            <input type="radio" name="settings[bearer_token_mode]" value="disabled" @checked($currentTokenMode === 'disabled')>
                            Disable bearer token
                        </label>
                    </div>
                    <input id="akv-set-token" type="password" class="form-control" name="settings[bearer_token]" autocomplete="new-password"
                           placeholder="{{ !empty($hasStoredToken) ? 'Saved encrypted token present — enter a new value only to rotate it' : (!empty($hasEnvToken) ? 'Inherited from .env — enter a value to store an encrypted UI override' : 'Enter a bearer token to store encrypted in the database') }}" />
                    <p class="help-block">Stored tokens are encrypted at rest with LibreNMS's application key. Choosing <strong>Disable bearer token</strong> prevents fallback to any <code>AKVORADO_FLOW_TOKEN</code> in <code>.env</code>.</p>
                </div>

                <div class="row">
                    <div class="col-sm-6">
                        <div class="checkbox">
                            <label>
                                <input type="hidden" name="settings[allow_http]" value="0">
                                <input type="checkbox" name="settings[allow_http]" value="1" @checked($checked('allow_http', false))>
                                Allow plain HTTP (lab only) <small class="text-muted"><code>AKVORADO_FLOW_ALLOW_HTTP</code></small>
                            </label>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-sm-6">
                        <div class="form-group">
                            <label for="akv-set-timeout">API Timeout (seconds, 1–60) <small class="text-muted"><code>AKVORADO_FLOW_TIMEOUT_SECONDS</code></small></label>
                            <input id="akv-set-timeout" type="number" min="1" max="60" class="form-control" name="settings[timeout_seconds]" value="{{ $val('timeout_seconds', 7) }}" />
                        </div>
                    </div>
                    <div class="col-sm-6">
                        <div class="form-group">
                            <label for="akv-set-cache">Query Cache TTL (seconds, 0–3600) <small class="text-muted"><code>AKVORADO_FLOW_CACHE_SECONDS</code></small></label>
                            <input id="akv-set-cache" type="number" min="0" max="3600" class="form-control" name="settings[cache_seconds]" value="{{ $val('cache_seconds', 60) }}" />
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="panel panel-default" data-akv-sec-panel="switches">
            <div class="panel-heading"><strong>Switch Matching &amp; Exporter Map</strong></div>
            <div class="panel-body">
                <div class="checkbox">
                    <label>
                        <input type="hidden" name="settings[auto_match_management_ip]" value="0">
                        <input type="checkbox" name="settings[auto_match_management_ip]" value="1" @checked($checked('auto_match_management_ip', false))>
                        Auto-match LibreNMS management IP <small class="text-muted"><code>AKVORADO_FLOW_AUTO_MATCH_IP</code></small>
                    </label>
                </div>
                <div class="form-group" style="margin-top:10px;margin-bottom:0">
                    <label for="akv-set-map">Explicit Exporter Map (JSON) <small class="text-muted"><code>AKVORADO_FLOW_EXPORTER_MAP</code></small></label>
                    <textarea id="akv-set-map" class="form-control" name="settings[exporter_map]" rows="3" style="font-family:monospace;font-size:12px"
                              placeholder='{"123":"192.0.2.10","switch01.example.net":"192.0.2.20"}'>{{ $val('exporter_map', '{}') }}</textarea>
                    <p class="help-block" style="margin-bottom:0">JSON object mapping LibreNMS device IDs or hostnames to the exporter source IP Akvorado receives.</p>
                </div>
            </div>
        </div>

        <div class="panel panel-default" data-akv-sec-panel="features">
            <div class="panel-heading"><strong>UI &amp; Navigation</strong></div>
            <div class="panel-body">
                <div class="form-group" style="max-width:420px;margin-bottom:14px">
                    <label for="akv-set-port-layout">Port page layout
                        <details class="akv-ui-env-tip" style="display:inline"><summary aria-label="Environment variable name">i</summary><code>AKVORADO_FLOW_PORT_PAGE_LAYOUT</code></details>
                    </label>
                    <select id="akv-set-port-layout" class="form-control" name="settings[port_page_layout]">
                        @foreach($akvLayoutLabels as $lVal => $lLabel)
                            <option value="{{ $lVal }}" @selected($akvCurrentLayout === $lVal)>{{ $lLabel }}</option>
                        @endforeach
                    </select>
                    <p class="help-block" style="margin-bottom:0">Choose <strong>Classic</strong> (default), <strong>Option A</strong> (Summary dashboard), or <strong>Option B</strong> (Port sidebar + stacked hosts). Admins can also preview any layout with <code>?layout=option_a</code> or <code>?layout=option_b</code>.</p>
                </div>
                <div class="row">
                    <div class="col-sm-6">
                        <div class="checkbox">
                            <label>
                                <input type="hidden" name="settings[device_tab]" value="0">
                                <input type="checkbox" name="settings[device_tab]" value="1" @checked($checked('device_tab', true))>
                                Register Akvorado Device Tab <small class="text-muted"><code>AKVORADO_FLOW_DEVICE_TAB</code></small>
                            </label>
                        </div>
                        <div class="checkbox">
                            <label>
                                <input type="hidden" name="settings[overview_panel]" value="0">
                                <input type="checkbox" name="settings[overview_panel]" value="1" @checked($checked('overview_panel', false))>
                                Show “Akvorado — Switch Traffic” panel on Device / Switch Overview <small class="text-muted"><code>AKVORADO_FLOW_OVERVIEW_PANEL</code></small>
                            </label>
                        </div>
                        <div class="checkbox">
                            <label>
                                <input type="hidden" name="settings[show_direct_link]" value="0">
                                <input type="checkbox" name="settings[show_direct_link]" value="1" @checked($checked('show_direct_link', false))>
                                Show "Open in Akvorado" button <small class="text-muted"><code>AKVORADO_FLOW_SHOW_LINK</code></small>
                            </label>
                        </div>
                    </div>
                    <div class="col-sm-6">
                        <div class="checkbox">
                            <label>
                                <input type="hidden" name="settings[inventory_enabled]" value="0">
                                <input type="checkbox" name="settings[inventory_enabled]" value="1" @checked($checked('inventory_enabled', true))>
                                Enable Exporter Inventory &amp; Network Top Talkers <small class="text-muted"><code>AKVORADO_FLOW_INVENTORY_ENABLED</code></small>
                            </label>
                        </div>
                        <div class="form-group" style="margin-top:10px">
                            <label for="akv-set-probe">Inventory Activity Probe Window (minutes, 5–1440) <small class="text-muted"><code>AKVORADO_FLOW_INVENTORY_PROBE_MINUTES</code></small></label>
                            <input id="akv-set-probe" type="number" min="5" max="1440" class="form-control" name="settings[inventory_probe_minutes]" value="{{ $val('inventory_probe_minutes', 60) }}" />
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="panel panel-default" data-akv-sec-panel="features">
            <div class="panel-heading"><strong>Enrichment, Filtering &amp; Metadata Bridge</strong></div>
            <div class="panel-body">
                <div class="row">
                    <div class="col-sm-6">
                        <div class="checkbox">
                            <label>
                                <input type="hidden" name="settings[ptr_lookup]" value="0">
                                <input type="checkbox" name="settings[ptr_lookup]" value="1" @checked($checked('ptr_lookup', false))>
                                Enable cached Reverse DNS (PTR) badges <small class="text-muted"><code>AKVORADO_FLOW_PTR_LOOKUP</code></small>
                            </label>
                        </div>
                        <div class="form-group" style="margin-top:8px">
                            <label for="akv-set-ptr-ttl">PTR Cache TTL (seconds, 60–86400) <small class="text-muted"><code>AKVORADO_FLOW_PTR_CACHE_SECONDS</code></small></label>
                            <input id="akv-set-ptr-ttl" type="number" min="60" max="86400" class="form-control" name="settings[ptr_cache_seconds]" value="{{ $val('ptr_cache_seconds', 3600) }}" />
                        </div>
                        <div class="form-group">
                            <label for="akv-set-ptr-max">Max uncached PTR lookups / page (1–50) <small class="text-muted"><code>AKVORADO_FLOW_PTR_MAX_PER_REQUEST</code></small></label>
                            <input id="akv-set-ptr-max" type="number" min="1" max="50" class="form-control" name="settings[ptr_max_per_request]" value="{{ $val('ptr_max_per_request', 20) }}" />
                        </div>
                    </div>
                    <div class="col-sm-6">
                        <div class="checkbox">
                            <label>
                                <input type="hidden" name="settings[advanced_filter]" value="0">
                                <input type="checkbox" name="settings[advanced_filter]" value="1" @checked($checked('advanced_filter', false))>
                                Enable Advanced Akvorado filter box <small class="text-muted"><code>AKVORADO_FLOW_ADVANCED_FILTER</code></small>
                            </label>
                        </div>
                        <div class="checkbox" style="margin-top:12px">
                            <label>
                                <input type="hidden" name="settings[metadata_bridge_enabled]" value="0">
                                <input type="checkbox" name="settings[metadata_bridge_enabled]" value="1" @checked($checked('metadata_bridge_enabled', false))>
                                Enable LibreNMS → Akvorado metadata feed <small class="text-muted"><code>AKVORADO_FLOW_METADATA_BRIDGE</code></small>
                            </label>
                        </div>
                        <div class="form-group" style="margin-top:8px">
                            <label for="akv-set-meta-page">Metadata feed page size (50–5000) <small class="text-muted"><code>AKVORADO_FLOW_METADATA_BRIDGE_PAGE_SIZE</code></small></label>
                            <input id="akv-set-meta-page" type="number" min="50" max="5000" class="form-control" name="settings[metadata_bridge_page_size]" value="{{ $val('metadata_bridge_page_size', 2000) }}" />
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="panel panel-default" data-akv-sec-panel="port_names">
            <div class="panel-heading"><strong>Port Service Names</strong></div>
            <div class="panel-body">
                <input type="hidden" name="settings_custom_port_names_hash" value="{{ $customPortNamesHash ?? '' }}">
                @if(session('akv_settings_latest_custom_ports') !== null)
                    <div class="alert alert-warning" style="margin-bottom:12px">
                        <strong>Latest saved custom port names (for review):</strong>
                        <pre style="margin:6px 0 0;max-height:180px;overflow:auto;font-size:12px">{{ session('akv_settings_latest_custom_ports') }}</pre>
                    </div>
                @endif
                <div class="form-group">
                    <label for="akv-set-custom-ports">Custom Port Names <small class="text-muted"><code>AKVORADO_FLOW_CUSTOM_PORT_NAMES</code></small></label>
                    <textarea id="akv-set-custom-ports" class="form-control" name="settings[custom_port_names]" rows="5" style="font-family:monospace;font-size:12px"
                              placeholder="# One entry per line (blank lines and # comments are preserved)&#10;UDP/51835=WireGuard&#10;8443=UniFi">{{ $val('custom_port_names', '') }}</textarea>
                    <p class="help-block">One entry per line: <code>UDP/51835=WireGuard</code>, <code>TCP/8006=Proxmox</code>, or <code>8443=UniFi</code> (applies to both TCP and UDP). Empty lines and <code>#</code> comments are preserved and can be copied into another installation. Maximum 1,000 entries; names are 1–40 characters and used for display only.</p>
                </div>
                <div class="checkbox" style="margin-bottom:4px">
                    <label>
                        <input type="hidden" name="settings[community_port_names]" value="0">
                        <input type="checkbox" id="akv-set-community-ports" name="settings[community_port_names]" value="1" @checked($checked('community_port_names', false))>
                        Use community port names <small class="text-muted"><code>AKVORADO_FLOW_COMMUNITY_PORT_NAMES</code></small>
                    </label>
                </div>
                <p class="help-block" style="margin-top:2px;margin-bottom:4px">
                    Community names from Wikipedia, including unofficial ports. More names, but some may be wrong.
                </p>
                @php $wikiMeta = is_array($communityPortsMeta ?? null) ? $communityPortsMeta : null; @endphp
                <p class="help-block" style="margin-top:0;margin-bottom:0">
                    Bundled offline from Wikipedia’s
                    <a href="{{ $wikiMeta['source'] ?? 'https://en.wikipedia.org/wiki/List_of_TCP_and_UDP_port_numbers' }}" target="_blank" rel="noopener noreferrer">List of TCP and UDP port numbers</a>@if($wikiMeta && !empty($wikiMeta['revision'])) (revision {{ $wikiMeta['revision'] }}@if(!empty($wikiMeta['revisionDate'])), {{ substr((string) $wikiMeta['revisionDate'], 0, 10) }}@endif, {{ number_format((int) $wikiMeta['entryCount']) }} entries)@endif,
                    licensed under <a href="{{ $wikiMeta['licenseUrl'] ?? 'https://creativecommons.org/licenses/by-sa/4.0/' }}" target="_blank" rel="noopener noreferrer">{{ $wikiMeta['license'] ?? 'CC BY-SA 4.0' }}</a>. LibreNMS never contacts Wikipedia at runtime.
                </p>
            </div>
        </div>

        @php
            $mcpAvailClass = \LibreNMS\Plugins\AkvoradoFlow\Mcp\McpAvailability::class;
            $mcpAvail = array_key_exists('mcpAvailable', get_defined_vars())
                ? (bool) $mcpAvailable
                : (class_exists($mcpAvailClass) ? $mcpAvailClass::isInstalled() : false);
            $mcpUnavailReason = $mcpUnavailableReason ?? ($mcpAvail
                ? null
                : (class_exists($mcpAvailClass) ? $mcpAvailClass::unavailableReason() : 'The official laravel/mcp (^1.4) package is not installed.'));
            $mcpUrl = is_string($mcpEndpointUrl ?? null) && $mcpEndpointUrl !== '' ? $mcpEndpointUrl : '/api/v1/akvorado/mcp';
            $mcpOn = $checked('mcp_enabled', false);
            $fmtJson = static function (array $obj): string {
                $raw = json_encode($obj, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}';
                return (string) preg_replace_callback('/^ +/m', static fn (array $m): string => str_repeat(' ', intdiv(strlen($m[0]), 2)), $raw);
            };
            $agyCli = 'agy mcp add --type http -H "Authorization: Bearer YOUR_TOKEN" librenms-akvorado '.$mcpUrl;
            $agyJson = $fmtJson([
                'mcpServers' => [
                    'librenms-akvorado' => [
                        'serverUrl' => $mcpUrl,
                        'headers' => ['Authorization' => 'Bearer YOUR_TOKEN'],
                    ],
                ],
            ]);
            $claudeCli = 'claude mcp add --transport http librenms-akvorado '.$mcpUrl.' --header "Authorization: Bearer YOUR_TOKEN"';
            $claudeJson = $fmtJson([
                'mcpServers' => [
                    'librenms-akvorado' => [
                        'type' => 'http',
                        'url' => $mcpUrl,
                        'headers' => ['Authorization' => 'Bearer YOUR_TOKEN'],
                    ],
                ],
            ]);
        @endphp
        <div class="panel panel-default" id="akv-ai-mcp-section" data-akv-sec-panel="ai_access">
            <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
                <strong>AI access (MCP)</strong>
                @if(!$mcpAvail)
                    <span class="label label-warning">Unavailable</span>
                @elseif($mcpOn)
                    <span class="label label-success">Enabled</span>
                @else
                    <span class="label label-default">Off by default</span>
                @endif
            </div>
            <div class="panel-body">
                @if(!$mcpAvail)
                    <div class="alert alert-warning" style="margin-bottom:12px">
                        <strong>MCP server unavailable:</strong> {{ $mcpUnavailReason }}
                    </div>
                @endif

                <div class="checkbox" style="margin-top:0">
                    <label>
                        <input type="hidden" name="settings[mcp_enabled]" value="0">
                        <input type="checkbox" id="akv-set-mcp-enabled" name="settings[mcp_enabled]" value="1" @checked($mcpOn) @disabled(!$mcpAvail)>
                        Enable built-in read-only MCP server <small class="text-muted"><code>AKVORADO_FLOW_MCP_ENABLED</code></small>
                    </label>
                </div>

                <p class="help-block" style="margin-top:4px;margin-bottom:6px">
                    The AI app receives the traffic data it asks for, including IP addresses and hostnames.
                </p>
                <p class="help-block" style="margin-top:0;margin-bottom:12px">
                    Create a separate LibreNMS user with only the device and port access the AI needs, and use an API token for that user — the same token can also be used for the LibreNMS API.
                </p>

                <div class="form-group">
                    <label for="akv-mcp-endpoint-url">MCP Endpoint URL</label>
                    <div class="input-group">
                        <input id="akv-mcp-endpoint-url" type="text" class="form-control" readonly value="{{ $mcpUrl }}" style="font-family:monospace;font-size:12px">
                        <span class="input-group-btn">
                            <button type="button" class="btn btn-default akv-copy-btn" data-akv-copy-target="akv-mcp-endpoint-url">Copy</button>
                        </span>
                    </div>
                    <p class="help-block" style="margin-bottom:0">Read-only Streamable HTTP endpoint (<code>POST</code>, authenticated with <code>Authorization: Bearer YOUR_TOKEN</code>, 30 req/min per user). When switched off, all requests return HTTP 404 immediately.</p>
                </div>

                <div class="row" style="margin-top:12px">
                    <div class="col-md-6">
                        <div class="akv-mcp-snippet-head">
                            <strong>Antigravity</strong>
                            <div style="display:flex;gap:4px">
                                <button type="button" class="btn btn-default btn-xs akv-copy-btn" data-akv-copy-target="akv-mcp-agy-cli">Copy CLI</button>
                                <button type="button" class="btn btn-default btn-xs akv-copy-btn" data-akv-copy-target="akv-mcp-agy-json">Copy JSON</button>
                            </div>
                        </div>
                        <pre id="akv-mcp-agy-cli" class="akv-mcp-pre akv-mcp-pre-cli">{{ $agyCli }}</pre>
                        <small class="text-muted" style="display:block;margin-bottom:4px">Or add to <code>~/.gemini/config/mcp_config.json</code>:</small>
                        <pre id="akv-mcp-agy-json" class="akv-mcp-pre">{{ $agyJson }}</pre>
                    </div>
                    <div class="col-md-6">
                        <div class="akv-mcp-snippet-head">
                            <strong>Claude Code</strong>
                            <div style="display:flex;gap:4px">
                                <button type="button" class="btn btn-default btn-xs akv-copy-btn" data-akv-copy-target="akv-mcp-claude-cli">Copy CLI</button>
                                <button type="button" class="btn btn-default btn-xs akv-copy-btn" data-akv-copy-target="akv-mcp-claude-json">Copy JSON</button>
                            </div>
                        </div>
                        <pre id="akv-mcp-claude-cli" class="akv-mcp-pre akv-mcp-pre-cli">{{ $claudeCli }}</pre>
                        <small class="text-muted" style="display:block;margin-bottom:4px">Or add to <code>.mcp.json</code> / <code>~/.claude.json</code>:</small>
                        <pre id="akv-mcp-claude-json" class="akv-mcp-pre">{{ $claudeJson }}</pre>
                    </div>
                </div>
            </div>
        </div>

        <div class="panel panel-default" id="akv-auto-dcc-settings" data-akv-sec-panel="double_counting">
            <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
                <strong>Automatic Double-Counting Detection</strong>
                <a href="{{ route('akvorado.double-counting') }}" class="btn btn-default btn-xs">
                    <i class="fa fa-balance-scale" aria-hidden="true"></i> Open Double Counting Overview
                </a>
            </div>
            <div class="panel-body">
                <div class="row">
                    <div class="col-sm-7">
                        <div class="checkbox" style="margin-top:0">
                            <label>
                                <input type="hidden" name="settings[auto_detect_double_counting]" value="0">
                                <input type="checkbox" id="akv-set-auto-dcc" name="settings[auto_detect_double_counting]" value="1" @checked($checked('auto_detect_double_counting', false))>
                                Detect double counting automatically <small class="text-muted"><code>AKVORADO_FLOW_AUTO_DETECT_DOUBLE_COUNTING</code></small>
                            </label>
                        </div>
                        <p class="help-block" style="margin-top:4px;margin-bottom:0">
                            Off by default. When enabled, LibreNMS’s own scheduler scans exporters hourly, runs detailed SNMP vs. Akvorado checks on switches sending both entering and leaving records, requires two confirming checks at least 1 hour apart before changing a mode, and immediately reverts if a switch stops sending the chosen record type. Manual per-exporter modes always win. Turning this off pauses scheduled queries and makes automatic results inactive without deleting saved history.
                        </p>
                    </div>
                    <div class="col-sm-5">
                        <div class="form-group" style="margin-bottom:0">
                            <label for="akv-set-auto-dcc-limit">Detailed checks per hourly run (1–500) <small class="text-muted"><code>AKVORADO_FLOW_AUTO_DETECT_LIMIT_PER_RUN</code></small></label>
                            <input id="akv-set-auto-dcc-limit" type="number" min="1" max="500" class="form-control" name="settings[auto_detect_limit_per_run]" value="{{ $val('auto_detect_limit_per_run', 100) }}" />
                            <p class="help-block" style="margin-bottom:0">Caps how many exporters run full SNMP + Akvorado checks per hourly run (oldest first).</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="panel panel-default" data-akv-sec-panel="time_limits">
            <div class="panel-heading"><strong>Retention &amp; Historical Time Limits</strong></div>
            <div class="panel-body">
                <div class="row">
                    <div class="col-sm-4">
                        <div class="form-group">
                            <label for="akv-set-ret-days">Historical Lookback Retention (days, 1–365) <small class="text-muted"><code>AKVORADO_FLOW_RETENTION_DAYS</code></small></label>
                            <input id="akv-set-ret-days" type="number" min="1" max="365" class="form-control" name="settings[retention_days]" value="{{ $val('retention_days', 8) }}" />
                            <p class="help-block">Match your Akvorado ClickHouse retention (e.g. <code>90</code> days) to allow investigating older fixed windows.</p>
                        </div>
                    </div>
                    <div class="col-sm-4">
                        <div class="form-group">
                            <label for="akv-set-max-range">Max Custom Range Span (days, 1–90) <small class="text-muted"><code>AKVORADO_FLOW_MAX_RANGE_DAYS</code></small></label>
                            <input id="akv-set-max-range" type="number" min="1" max="90" class="form-control" name="settings[max_range_days]" value="{{ $val('max_range_days', 7) }}" />
                            <p class="help-block">Maximum duration of a single custom time-range query.</p>
                        </div>
                    </div>
                    <div class="col-sm-4">
                        <div class="form-group">
                            <label for="akv-set-hm-days">Max Traffic Heatmap Window (days, 7–180) <small class="text-muted"><code>AKVORADO_FLOW_HEATMAP_MAX_DAYS</code></small></label>
                            <input id="akv-set-hm-days" type="number" min="7" max="180" class="form-control" name="settings[heatmap_max_days]" value="{{ $val('heatmap_max_days', 28) }}" />
                            <p class="help-block">Unlocks 60d, 90d, and 180d heatmap lookback options when increased.</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="panel panel-default" data-akv-sec-panel="features">
            <div class="panel-heading"><strong>Experimental Pages (opt-in)</strong></div>
            <div class="panel-body">
                <p class="help-block" style="margin-top:0">Both pages are off by default. When disabled, they are hidden from menus and navigation and their page, CSV, and API routes return HTTP 404. On upgrade, OT Security stays enabled automatically if <code>ot_zones</code> was previously configured until you explicitly save this setting.</p>
                <div class="row">
                    <div class="col-sm-6">
                        <div class="checkbox">
                            <label>
                                <input type="hidden" name="settings[ot_security_enabled]" value="0">
                                <input type="checkbox" id="akv-set-ot-enabled" name="settings[ot_security_enabled]" value="1" @checked($checked('ot_security_enabled', false))>
                                Enable OT Security page &amp; API <small class="text-muted"><code>AKVORADO_FLOW_OT_SECURITY_ENABLED</code></small>
                            </label>
                        </div>
                    </div>
                    <div class="col-sm-6">
                        <div class="checkbox">
                            <label>
                                <input type="hidden" name="settings[firewall_readiness_enabled]" value="0">
                                <input type="checkbox" id="akv-set-fw-enabled" name="settings[firewall_readiness_enabled]" value="1" @checked($checked('firewall_readiness_enabled', false))>
                                Enable Firewall Readiness page &amp; CSV export <small class="text-muted"><code>AKVORADO_FLOW_FIREWALL_READINESS_ENABLED</code></small>
                            </label>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="panel panel-default" data-akv-sec-panel="features">
            <div class="panel-heading"><strong>OT Security Zones &amp; Approved Communication Matrix</strong></div>
            <div class="panel-body">
                <div class="form-group">
                    <label for="akv-set-ot-zones">Zone CIDR Map (JSON) <small class="text-muted"><code>AKVORADO_FLOW_OT_ZONES</code></small></label>
                    <textarea id="akv-set-ot-zones" class="form-control" name="settings[ot_zones]" rows="3" style="font-family:monospace;font-size:12px"
                              placeholder='{"OT":["10.65.0.0/16"],"IT":["10.10.0.0/16"],"DMZ":["10.20.0.0/24"],"Mgmt":["10.99.0.0/24"]}'>{{ $val('ot_zones', '{}') }}</textarea>
                    <p class="help-block">Map security zone names (e.g. <code>OT</code>, <code>IT</code>, <code>DMZ</code>, <code>Mgmt</code>) to IP/CIDR arrays. Public IPs are automatically classified as <code>Internet</code>.</p>
                </div>
                <div class="form-group" style="margin-bottom:0">
                    <label for="akv-set-ot-matrix">Approved Zone Communication Matrix (JSON) <small class="text-muted"><code>AKVORADO_FLOW_OT_APPROVED_MATRIX</code></small></label>
                    <textarea id="akv-set-ot-matrix" class="form-control" name="settings[ot_approved_matrix]" rows="3" style="font-family:monospace;font-size:12px"
                              placeholder='{"IT":["OT","DMZ","Internet","Mgmt"],"OT":["DMZ","Mgmt"],"DMZ":["IT","OT","Internet"],"Internet":["IT","DMZ"],"Mgmt":["IT","OT"]}'>{{ $val('ot_approved_matrix', '{}') }}</textarea>
                    <p class="help-block">Map each source zone to its list of approved destination zones. Leave as <code>{}</code> to use the built-in Purdue default (disallowing <code>OT → Internet</code>, <code>Internet → OT</code>, <code>OT → IT</code>, and <code>Internet → Mgmt</code>).</p>
                </div>
            </div>
        </div>

        <div class="panel panel-default" data-akv-sec-panel="features">
            <div class="panel-heading"><strong>Site Timezones, Production Shifts &amp; Calendar Schedules</strong></div>
            <div class="panel-body">
                <div class="form-group" style="margin-bottom:0">
                    <label for="akv-set-site-schedules">Per-Location Production Calendars (JSON) <small class="text-muted"><code>AKVORADO_FLOW_SITE_SCHEDULES</code></small></label>
                    <textarea id="akv-set-site-schedules" class="form-control" name="settings[site_schedules]" rows="4" style="font-family:monospace;font-size:12px"
                              placeholder='{"Arad-Plant":{"timezone":"Europe/Bucharest","mode":"shifts","weekdays":[1,2,3,4,5],"shifts":[{"name":"Shift 1","start":6,"end":14},{"name":"Shift 2","start":14,"end":22},{"name":"Shift 3","start":22,"end":6}],"weekend_production":false,"holidays":["2026-12-25"],"shutdown_periods":[{"start":"2026-12-24","end":"2027-01-02","label":"Winter shutdown"}],"backup_windows":[{"day":null,"start":1,"end":3}],"maintenance_windows":[{"day":7,"start":2,"end":5}]}}'>{{ $val('site_schedules', '{}') }}</textarea>
                    <p class="help-block">Map LibreNMS locations (or <code>default</code>) to local <code>timezone</code>, <code>mode</code> (<code>business</code>, <code>24x7</code>, <code>shifts</code>), named <code>shifts</code>, <code>weekend_production</code>, <code>holidays</code>, <code>shutdown_periods</code>, <code>backup_windows</code>, and <code>maintenance_windows</code>. Baselines are bucketed separately by calendar profile (e.g. weekday 3rd shift vs. Sunday 03:00).</p>
                </div>
            </div>
        </div>

    </form>

    @if(Route::has('akvorado.settings.exporter-map.unmapped') && Route::has('akvorado.settings.exporter-map.save'))
        <div class="panel panel-default" style="margin-top:18px" data-akv-sec-panel="switches">
            <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
                <strong>Switch address connections</strong>
                <button type="button" class="btn btn-default btn-xs" id="akv-load-unmapped"
                        data-url="{{ route('akvorado.settings.exporter-map.unmapped') }}"
                        data-save-url="{{ route('akvorado.settings.exporter-map.save') }}"
                        data-csrf="{{ csrf_token() }}">
                    Check unmapped flow addresses
                </button>
            </div>
            <div class="panel-body">
                <div id="akv-unmapped-box" style="display:none;margin-bottom:14px"></div>
                @if(count($akvMapRows) > 0)
                    <div class="table-responsive">
                        <table class="table table-condensed table-striped" style="margin-bottom:0;font-size:12px">
                            <thead><tr><th>Device key</th><th>Sends flows from</th><th>Action</th></tr></thead>
                            <tbody>
                                @foreach($akvMapRows as $mRow)
                                    <tr>
                                        <td><code>{{ $mRow['key'] }}</code></td>
                                        <td><code>{{ $mRow['ip'] }}</code></td>
                                        <td>
                                            <form method="POST" action="{{ route('akvorado.settings.exporter-map.save') }}" style="display:inline">
                                                @csrf
                                                <input type="hidden" name="old_key" value="{{ $mRow['key'] }}">
                                                <input type="hidden" name="remove" value="1">
                                                <button type="submit" class="btn btn-default btn-xs" onclick="return confirm('Remove this switch connection?')">Remove</button>
                                            </form>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <p class="text-muted" style="margin-bottom:0;font-size:12px">No manual switch connections saved yet. Use the button above to find unmapped flow-sending addresses, or edit the JSON map in the form above.</p>
                @endif
            </div>
        </div>
    @endif

    <div class="akv-settings-savebar" data-akv-settings-savebar>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
            <button type="submit" form="akv-settings-form" class="btn btn-primary"><i class="fa fa-save"></i> Save settings</button>
            @if($akvSecActive !== null)
                <button type="submit" form="akv-settings-form" class="btn btn-default" name="settings_section" value="{{ $akvSecActive }}" data-akv-save-active-section="{{ $akvSecActive }}">Save this section only</button>
            @endif
        </div>
        @if(!empty($hasStoredOverrides))
            <div style="text-align:right">
                @if($akvResetItems !== [])
                    <details style="margin-bottom:6px;font-size:12px;text-align:left">
                        <summary style="cursor:pointer">What will be lost on reset ({{ count($akvResetItems) }})</summary>
                        <ul style="margin:6px 0 0;padding-left:18px">
                            @foreach($akvResetItems as $lossItem)
                                <li>{{ $lossItem }}</li>
                            @endforeach
                        </ul>
                    </details>
                @endif
                <button type="submit" form="akv-reset-settings-form" class="btn btn-default"
                        onclick="return confirm('Clear all UI settings and fall back to .env values?')">
                    Reset to .env defaults
                </button>
            </div>
        @endif
    </div>

    @if(!empty($hasStoredOverrides))
        <form id="akv-reset-settings-form" method="POST" action="{{ route('akvorado.settings.reset') }}" style="display:none">
            @csrf
        </form>
    @endif

    @php $recordModeDevices = is_array($recordModeDevices ?? null) ? $recordModeDevices : []; @endphp
    <div class="panel panel-default" style="margin-top:18px;margin-bottom:0">
        <div class="panel-heading"><strong>Traffic records to count (per exporter)</strong></div>
        <div class="panel-body">
            <p class="help-block" style="margin-top:0">
                Switches that send both an entering and a leaving sFlow record for the same traffic can double-count totals.
                Each exporter defaults to <strong>Automatic</strong> (uses automatic detection when enabled, otherwise <strong>All records</strong>). Choosing <strong>All records</strong>, <strong>Leaving only</strong> (<code>InIfName = ""</code>), or <strong>Entering only</strong> (<code>InIfName != ""</code>) by hand always wins and is never changed automatically. Saving the main settings form above preserves both manual overrides and automatic results.
                <a href="{{ route('akvorado.double-counting') }}">Manage all exporters in Double Counting Overview →</a>
            </p>
            @if(count($recordModeDevices) > 0)
                <div class="table-responsive">
                    <table class="table table-condensed table-striped" style="margin-bottom:0;font-size:12px">
                        <thead><tr><th>Device</th><th>Manual setting</th><th>Change</th></tr></thead>
                        <tbody>
                            @foreach($recordModeDevices as $rmd)
                                <tr>
                                    <td><a href="{{ route('device.akvorado', ['device' => $rmd['device_id'], 'section' => 'diagnostics']) }}"><strong>{{ $rmd['name'] }}</strong></a> <small class="text-muted">#{{ $rmd['device_id'] }}</small></td>
                                    <td><code>{{ \LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode::label($rmd['mode']) }}</code></td>
                                    <td>
                                        <form method="POST" action="{{ route('akvorado.exporter-record-mode.store') }}" class="form-inline" style="display:inline-flex;gap:6px;align-items:center">
                                            @csrf
                                            <input type="hidden" name="device_id" value="{{ $rmd['device_id'] }}">
                                            <select name="record_mode" class="form-control input-sm" aria-label="Traffic records to count for {{ $rmd['name'] }}">
                                                @foreach(\LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode::selectionOptions() as $mVal => $mLbl)
                                                    <option value="{{ $mVal }}" @selected($rmd['mode'] === $mVal)>{{ $mLbl }}</option>
                                                @endforeach
                                            </select>
                                            <button type="submit" class="btn btn-default btn-xs">Save</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="text-muted" style="margin:0;font-size:12px">No manual per-exporter overrides saved (all exporters are on <strong>Automatic</strong>).</p>
            @endif
        </div>
    </div>
        </div>
    </div>
</div>

<script>
(function(){
    var btn = document.getElementById('akv-test-conn');
    var box = document.getElementById('akv-test-result');
    if (!btn || !box) return;
    btn.addEventListener('click', function(){
        btn.disabled = true;
        box.style.display = 'block';
        box.className = 'alert alert-info';
        box.textContent = 'Testing connection to Akvorado…';
        fetch(btn.dataset.url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': btn.dataset.csrf || '',
                'Accept': 'application/json'
            },
            body: '{}'
        }).then(function(r){ return r.json(); }).then(function(res){
            box.className = res.ok ? 'alert alert-success' : 'alert alert-danger';
            box.textContent = res.message || (res.ok ? 'Connection succeeded.' : 'Connection failed.');
        }).catch(function(){
            box.className = 'alert alert-danger';
            box.textContent = 'Could not reach the LibreNMS test endpoint.';
        }).finally(function(){
            btn.disabled = false;
        });
    });
})();
(function(){
    var root = document.querySelector('.akv-settings-page');
    if (!root) return;
    function fallbackCopy(text) {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.top = '-9999px';
        ta.style.left = '-9999px';
        document.body.appendChild(ta);
        ta.select();
        var ok = false;
        try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
        document.body.removeChild(ta);
        return ok;
    }
    root.addEventListener('click', function(ev){
        var btn = ev.target && ev.target.closest ? ev.target.closest('.akv-copy-btn') : null;
        if (!btn) return;
        var targetId = btn.getAttribute('data-akv-copy-target');
        var el = targetId ? document.getElementById(targetId) : null;
        if (!el) return;
        var text = (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA') ? el.value : (el.textContent || '');
        var orig = btn.getAttribute('data-akv-orig-label') || btn.textContent;
        btn.setAttribute('data-akv-orig-label', orig);
        function done(ok) {
            btn.textContent = ok ? '✓ Copied' : 'Copy failed';
            clearTimeout(btn._akvCopyTimer);
            btn._akvCopyTimer = setTimeout(function(){ btn.textContent = orig; }, 1600);
        }
        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
            navigator.clipboard.writeText(text).then(function(){ done(true); }).catch(function(){ done(fallbackCopy(text)); });
        } else {
            done(fallbackCopy(text));
        }
    });

    // Save-single-section button wiring & unmapped exporter address loader (C4).
    // Uses name="settings_section" directly on the button so Back/cancelled submits never stick.
    var saveActiveBtn = root.querySelector('[data-akv-save-active-section]');
    var secTabs = root.querySelectorAll('[data-akv-sec-tab]');
    var secPanels = root.querySelectorAll('[data-akv-sec-panel]');
    function showSection(sec) {
        if (!sec || sec === 'all') {
            secPanels.forEach(function(p){ p.hidden = false; });
            if (saveActiveBtn) saveActiveBtn.style.display = 'none';
        } else {
            secPanels.forEach(function(p){
                p.hidden = (p.getAttribute('data-akv-sec-panel') !== sec);
            });
            if (saveActiveBtn) {
                saveActiveBtn.style.display = '';
                saveActiveBtn.setAttribute('data-akv-save-active-section', sec);
                saveActiveBtn.value = sec;
            }
        }
        secTabs.forEach(function(t){
            var on = (t.getAttribute('data-akv-sec-tab') === sec);
            t.classList.toggle('is-active', on);
            t.setAttribute('aria-selected', on ? 'true' : 'false');
        });
    }
    if (secTabs.length > 0 && secPanels.length > 0) {
        secTabs.forEach(function(t){
            t.addEventListener('click', function(){ showSection(t.getAttribute('data-akv-sec-tab') || 'all'); });
        });
        @if($akvSecActive !== null)
            showSection(@json($akvSecActive));
        @endif
    }
    var loadUnmapped = document.getElementById('akv-load-unmapped');
    var unmappedBox = document.getElementById('akv-unmapped-box');
    if (loadUnmapped && unmappedBox) {
        loadUnmapped.addEventListener('click', function(){
            unmappedBox.style.display = 'block';
            unmappedBox.textContent = 'Checking observed flow addresses...';
            fetch(loadUnmapped.getAttribute('data-url'), { headers: { 'Accept': 'application/json' } })
                .then(function(r){ return r.json().then(function(d){ return { ok: r.ok, d: d }; }); })
                .then(function(res){
                    unmappedBox.textContent = '';
                    if (!res.ok || !res.d.ok) {
                        unmappedBox.textContent = (res.d && res.d.message) ? res.d.message : 'Could not load unmapped addresses.';
                        return;
                    }
                    var rows = res.d.unmapped || [];
                    var devices = res.d.devices || [];
                    if (!rows.length) {
                        unmappedBox.textContent = 'Every observed flow-sending address is already matched to a device.';
                        return;
                    }
                    var table = document.createElement('table');
                    table.className = 'table table-condensed';
                    table.style.cssText = 'font-size:12px;margin-bottom:0';
                    var thead = document.createElement('thead');
                    var hr = document.createElement('tr');
                    ['Sends flows from', 'Suggestion', 'Action'].forEach(function(label){
                        var th = document.createElement('th');
                        th.textContent = label;
                        hr.appendChild(th);
                    });
                    thead.appendChild(hr);
                    table.appendChild(thead);
                    var tbody = document.createElement('tbody');
                    rows.forEach(function(row){
                        var tr = document.createElement('tr');
                        var tdIp = document.createElement('td');
                        var code = document.createElement('code');
                        code.textContent = String(row.ip || '');
                        tdIp.appendChild(code);
                        tr.appendChild(tdIp);

                        var tdSug = document.createElement('td');
                        var sug = row.suggestion;
                        if (sug) {
                            var strong = document.createElement('strong');
                            strong.textContent = String(sug.name || '');
                            tdSug.appendChild(strong);
                            var reason = document.createElement('span');
                            reason.className = 'text-muted';
                            reason.textContent = ' (' + String(sug.reason || '') + ')';
                            tdSug.appendChild(reason);
                        } else {
                            var none = document.createElement('span');
                            none.className = 'text-muted';
                            none.textContent = 'No suggestion';
                            tdSug.appendChild(none);
                        }
                        tr.appendChild(tdSug);

                        var tdAct = document.createElement('td');
                        var form = document.createElement('form');
                        form.method = 'POST';
                        form.action = loadUnmapped.getAttribute('data-save-url') || '';
                        form.style.cssText = 'display:inline-flex;gap:6px;align-items:center;flex-wrap:wrap';
                        var csrf = document.createElement('input');
                        csrf.type = 'hidden';
                        csrf.name = '_token';
                        csrf.value = loadUnmapped.getAttribute('data-csrf') || '';
                        form.appendChild(csrf);
                        var ipIn = document.createElement('input');
                        ipIn.type = 'hidden';
                        ipIn.name = 'ip';
                        ipIn.value = String(row.ip || '');
                        form.appendChild(ipIn);

                        if (sug) {
                            var devIn = document.createElement('input');
                            devIn.type = 'hidden';
                            devIn.name = 'device_id';
                            devIn.value = String(sug.device_id);
                            form.appendChild(devIn);
                            var btn = document.createElement('button');
                            btn.type = 'submit';
                            btn.className = 'btn btn-primary btn-xs';
                            btn.textContent = 'Connect';
                            form.appendChild(btn);
                            tdAct.appendChild(form);
                        } else if (devices.length > 0) {
                            var sel = document.createElement('select');
                            sel.name = 'device_id';
                            sel.required = true;
                            sel.className = 'form-control input-sm';
                            sel.style.cssText = 'height:24px;padding:1px 6px;font-size:12px;max-width:190px';
                            var placeholder = document.createElement('option');
                            placeholder.value = '';
                            placeholder.textContent = 'Choose device...';
                            sel.appendChild(placeholder);
                            devices.forEach(function(d){
                                var opt = document.createElement('option');
                                opt.value = String(d.device_id);
                                opt.textContent = String(d.name || ('Device #' + d.device_id));
                                sel.appendChild(opt);
                            });
                            form.appendChild(sel);
                            var btn2 = document.createElement('button');
                            btn2.type = 'submit';
                            btn2.className = 'btn btn-default btn-xs';
                            btn2.textContent = 'Connect';
                            form.appendChild(btn2);
                            tdAct.appendChild(form);
                        }
                        tr.appendChild(tdAct);
                        tbody.appendChild(tr);
                    });
                    table.appendChild(tbody);
                    unmappedBox.appendChild(table);
                    if (res.d.truncated || (res.d.truncatedCount && res.d.truncatedCount > 0)) {
                        var note = document.createElement('p');
                        note.className = 'help-block';
                        note.style.cssText = 'margin:6px 0 0';
                        note.textContent = (res.d.truncatedCount > 0)
                            ? ('Showing the 50 busiest unmapped addresses (' + res.d.truncatedCount + ' more omitted).')
                            : 'Note: Akvorado returned its maximum number of addresses; busier switches are shown first.';
                        unmappedBox.appendChild(note);
                    }
                })
                .catch(function(){ unmappedBox.textContent = 'Could not load unmapped addresses.'; });
        });
    }
})();
</script>
