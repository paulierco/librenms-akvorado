<?php

declare(strict_types=1);

return [
    // Server-side Akvorado console base URL. This must be a trusted internal endpoint.
    'url' => rtrim((string) env('AKVORADO_FLOW_URL', ''), '/'),
    'bearer_token' => (string) env('AKVORADO_FLOW_TOKEN', ''),
    // HTTP is allowed ONLY when explicitly opted in for a lab; use HTTPS in production.
    'allow_http' => (bool) env('AKVORADO_FLOW_ALLOW_HTTP', false),
    'timeout_seconds' => (int) env('AKVORADO_FLOW_TIMEOUT_SECONDS', 7),
    'cache_seconds' => (int) env('AKVORADO_FLOW_CACHE_SECONDS', 60),
    // JSON object: {"123":"192.0.2.10","sw01.example.com":"192.0.2.10"}
    // An explicit map is needed when the exporter uses a different address.
    'exporter_map' => (string) env('AKVORADO_FLOW_EXPORTER_MAP', '{}'),
    'auto_match_management_ip' => (bool) env('AKVORADO_FLOW_AUTO_MATCH_IP', false),
    'show_direct_link' => (bool) env('AKVORADO_FLOW_SHOW_LINK', false),
    // Native-looking device tab: internal LibreNMS tab registry, version-sensitive.
    'device_tab' => (bool) env('AKVORADO_FLOW_DEVICE_TAB', true),
    // Previous v0.1 inline overview card is disabled when using the top tab.
    'overview_panel' => (bool) env('AKVORADO_FLOW_OVERVIEW_PANEL', false),
    // 60 minutes by default to cap expensive historical queries.
    'window_minutes' => 60,
    'max_conversations' => 10,
    'inventory_enabled' => (bool) env('AKVORADO_FLOW_INVENTORY_ENABLED', true),
    // Default false: publish a single unified "Akvorado" menu item with shared sub-navigation.
    // Set true to restore all 10 separate top-level Plugins menu entries.
    'legacy_flat_menus' => (bool) env('AKVORADO_FLOW_LEGACY_FLAT_MENUS', false),
    'inventory_cache_seconds' => 300,
    // Window for the single cached ExporterAddress probe that answers "is this exporter
    // sending flows now". Clamped in code to 5–1440 minutes; one probe, not per device.
    'inventory_probe_minutes' => (int) env('AKVORADO_FLOW_INVENTORY_PROBE_MINUTES', 60),
    // Opt-in LibreNMS -> Akvorado metadata feed (Akvorado `static` provider `exporter-sources`).
    // Off by default: it exposes device/interface identity to whatever token you point at it.
    'metadata_bridge_enabled' => (bool) env('AKVORADO_FLOW_METADATA_BRIDGE', false),
    'metadata_bridge_page_size' => (int) env('AKVORADO_FLOW_METADATA_BRIDGE_PAGE_SIZE', 2000),
    'max_ports_in_selector' => 1500,
    // Per-tab query budget. Optional datasets degrade gracefully if unsupported.
    'max_top_rows' => 12,
    // Opt-in reverse DNS (PTR) fallback for non-LibreNMS IPs. Off by default to avoid
    // external DNS latency; bounded by cache TTL, per-request cap, and wall-clock budget.
    'ptr_lookup' => (bool) env('AKVORADO_FLOW_PTR_LOOKUP', false),
    'ptr_cache_seconds' => (int) env('AKVORADO_FLOW_PTR_CACHE_SECONDS', 3600),
    'ptr_max_per_request' => (int) env('AKVORADO_FLOW_PTR_MAX_PER_REQUEST', 20),
    // Opt-in advanced Akvorado filter expression input (off by default). When enabled,
    // user expressions are validated via Akvorado's /filter/validate endpoint and always
    // parenthesized inside the authorized ExporterAddress (and selected port) scope.
    'advanced_filter' => (bool) env('AKVORADO_FLOW_ADVANCED_FILTER', false),
    'retention_days' => max(1, min(365, (int) env('AKVORADO_FLOW_RETENTION_DAYS', 8))),
    'max_range_days' => max(1, min(90, (int) env('AKVORADO_FLOW_MAX_RANGE_DAYS', 7))),
    'heatmap_max_days' => max(7, min(180, (int) env('AKVORADO_FLOW_HEATMAP_MAX_DAYS', 28))),
    'ot_zones' => (string) env('AKVORADO_FLOW_OT_ZONES', '{}'),
    'ot_approved_matrix' => (string) env('AKVORADO_FLOW_OT_APPROVED_MATRIX', '{}'),
    // Experimental pages are opt-in (off by default). Leave AKVORADO_FLOW_OT_SECURITY_ENABLED
    // unset (null) so existing installations with configured ot_zones keep OT Security enabled
    // on upgrade until an administrator explicitly toggles the setting.
    'ot_security_enabled' => ($akvOtEnv = env('AKVORADO_FLOW_OT_SECURITY_ENABLED')) === null || $akvOtEnv === ''
        ? null
        : filter_var($akvOtEnv, FILTER_VALIDATE_BOOLEAN),
    'firewall_readiness_enabled' => (bool) env('AKVORADO_FLOW_FIREWALL_READINESS_ENABLED', false),
    // Optional JSON object mapping LibreNMS location names (or "default") to timezone/shift/maintenance schedules.
    'site_schedules' => (string) env('AKVORADO_FLOW_SITE_SCHEDULES', '{}'),
    // Custom display-only port service names (one entry per line: UDP/51835=WireGuard or 8443=UniFi).
    'custom_port_names' => (string) env('AKVORADO_FLOW_CUSTOM_PORT_NAMES', ''),
    // Opt-in bundled Wikipedia community port names (CC BY-SA 4.0). Off by default.
    'community_port_names' => (bool) env('AKVORADO_FLOW_COMMUNITY_PORT_NAMES', false),
    // Per-exporter "Traffic records to count" manual overrides keyed by LibreNMS device ID:
    // {"42":"leaving","43":"entering","44":"all"} (absent device ID = Automatic).
    'exporter_record_modes' => (string) env('AKVORADO_FLOW_EXPORTER_RECORD_MODES', '{}'),
    // Opt-in automatic double-counting detection for large fleets (default OFF).
    // When off, no scheduled queries run and automatic results are inactive (but kept stored).
    'auto_detect_double_counting' => (bool) env('AKVORADO_FLOW_AUTO_DETECT_DOUBLE_COUNTING', false),
    // Maximum number of exporters checked in detail per hourly run (1-500, default 100).
    'auto_detect_limit_per_run' => max(1, min(500, (int) env('AKVORADO_FLOW_AUTO_DETECT_LIMIT_PER_RUN', 100))),
    // Compact map of active automatic non-default modes ({"42":"leaving"}) maintained by the
    // scheduled detector. Written once per run; detailed measurements live in devices_attribs.
    'auto_exporter_record_modes' => (string) env('AKVORADO_FLOW_AUTO_EXPORTER_RECORD_MODES', '{}'),
    // Built-in, read-only MCP server (POST /api/v1/akvorado/mcp). Off by default.
    'mcp_enabled' => (bool) env('AKVORADO_FLOW_MCP_ENABLED', false),
    // Default port/switch page layout: classic (default), option_a, or option_b.
    'port_page_layout' => in_array(strtolower(trim((string) env('AKVORADO_FLOW_PORT_PAGE_LAYOUT', 'classic'))), ['classic', 'option_a', 'option_b'], true)
        ? strtolower(trim((string) env('AKVORADO_FLOW_PORT_PAGE_LAYOUT', 'classic')))
        : 'classic',
    // LAG membership comes from LibreNMS IF-MIB ports_stack only. No scheduled collection
    // exists in this plugin: a mapping written by an ad-hoc CLI run must never be presented
    // as current fact, so there is no persisted discovery file to expire or trust.
];
