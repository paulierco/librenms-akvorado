# Changelog

## v0.12.1

- Fix **Akvorado — Settings** menu item and Plugin Admin settings page not appearing for admins: LibreNMS's `PluginManager::call()` injects an empty `App\Models\User` into `authorize(User $user)` when called without explicit user args, so `AkvoradoSettings` and `AkvoradoSettingsMenu` now check `Gate::allows('plugin.admin')` against the authenticated user.

## v0.12.0

- Add a native LibreNMS **Akvorado Settings** UI (**Overview → Plugins → Akvorado — Settings** and **Plugin Admin → Settings**, restricted to `plugin.admin` users) so all `.env` options (Console URL, bearer token, exporter map JSON, auto-match IP, timeouts/cache, PTR lookups, advanced filter, metadata bridge, and UI toggles) can be configured directly from the web UI.
- Saved UI settings are stored in LibreNMS's `plugins` table, take effect immediately without running `config:clear`, and override `.env` values while unset fields seamlessly inherit from `.env`.
- Include secret-safe bearer token handling (never echoed into HTML; leave blank to keep or check to clear), strict URL & JSON exporter map validation, a live **Test saved connection** button, and a one-click **Reset to `.env` defaults** action.

## v0.11.0

- Add **Flows/s (`fps`)** metric support (`units: "fps"`) across the device Akvorado tab, Network-wide Top Talkers, and canvas charts (`fps` / `kfps` / `Mfps`).
- Compute **95th percentile (`P95`)** over completed buckets (zero extra API calls), display it on the Average stat cards, and plot dashed `P95` reference lines on the main traffic chart.
- Add a stacked **Top `<dimension>` over time** chart on the **Top talkers** tab reusing the existing ranking time-series response (zero extra API calls).
- Add a **Mirror In/Out** toggle on selected-port traffic charts to plot `InIf` above zero and `OutIf` mirrored below zero (persisted in `localStorage`).
- Auto-discover remaining optional Akvorado schema dimensions when advertised (`InIfDescription`, `OutIfDescription`, `InIfProvider`, `OutIfProvider`, `ASPath`, `BGPCommunities`, and `IPTTL` with `ip_ttl` filter/drill-down).

## v0.10.0

- Add **Rank by** (`limitType`: Average sustained, Peak burst `max`, Latest bucket `last`) on both the device Akvorado tab and Network-wide Top Talkers to surface short traffic bursts as well as sustained heavy hitters.
- Expand auto-discovered dimensions from `/api/v0/console/configuration` (`SrcPort`, `Proto`, `EType`, `InIfName`, `OutIfName`, `InIfBoundary`, `OutIfBoundary`, `InIfConnectivity`, `OutIfConnectivity`, `NextHop`, `BGPNextHop`, `TCPFlags`, `ForwardingStatus`, `Dscp`), with schema-gated filter inputs and click-to-filter drill-downs.
- Add three new Sankey diagram perspectives: **Input port → Service port**, **Source AS → Destination AS**, and **Source Country → Destination Country** (the latter two shown automatically when advertised).
- Add an **Akvorado collector & advertised schema** card in **Flow diagnostics** displaying latest ingested flow liveness (`widget/flow-last`), configured `dimensions-limit`, and advertised dimensions; dynamically respect Akvorado's advertised `dimensions-limit` in exporter probes.
- Add an opt-in **Advanced Akvorado filter** input (`AKVORADO_FLOW_ADVANCED_FILTER=true`, off by default) with live server-side validation (`/filter/validate`) and autocomplete (`/filter/complete`), always parenthesized inside the authorized exporter/port scope.

## v0.9.2

- Switch **Top by `<dimension>`** and **Top conversations** cards to full-width layouts (eliminating the empty right half on Top Talkers and Conversations tabs).
- Add borderless alternating zebra-striped rows (light gray in light mode, native `#353a41` in dark mode, with hover tint and tabular numeric alignment) across Top Talkers, Most Active Peers, Conversations, Protocol/Port Mix legend, and Network-wide Top Talkers.
- Align all Top Talkers progress bars vertically in a 3-column grid so rows with LibreNMS/PTR badges never shift bar positions.
- Add a centered `⇄` divider between **Sources** and **Destinations** in **Most active peers from top returned conversations**.

## v0.9.1

- Deduplicate active-filter chips and fixed-window banners on the device tab so only one clean bar renders while preserving chips on the standalone Port tab.
- Keep the current sub-tab (`Top talkers`, `Conversations`, `Communications map`, `Port health`) when clicking time-range pills, `← Prev` / `Next →` step links, or active filter chips.
- Upgrade Exporter Inventory with an **Observed sending only** filter, true cross-page busiest-exporter sorting (across up to 2,000 authorized devices), and multi-field search (`hostname`, `display`, `sysName`).
- Add smarter auto-refresh with a live countdown that pauses while hovering charts or typing in filters, plus a manual **Refresh now** button.
- Polish Protocol / port mix donut with slice hover highlights, clickable legend color swatches to pop out slices without leaving the page, and `Tbps` rate formatting.
- Add the `15m` lookback preset to Flow Diagnostics, Historical Overlay, and Port Comparison, and add a `Tooltips: UTC / Local + UTC` toggle to the Traffic Heatmap.
- Add power-user keyboard shortcuts on the device tab (`1`–`5` switch tabs, `[` / `]` step windows, `r` reloads; ignored inside inputs).

## v0.9.0

- Fix Sankey diagram rightmost column header clipping (`OutIfName` right-aligned inside SVG bounds), fix ribbon hover reset opacity, and add node-hover path highlighting (dims unrelated ribbons when hovering a port or IP).
- Add one-click time-range preset pills (`15m`, `1h`, `6h`, `24h`, `7d`) and `← Prev` / `Next →` window stepping buttons on the device investigation tab.
- Add always-visible removable active filter chips right below the investigation bar.
- Add **Hide non-IP (`::`)** toggle and **Exclude** filters (`exclude_host`, `exclude_port`) plus one-click `−` exclude buttons on Top Talkers, Conversations, Most Active Peers, and Detailed Flows rows.
- Add click-to-filter drill-down and drawer inputs for **Source AS**, **Destination AS**, **Source country**, and **Destination country** (optional fields gated on Akvorado schema advertisement).
- Add live search, status filter pills (**All**, **Observed**, **Not observed**, **SNMP active & unobserved**), and clickable Port / SNMP In / SNMP Out sorting to the **Port visibility** table.
- Add opt-in bounded & cached Reverse DNS (`PTR`) hostname badges (`AKVORADO_FLOW_PTR_LOOKUP=true`) for non-LibreNMS IPs.
- Add a **Network-wide Top Talkers** page (`/plugin/akvorado/top-talkers`) scoped strictly to the viewer's authorized exporters, plus native LibreNMS **Plugins** top-menu entries for Top Talkers and Exporter Inventory.

## v0.8.2

- Fix Blade template parse error in `panel.blade.php` (and prevent the same issue in `period-comparison.blade.php` and `port-investigation.blade.php`) caused by nested parentheses inside inline `@php(...)` directives by switching them to `@php ... @endphp` blocks.
- Add `tests/blade-compile.php` to statically guard against nested inline `@php(...)` calls and compile/lint every Blade template against Laravel's Blade compiler.

## v0.8.1

- Fix the Protocol / port mix donut aspect ratio so it renders as a true 1:1 circle instead of a horizontally squashed oval (previously clamped to 210×185 inside a 185×185 box).
- Make donut slices interactive: click any slice to smoothly pop it outward like a pizza slice and reveal its percentage outside the ring (plus its bitrate and label in the center); click the slice again (or the center hole) to snap it back in.

## v0.8.0

- Enrich matching IPv4 and IPv6 addresses in top talkers, conversations, previous-period comparisons, and Sankey tables with clickable badges linking to authorized LibreNMS devices and interfaces (`IpEnricher`).
- Auto-discover `DstAS`, `SrcCountry`, and `DstCountry` rankings when advertised by Akvorado's configuration endpoint.
- Add one-click **Inspect peak (±5m)** zoom links on Peak completed stat cards.
- Annotate well-known TCP/UDP service names (HTTPS, QUIC, DNS, WireGuard, BGP, etc.) and make Protocol/Port mix legend entries clickable drill-down filters.
- Show recent average L3 traffic per exporter and add a **Busiest exporters** sort option on the Exporter Inventory page.
- Declutter the investigation form with a collapsible **Filters & grouping** drawer (with active-filter count badge), inline interface search filter, right-aligned panel header actions, a persistent **UTC / Local** chart timezone toggle with local-time preview on custom ranges, and an opt-in **Auto-refresh** selector on rolling windows.

## v0.7.30

- Restore `limit: 50` on `ExporterAddress` verification and inventory probes so Akvorado Consoles with default `dimensions-limit: 50` do not reject the check, while triggering the targeted `limit: 1` per-exporter fallback once 50 exporters are returned.

## v0.7.29

- Preserve multi-bucket zero-traffic outages on rolling charts and keep all completed buckets on historical fixed windows.
- Respect LibreNMS Plugin Manager enablement across the device tab, inventory, metadata bridge, CSV exports, saved views, and alert links.
- Exclude soft-deleted LibreNMS ports from interface selectors and duplicate-name checks in Traffic heatmap and Port comparison.
- Parallelize Akvorado Console API queries using `Http::pool()`, skip unrelated dashboard queries during CSV exports, and replace per-member LAG coverage loops with pooled grouped queries and batched port lookups.
- Stop caching transient Console failures across schema dimensions, Sankey maps, diagnostics, heatmaps, historical overlays, and previous-period comparisons, and scope all cache keys by configured Console URL.
- Canonicalize IPv4-mapped IPv6 and IPv6 shorthand in exporter verification, raise exporter probe limits to 250 with a per-exporter fallback, and warn in Flow diagnostics when `AKVORADO_FLOW_EXPORTER_MAP` contains invalid JSON.
- Overhaul the metadata bridge to authorize in SQL before pagination, eager-load ports without N+1 queries, fail closed without a user, honor explicit exporter mappings, keep temporarily down devices and unlabelled ports enriched, and handle empty `sysName` fallbacks safely.
- Fix period-comparison alignment when buckets have gaps, handle aggregate ports with direct inbound flow observations, update dark-mode Canvas charts live on theme toggle, fix dark-mode table link contrast and peak stat labels, and add configurable `AKVORADO_FLOW_TIMEOUT_SECONDS` / `AKVORADO_FLOW_CACHE_SECONDS` plus GitHub Actions CI.

## v0.7.28

- Show an hourly traffic heatmap for a device or selected port over the last 1, 7, 14, or 28 days or a fixed UTC window.

## v0.7.27

- Download incident CSVs for conversations, detailed flows, previous-period changes, filtered map paths, and two-port comparisons. Include UTC time bounds, units, and ranking limits.

## v0.7.26

- Set exact UTC start and end times on the device tab and save named investigation views per LibreNMS user and device.

## v0.7.25

- Compare two ports on the same device over one time window. Overlay their ingress and egress SNMP and Akvorado L2 rates and show traffic shares across matched buckets.

## v0.7.24

- Filter by IPv4 or IPv6 CIDR and add reported prefix, VLAN, and MAC grouping where the Console advertises those fields. VLAN and MAC filters appear for enabled schema fields.

## v0.7.23

- Show exporter-wide unknown ingress and egress shares over time in Flow diagnostics, with exact bucket values and gaps for unavailable measurements.

## v0.7.22

- Recheck leading IP conversations that rank in only one period to distinguish missed rankings, no sampled traffic, and unavailable rechecks.

## v0.7.21

- Add a historical SNMP and Akvorado L2 overlay for a selected port with aligned averages and gaps for missing data.

## v0.7.20

- Show all device ports on a single visibility page. Keep collector requests batched and preserve SNMP rows when flow checks are unavailable.

## v0.7.19

- Added a per-device port visibility table with latest SNMP rates and separate ingress and egress observations.

## v0.7.18

- Link from port alert templates to the affected LibreNMS port and a window around the alert with previous-period comparison enabled.

## v0.7.17

- Added previous-period comparison and fixed-time incident sharing.

## v0.7.16

- Added on-demand exporter diagnostics with query status, latest nonzero flow bucket, and unknown ingress and egress shares.
- Added known-path and unknown-ingress filters to the communications map, with the excluded share of ranked bitrate.
- Preserved link-aggregate member scope when updating the map.

## v0.7.15

- Made the device tab available on authorized devices whether or not their exporters appear in recent results.
- Added separate guidance for missing mappings, unavailable exporter verification, and empty traffic results.

## v0.7.14

- Added a host IP filter that matches either endpoint of a conversation.
- Restricted SNMP coverage comparisons to comparable L2 flow queries and rolling windows.
- Distinguished unknown ingress from unknown egress and corrected the map’s attribution denominator.

## v0.7.9–v0.7.13

- Added dark-mode support, refined unknown-interface display, and improved installation guidance for LibreNMS’s plugin synchronization.
- Added an authenticated, opt-in LibreNMS interface metadata feed and per-member coverage when membership is available.
- Used LibreNMS’s discovered port-stack relationships for live LAG membership.

## v0.7.0–v0.7.8

- Added the interactive communications map, link-aggregation views, and per-direction traffic and coverage summaries.
- Improved flow-window calculations, exporter visibility, and rendering checks.

## Earlier versions

- Introduced device and port investigation, traffic charts, conversations, exporter inventory, and synchronized LibreNMS SNMP history.
