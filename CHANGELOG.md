# Changelog

## v0.44.0

- **Accuracy & Akvorado 2.0.0 compatibility:**
  - Switched CIDR prefix filters from `=` to `<<` (and `exclude_host` from `!=` to `!<<`) in `IpInvestigatorService::buildFilter()`, `DependencyMapService`, and `FlowQuery` (preserving `=`/`!=` for IP and MAC targets) so subnet queries and exclusions work on Akvorado 2.0.0–2.0.4 as well as newer versions.
  - Bumped IP Investigator cache keys from `v0421` to `v0440` so upgrades from v0.43.1 do not trigger false `"Intra-subnet traffic query failed"` warnings from stale cached CIDR entries.
  - Applied the 100 Kbps `snmp_bps / 2` display floor on Exporter Health's `X.XX× vs SNMP/2` ratio badge so near-zero SNMP switches do not print misleading huge red ratios.
  - Fixed Option A vendor-default alias shortening to require `/` in the interface name (keeping real aliases like `HP Server 1` or `Cisco AP 24` on bare-number ports).
  - Updated BUM troubleshooting to accept `IPV6-ICMP` alongside `58`/`ICMPV6`, sum neighbor discovery rows, and append ICMPv6 rows from the unfiltered top-ports query when the discovery query succeeds.
  - Added `internal_avg_*` (float, `0.0` for non-CIDR targets) to the `investigate_ip` MCP tool response and documented `internalAvg` / `internal_avg_*` in `docs/openapi-v1.yaml` and `docs/mcp.md`.
- **Diagnostics, sorting & chart polish:**
  - Widened `.akv-diag-dl` `<dt>` labels (`195px`, wrapping enabled) in Flow diagnostics so long labels no longer truncate.
  - Applied natural interface sorting (`strnatcasecmp`) on device port lists (`AkvoradoTab` and `PortVisibility`).
  - Preselected the busiest other port as Port B in Compare ports (`suggestedSecondId`) without auto-running the comparison.
  - Extracted `QosAnalysisService::DSCP_DIMENSIONS` and `resolveDscpDimension()`, styled unsupported QoS notices as `alert-info`, and hid the Option A **QoS / DSCP** menu link only when advertised dimensions load non-empty without a DSCP field.
  - Made time-axis tick density responsive on narrow screens (`chart-script.blade.php`), moved crosshair/touch-action styling onto `canvas[data-akv-zoomable="1"]` so non-zoomable Option B charts stay normal, and aligned **Services** and **Port health** top edges in Option A's desktop grid (`display: contents`).
- **Honest confidence & consistent host cells:**
  - Added `baseline_samples`, `baseline_basis` (`calendar`/`hour`/`overall`), and `baselineSampleCount` to `AnomalyDetectionService`, showing the actual day profile from `classifyActivityPeriod()` and baseline sample count in the Anomalies view.
  - Added `dateReliable` (`rSquared >= 0.5`) to `CapacityForecastService`, fixed the dropped minus sign on negative 30/90-day growth KPIs, and replaced weak-trend projected calendar dates with `"Trend too weak to estimate a date"`.
  - Standardized host display via `HostCell::fromEnrichment()` + `partials/host-cell` across LAN port view, IP Investigator, BUM source addresses, and Anomalies new conversations (resolving `ipDevices` inside `AkvoradoTab`).
- **Single Option A shell, Settings save bar & polish:**
  - Added a single Option A control bar & tab shell at the top of `akvorado.blade.php` (hiding the duplicate Classic heading/toolbar for `option_a` only while keeping Classic unchanged), carried admin `?layout=` previews across tab links, presets, resets, LAG links, custom time range, and query forms (never persisted to saved views), added `data-akv-nav-group` and missing More links (`timeline`, `bum`, `qos`, `lag-analysis`), and kept tool sections from highlighting Summary.
  - Merged redundant **Top conversations** into **Conversation explorer** for `option_a` when detailed flows are present (preserving both CSV download links; Classic keeps both cards).
  - Resolved hostnames in the talkers chart legend (`panel.blade.php`, with IP in tooltip and disambiguated duplicate names).
  - Fixed a pre-existing `TypeError` on Option A whole-switch Summary when calling `LagMembers::isLagPort(null)`.
  - **Note for Classic views:** Classic also picks up natural interface sorting (`strnatcasecmp`), hostname labels in the talkers chart legend, and the `<<` / `!<<` CIDR filter operators.
  - Moved the **Settings** save bar outside the main `<form>` with `form="akv-settings-form"` and sticky bottom positioning (`dark`-mode aware) so it stays reachable across sections.
  - Added a concise hint on **Network top talkers** linking hosts to IP Investigator for single-switch measurement.

## v0.43.2

- **Accuracy fixes from live `v0.43.1` screenshot review:**
  - **Exporter Health (B1, B2, B10):** Stopped adding unstacked `ieee8023adLag` / virtual LAG rows on top of operational physical ports in `fetchDeviceSnmpBps()` (switches without `ports_stack` rows such as AOS7 `switch0-7` previously double-counted LAG SNMP traffic). Added per-row `Flow/(SNMP/2)` ratio display in Exporter Health, flagged ratios `> 1.75×` even when unknown ingress is `0%`, and added a 100 Kbps traffic floor before warning `"may report traffic twice"`.
  - **IP Investigator (B3):** Added an intra-subnet (`SrcAddr << CIDR AND DstAddr << CIDR`) query for CIDR targets, subtracted internal traffic once from `totalBytes`, and labeled intra-subnet flows `↔ Internal` (showing `src → dst`) instead of `← Inbound`. Suppressed duplicate `IP IP` badges when a resolved name equals its address.
  - **Dependencies (B4):** Stopped copying `recentBps` into `typicalBps` for baseline-absent `newly_observed` rows (renders `—` instead), and preserved measured bitrates returned by targeted verification checks.
  - **BUM Troubleshooting (B5):** Added a direct `(DstPort = … OR …)` query for `DISCOVERY_PORTS` (compatible with Akvorado 2.0.0+) so low-volume mDNS/SSDP/discovery flows are not hidden outside the top 50 traffic ports.
  - **Site Overview & Port visibility (B6, B8, B14):** Updated **Needs attention** copy to include `Degraded` switches and preserved active location/group/OS/role filters on `"Show switches"`; clarified `"X sending of Y authorized devices in current scope (60m averages, refreshed every 5m)"`; renamed `"SNMP active & unobserved"` to `"Missing one or both directions"`.
  - **Option A Summary (B7, polish):** Added the inbound SNMP dashed line and reported both In/Out match percentages; avoided repeating known vendor-default aliases like `Alcatel-Lucent OS NI 2/1/24` (while keeping real aliases like `Server 1`); clarified `"largest IP host is X%"`; added disclosure arrows on the **Filters & tools** summary.
  - **Who uses it tail rule (B11):** Updated `FlowFormatter::groupedSeries()` to use `completedEnd()` on the summed series (for 4+ bins) so stacked talker charts match `line()` and avoid a false right-edge drop.
- **Built-in port names:** Added `UDP/5405` (`Corosync`) and `TCP/8007` (`Proxmox Backup`) to `FlowFormatter::builtInServiceName()` (custom Settings entries still take precedence).
- **Compatibility note:** The new `> 1.75×` disagreement rule (with a minimum SNMP floor of 100 Kbps) can turn `akvorado:check-health` from `OK` to `WARNING` on switches that are genuinely double-counting with 0% unknown ingress. Classic views also pick up the two new built-in service names, the matched tail rule on 4+ bin stacked charts, and the clearer Port visibility filter label.

## v0.43.1

- **Option A Summary accuracy & polish:**
  - Computed pre-truncation `rankingsTotal` and `portBreakdownTotal` in `FlowFormatter` / `TrafficService` (leaving `rankings()` and `portBreakdown()` return shapes unchanged for Classic, API, and MCP) so host answer headlines and service shares reflect total traffic instead of only top-N rows. Stale cached panels lacking totals omit percentages instead of guessing.
  - Fixed Summary display bugs: formatted `::` as `Non-IP` with no subtitle, stopped repeating unnamed IP addresses under themselves, stopped duplicating service labels like `UDP/17012 UDP/17012`, and replaced empty `—` whole-switch KPIs with **Average**, **Peak**, and **95th percentile** (plus `Updated … UTC`).
  - Realigned Summary into one `1.8fr / 1fr` two-column grid: **Services** and **Busiest ports** (or **Connected here**) sit side-by-side under **Traffic over the selected window**, and **Port health** sits directly under **Who uses this switch/port**.
  - Replaced the empty whole-switch **Port health** card with clickable **unhealthy ports** (errors/drops rate > 0, worst first, top 5 + `+N more`), skipping ignored/disabled/admin-down ports, counting admin-up link-down ports quietly, and reporting missing/stale counters honestly instead of showing them as healthy. Discard rates are fetched in one batched `ports_statistics` query (`OptionalDbLookup`) only for new layouts; `ports` columns stay schema-safe.
  - Deduplicated physical LAG members from **Busiest ports** using `lagMembership` and labeled rates `(last poll, in + out)`.
- **Option A chrome & control links:**
  - Added `data-akv-layout` on `.akv-viz` only for new layouts and hid duplicate Classic `.akv-nav`, heading, subtitle, and incident-share copy button via CSS for **`option_a`** only (keeping DOM hooks intact and leaving Classic and Option B unchanged); hid the counting-mode badge on `section=sankey` where all records are used.
  - Wrapped presets and the Classic query form in a collapsed **Filters & tools** drawer for **`option_a`** only (keeping active filters, saved views, and LAG notices outside); wired **+ Add filter** to open it.
  - Preserved the active `section` across **Copy link**, **Compare**, and the time menu; made time-menu selections clear zoomed `start`/`end`; renamed the `"More"` tab to **Detailed charts**.

## v0.43.0

- **C1 — Selectable Port & Switch Page Layouts (`classic`, `option_a`, `option_b`):**
  - Added `port_page_layout` setting (`AKVORADO_FLOW_PORT_PAGE_LAYOUT`, default **`classic`**) so upgrading never changes the port page unexpectedly.
  - Added admin-only `?layout=` preview (`PortPageLayout`) without persisting previews into saved views.
  - Added **Option A (Summary dashboard)** with plain-English answer sentence (`PortPageSummary`), To/From/Link-used KPIs, always-mirrored chart with optional RRD-only SNMP dashed line (`PortTrafficHistory::snmpSeries()`), top hosts, services bar, connected device / busiest ports (from existing port query), port health, and collapsed "About these numbers".
  - Added **Option B (Port sidebar + stacked hosts)** with busiest-ports filter sidebar, stacked host chart reusing `rankingTimeline`, and window conversations table.
  - Extended `chart-script.blade.php` additively with explicit `side`, per-series `lineOnly`, `forceMirror`, and drag-zoom on the `hosts` chart; allowed `charts` section in `InvestigationView::TRAFFIC_SECTIONS`.
- **C2 — Network Overview Search & Needs Attention:**
  - Added unified `GET /plugin/akvorado/search` (`NetworkSearchController`) routing IP/CIDR/MAC to the IP Investigator and matching authorized devices (including portless devices) and `<switch> <port>` phrases.
  - Added `NetworkAttention` card (max 5, severity-sorted, silent switches grouped by site; `"Everything looks normal"` only when collector is reachable, snapshot is fresh, and zero switches are unchecked).
- **C3 — Find a Device Clarity:**
  - Added direct Path link and clarified that `"First seen"` outside the selected window is not checked.
- **C4 — Sectioned Settings & Switch Mapping:**
  - Added `PluginSettings::SECTIONS`, `applySection()`, `enum` support in `merge()`/`sanitizeInput()`, and `resetLossSummary()` so saving one section never overwrites other sections or bearer token ciphertext across all three token states.
  - Added `ExporterMapController` (`GET /plugin/akvorado/settings/exporter-map/unmapped`, `POST /plugin/akvorado/settings/exporter-map`) to list unmapped flow-sending addresses with interface-IP suggestions and connect/remove entries under the settings lock (keeping JSON map import/export intact).
  - Added left-rail/tab section navigation, per-section save button, `Port page layout` selector, and reset loss summary to `settings.blade.php` (rendering all sections cleanly and preserving standalone Blade compilation).
- **C5 — Shared Design Tokens & Width Consistency:**
  - Added `.akv-ui-*` design tokens and reusable state partial (`partials/ui-state.blade.php`) scoped to `.akv-page` and `[data-akv-layout^="option_"]`, with dark-mode support, visible keyboard focus, and >=44px mobile touch targets.
  - Aligned `plugin-check` page width with `.akv-page`.

## v0.42.1

- **A1 — Single-switch measurement in IP Investigator & Dependencies:**
  - Measured single hosts at one authorized switch (`EndpointLocator` confirmed switch when sending flows, otherwise the busiest authorized switch), while keeping all observing switches listed.
  - Added optional `switch` selector (`auto`, device ID, or `all`) across the page, REST API, and MCP `investigate_ip` (`measurement_mode`, `measured_at`, `measured_at_label`); warned when summing subnets (`cidr_sum`) or `switch=all`.
  - Fixed a PHP `TypeError` on all-digit MAC addresses (for example `52:54:00:00:00:50`) in `EndpointLocator` and `IpInvestigatorService` where numeric array keys became integers.
  - Strictly ignored non-IP or unauthorized `ExporterAddress` labels in `IpInvestigatorService` and `DependencyMapService` exporter probes.
  - Updated `DependencyMapService` to prefer the authorized switch where `EndpointLocator` found the host connected (with hostname display names and tie-break parity with IP Investigator), fall back to the baseline window when the recent probe is empty, and warn clearly instead of silently summing all switches on probe failures or empty results.
  - Updated `IpInvestigatorService` to run `EndpointLocator` for IPv6 as well as IPv4 targets, fall back safely with a neutral warning (and `exporterProbeFailed` flag) when the switch-list probe fails, only classify LLDP/CDP neighbors as uplinks when `EndpointLocator::isInfraNeighbor()` matches, and add `Measure here` / `Measured here` controls per observing switch.
- **A2 — Exporter Health SNMP comparison:**
  - Compared single-counted flow bitrate against `SNMP traffic (in + out) / 2` so leaving/entering switches align near 1.0x and double-counting switches flag near 2.0x.
  - Excluded vendor-certain inter-unit/stacking links (such as `VFL`, `StackPort`, `vcp-*`) via a SQL `SUM` + targeted `LIKE` subtraction query in `fetchDeviceSnmpBps()` (keeping memory flat at 2,500+ switches) and in `fetchDeviceSnmpBpsViaEloquent()`.
  - Renamed column to `SNMP traffic (in + out)`.
- **A3 & A4 — Spike Report accuracy and wording:**
  - Excluded `Other` rows from top contributors, new pairs, and change attribution (`otherIncrease` tracked separately).
  - Verified candidate new pairs against the previous period (`points: 5`, cap 10) and marked unverified pairs as `Not verified`.
  - Sorted contributors by size (bitrate descending), removed `led by ...`, reported `No spike in this period: traffic is about the same as before` when traffic did not spike, and fixed the double negative (`decreased by 33.3%` instead of `decreased by -33.3%`).
- **A5 — Double-counting overview & dry-run clarity:**
  - Attached shared `FleetSnapshot` sending/no-flows status without extra Akvorado queries, sorted sending devices first, grouped confirmed `no_flows` + `no_data` devices into one collapsible section, and changed default reason to `Not checked yet.`.
  - Added per-switch `dryRunDetails` to `AutoDoubleCountingService::run()` and printed `[NO CHANGE]` / `[CHECK FAILED]` reason lines in `php artisan akvorado:detect-double-counting --dry-run` (preserving all existing JSON fields).
- **B1 — LAG member FDB fallback:**
  - On `LAN port` investigations, when a LAG member has no local `ports_fdb` rows, loaded MACs from its parent LAG via `LagMembers::parentLagForPort()` and noted that they were learned on the LAG.
- **B2 — Port role & LAG wording:**
  - Only labeled multi-MAC ports as uplinks when an LLDP/CDP neighbor exists; otherwise described them as `Port with N MAC addresses, for example a server with virtual machines`.
  - Formatted `EndpointLocator` LAG locations as `Connected to <switch>, LAG <name> (ports <m1> and <m2>).`.
- **B3 — Consistent UTC timestamps:**
  - Added `FlowFormatter::formatUtcTimestamp()` and applied it to `EndpointLocator`, `IpInvestigatorService`, and `LanPortInvestigationService` FDB timestamps.
- **B4 — Anomaly chart label margin:**
  - Computed left padding dynamically in `AnomalyDetectionService::chartGeometry()` so wide labels such as `999.99 Mbps` are never clipped.
- **B5 & B6 — Maintenance vs Alerts off:**
  - Stopped `ExporterInventory::partitionRows()` from hiding or counting `maintenance`/`alerts_off` devices as `not_configured`.
  - Separated `maintenance` from `alerts_off` across `DeviceMaintenance`, `ExporterHealthService`, `ExporterInventoryController`, `SiteRegionalOverviewService`, `CheckExporterHealthCommand`, and Blade views (`alertsOffExporters` / `alerts_off`).
- **B7–B11 — UI & label fixes:**
  - Removed repeated `Traffic may be counted twice — ` prefix in `RecordMode::doubleCountNotice()`.
  - Changed confirmed management-IP inventory label to `Matched by management address`.
  - Showed `less than 0.1 fps` instead of `0.0 fps` for tiny non-zero flow rates in `FlowFormatter::flowRate()`.
  - Updated collector badge to `Active at the last check` / `Lagging at the last check (...)`.
  - Mapped destination port `0` / `0/...` to `No port` on grouped time-series legends via `FlowFormatter::labelDestinationPortSeries()`.

## v0.42.0

- **D1 — Shared `FleetSnapshot` & `ExporterGroupScanner`:**
  - Added `FleetSnapshot` (scheduled every 5 minutes via `php artisan akvorado:refresh-fleet`, with non-blocking locked on-demand refresh when older than 10 minutes), storing chunked per-IP raw telemetry in `devices_attribs` (`device_id = 0`, never in `plugins.settings`).
  - Added `ExporterGroupScanner` shared with `AutoDoubleCountingService`, querying `ExporterAddress IN (...)` in groups `<= dimensions-limit` at up to 4 concurrent queries with one half-retry on failed groups and `points = 60` (1-minute last-flow precision).
  - Kept `Sending`, `No flows`, `Not checked`, and `Not configured` strictly distinct; preserved the last good snapshot marked stale with age during Akvorado outages; invalidated automatically when Akvorado URL, `exporter_map`, or any record mode changes.
  - Preserved valid `all` rates when auxiliary `leaving`/`entering` mode queries fail or truncate (`Unavailable`, never `0` or `not_checked`).
  - Wired into `ExporterHealthService`, `SiteRegionalOverviewService`, `ExporterInventoryController`, `DoubleCountingOverviewService`, `GlobalTrafficService`, `akvorado:check-health`, REST `/api/v1/akvorado/exporters`, and MCP `get_exporter_health`.
  - Measured flow ages at the time of the check, so healthy switches do not turn `Delayed` while the snapshot gets older; always filled the shared snapshot with all switches, never with the devices of one user or site.
  - During an Akvorado outage, pages try again at most once per minute and stop after the first unanswered queries.
- **D2 — Full-Fleet Network-Wide Queries (`ExporterAddress IN (...)` & `ExporterBatchQuery`):**
  - Rewrote `FlowQuery::multiExporterFilter()` to emit `ExporterAddress IN (a, b, c)` grouped per record mode (`leaving`, `entering`, `all`) with no 50-device cap.
  - Removed `GlobalTrafficService::MAX_EXPORTERS` and switched `GlobalTrafficService`, `SiteRegionalOverviewService`, `IpInvestigatorService`, `PathInvestigationService`, `OtSecurityService`, `DependencyMapService`, and `FirewallMigrationService` to include all authorized switches with per-mode filtering.
  - Added `ExporterBatchQuery` to split oversized queries on HTTP 400/413/414 and merge results (exact sums for totals, `"Ranking may be incomplete"` caveat for rankings/Sankey) on every network-wide page; an invalid filter (HTTP 400) is recognised with one extra query instead of being split.
- **D3 — Removed Fixed Device Caps:**
  - Removed `limit(500)` + `slice(50)` in `DependencyMapService` and `FirewallMigrationService`, and `limit(2000)` / `MAX_SCAN = 2000` in `ExporterHealthService`, `SiteRegionalOverviewService`, and `ExporterInventoryController`, switching all DB enumerations to `chunkById(500)` with minimal columns.
- **D4 — Pagination, Search, Sorting & Snapshot Age:**
  - Updated Exporter Health and Exporters Inventory to 50 rows/page with server-side search (name, flow address, site), state filters (including `Not checked` and `In maintenance`), problems-first sorting across all pages, full-fleet summary counts, and `"Checked X minutes ago"`.
  - Fixed double `"ago"` typo in `ExporterHealthService::classify()` delayed reason text.
- **D5 — Speed:**
  - Memoized `ExporterResolver` JSON map decoding (0.89 ms for 2,200 devices; re-decodes only when the setting changes).
  - Rewrote MCP `find_devices_and_ports` into a SQL-first `hasAccess()` search with `LIMIT`, loading `LagMembers` only for returned rows.
- **D6 — Duplicate Flow Addresses:**
  - Displayed both devices sharing a flow address with `"Same flow address as <device>"` (or `"Same flow address as another device"` without leaking forbidden peer names) and counted traffic once.
- **D7 — Maintenance & Disabled Alerts:**
  - Added `DeviceMaintenance` using LibreNMS's native `Device::isUnderMaintenance()` (device, group, and location maintenance windows) plus `ignore` and `disable_notify`; counted separately as `In maintenance` and excluded from critical/warning alerts.
- **D8 — Metadata Feed Pagination:**
  - Added `total`, `last_page`, and `has_more` to `/plugin/akvorado/metadata/exporters` while preserving all existing fields.
- **D9 — `akvorado:check-health`:**
  - Evaluates all switches, exits `3` (`UNKNOWN`) when `>10%` are `Not checked` and nothing is critical, and reports `not_checked` and `maintenance` in text and Nagios perfdata while keeping existing perfdata names.
- **D10 — PHPStan Level 5:**
  - Raised `phpstan.neon.dist` from level 2 to level 5 with a reviewed `phpstan-baseline.neon`; fixed missing `use Illuminate\Support\Facades\Gate;` imports in `DependencyMapService` and `FirewallMigrationService`, `hasAccess()` ordering in `AkvoradoAnalyticsApiService`, and redundant return condition in `ExporterBatchQuery`.

## v0.41.0

- **Crash & Compatibility Fixes for Real LibreNMS `26.12.0–26.12.2` and Akvorado `2.0.0–2026.12.0` (`PortHealth`, `SpikeInvestigationService`, `LagAnalysisService`, `LanPortInvestigationService`, `BroadcastMulticastService`, `QosAnalysisService`, `OtSecurityService`, `AkvoradoAnalyticsApiService`):**
  - **A1 & A2:** Added shared `PortHealth::operStatus()` / `isUp()` / `isDown()` supporting LibreNMS `26.12.x` `IfOperStatus` enums, strings, and `null`. Fixed HTTP 500 on Spike report, `/api/v1/akvorado/incident`, spike API, and MCP spike tool, as well as `LagAnalysisService` treating every member as `unknown` and `LanPortInvestigationService` showing `UNKNOWN` for up ports.
  - **A3:** Updated `IpEnricher`, `IpInvestigatorService`, and `LanPortInvestigationService` to read `ports_fdb.vlan` directly (removing the dropped `vlan_id` column and `vlan` relation from LibreNMS migration `2026_11_04_000000_replace_ports_fdb_vlan_id_with_vlan`).
  - **A4:** Added shared `EndpointLocator` service used across IP Investigator, Path Investigation, `IpEnricher`, and MCP `investigate_ip`: loads all candidate FDB rows before permission checks, excludes ports and LAGs whose LLDP/CDP neighbour is another switch or router (`links`), finds servers connected with LACP on their LAG, finds firewalls, switches, and access points on the port where LLDP sees them, ignores sightings a day older than the newest one, prefers fewest learned MACs, returns all tied candidates, supports IPv6 via `ipv6_nd` when present, and returns `"Connected to a port you cannot see"` without falling back when the best port is forbidden.
  - **A5:** Updated `BroadcastMulticastService` to join `ports_statistics`, check all device ports (removing the unsorted `limit(200)`), sort in SQL, and report explicit `"Not available"` when counters are missing or unreadable instead of `"No broadcast storm detected"`.
  - **A6:** Updated `LanPortInvestigationService`, `SpikeInvestigationService`, `QosAnalysisService`, and `LagAnalysisService` to read discard counters/rates/deltas from `ports_statistics` via `PortHealth::discards()`.
  - **A7:** Fixed reversed argument order in `AkvoradoAnalyticsApiService` (`resolveLocalSwitchPorts($ips, (int) $device->device_id, $viewer)`) and isolated device-name enrichment from port lookup failures.
  - **A8:** Replaced `DstPort IN (...)` with Akvorado `2.0.0–2.4.0` compatible `(DstPort = ... OR DstPort = ...)` filters in `QosAnalysisService` and `OtSecurityService`.
- **Accuracy, Strict API/MCP & Resilience Fixes:**
  - **B1:** Queried incoming and outgoing directions separately across Spike report, Unusual traffic, Timeline, and Capacity forecast (Akvorado fallback) so utilization compares `max(in, out)` against one-direction interface speed (reporting when only incoming traffic was available).
  - **B2:** Updated `LanPortInvestigationService` flow attribution to compare each direction separately against the same-window SNMP average (RRD when available, else explicitly marked latest poll).
  - **B3:** Updated `IncidentTimelineService` to query and parse `alert_log` and `eventlog` in the real LibreNMS/DB local timezone (DST-safe across `UTC`, `Europe/Bucharest`, `America/New_York`).
  - **B4:** Updated optical sensor matching in `LanPortInvestigationService` to match `entPhysicalIndex` with `ifIndex` (`entPhysicalIndex_measured = 'ports'`) or exact port-name boundaries (never matching `1/1/1` inside `1/1/12`), removed `limit(40)`, used sensor `sensor_limit_low` / `sensor_limit_low_warn`, and suppressed low-power warnings on down ports.
  - **B5 & B6 (behavior change):** REST API v1 (`/api/v1/akvorado/traffic`, `conversations`, `anomalies`, etc.) now reuses MCP's `resolveAuthorizedDeviceStrict()` and `resolveAuthorizedPortStrict()`: unknown/forbidden devices return identical HTTP `404` responses, missing `ifName`/`port_id` returns HTTP `404`, invalid `port_id` returns HTTP `422`, and ambiguous `ifName` returns HTTP `422` with authorized `matches`.
  - **B7:** Removed unsupported `p95` from MCP `get_top_talkers` and `get_conversations` `limit_type`; allowed values are now `avg`, `max`, and `last`.
  - **B8:** Added bounded targeted cross-window checks (`points >= 5`) before reporting new peers (`IpInvestigatorService`), unexpected destination ports (`AnomalyDetectionService`), new/missing dependencies (`DependencyMapService`), or dropped/new firewall migration flows (`FirewallMigrationService`), marking unverifiable entries as `"Not verified"` on the page and in the CSV export.
  - **B9 & B10:** Added shared `CacheTtl::remember()` (normal TTL for complete responses, max `10s` for incomplete/failed responses) across all 7 affected services, and rounded live LAG analysis cache windows to the minute.
  - **B11:** Updated `php artisan akvorado:check-health` to report `"unknown"` collector lag without perfdata value when unknown and return `UNKNOWN` (exit code `3`) when the plugin is disabled.
- **Guardrails & Diagnostics (`OptionalDbLookup`, `PluginCheckService`, `PluginCheckController`, `tests/v0410-*.php`):**
  - **C1:** Added `OptionalDbLookup::run()` logging at most one warning per `(operation, exception_class, sql_code)` per hour (no user data or SQL bindings) and returning explicit unavailable states; replaced silent DB `catch (\Throwable)` blocks across `src/`.
  - **C2:** Added administrator-only **Flow diagnostics > Plugin check** page (`/plugin/akvorado/plugin-check`) testing all 16 LibreNMS database lookups once (read-only).
  - **C3:** Added real-system `c3-all-pages` E2E phase seeding `ports_statistics`, `ports_fdb`, `ipv4_mac`, `links`, `sensors`, `alert_log`, and `eventlog` and visiting all 18 Akvorado tab sections (switch, normal port, LAG), every plugin page, every REST endpoint, and every MCP tool.
  - **C4:** Fixed bugs caught by PHPStan level 5 (`AkvoradoLookupException` readonly property access in `AkvoradoApiV1Controller`, undefined `$targetIp` in `IpInvestigatorService`, request query default types in controllers).
  - **C5:** Added `tests/v0410-schema-check.php` verifying 148 table/column references in `src/` against the common LibreNMS `26.12.0` & `26.12.2` schema fixture (`tests/fixtures/librenms-schema-26.12.json`).

## v0.40.1

- **Composer Package Renamed to `paulierco/librenms-akvorado` (`composer.json`, `.github/scripts/release-info.sh`, `README.md`, `docs/upgrade-from-community-name.md`):**
  - Renamed the Composer package from `community/librenms-akvorado` to `paulierco/librenms-akvorado` (without a `replace` entry) so new users can install directly from Packagist with `./lnms plugin:add paulierco/librenms-akvorado 0.40.1 && php artisan config:clear && php artisan view:clear && php artisan route:clear`.
  - Updated `composer.json` description, added `homepage`, `support` (`issues` / `source`), and keywords `librenms-plugin`, `sflow`, `netflow`, and `ipfix`.
  - Kept the LibreNMS plugin name (`akvorado-flow`), PHP namespace, settings, environment variables, routes, permissions, database keys, and Artisan commands unchanged.
  - Kept the `git` repository install command inside a collapsed fallback section in `README.md` for servers that cannot reach Packagist.
  - Added [docs/upgrade-from-community-name.md](docs/upgrade-from-community-name.md) explaining why existing installs must move, how to back up and restore the `plugins` table (noting the backup can contain the encrypted Akvorado token), the `plugin:remove` / `plugin:add` commands, the warning not to open Plugin Admin between them (`PluginManager::cleanupPlugins()`), verification steps, and removing the old `akvorado-flow` Composer repository entry.
- **PHP 8.5 Compatibility (`src/Services/PluginSettings.php`, `.github/workflows/tests.yml`):**
  - Removed the deprecated `ReflectionProperty::setAccessible(true)` call in `PluginSettings::refreshPluginManagerCache()` (a no-op since PHP 8.1 that emits deprecation warnings on PHP 8.5, including in the hourly command).
  - Added PHP `8.5` to the `php` CI test matrix.
- **Real-System Package Move Tests (`tests/e2e/`):**
  - Updated E2E tests to use the `git` repository type (matching documentation) with `v0.40.0` (`community/librenms-akvorado`) initially on the default branch before switching the default branch to `v0.40.1` (`paulierco/librenms-akvorado`).
  - Verified Tests A–E on both LibreNMS + Akvorado version pairs: clean new installation (`0.40.1`), move from `v0.40.0` preserving all settings (including encrypted token, explicit manual `"all"`, automatic results, `devices_attribs`, custom port names, and MCP token), `composer.plugins.json` + LibreNMS `daily.sh` plugin step passing after the move, reproducing the expected `daily.sh` failure before the move, and restoring the `plugins` table from the backup file produced by the upgrade guide.

## v0.40.0

- **Automatic Double-Counting Detection for Thousands of Switches (`AutoDoubleCountingService`, `AutoDetectionStore`, `AutoDetectionLock`, `DetectDoubleCountingCommand`, `DoubleCountingOverviewService`, `DoubleCountingOverviewController`):**
  - Added opt-in admin setting **Detect double counting automatically** (`auto_detect_double_counting`, env `AKVORADO_FLOW_AUTO_DETECT_DOUBLE_COUNTING`, default **OFF**) and configurable detailed-check cap (`auto_detect_limit_per_run`, default `100` per hour, clamped `1–500`). When off, zero scheduled queries run, stored automatic results remain inactive (retained for re-enabling), and all behavior matches `v0.39.1`.
  - Updated per-exporter selections (`RecordMode`) to **Automatic** (default, no manual entry), **All records**, **Leaving only**, and **Entering only**. `RecordMode::parseMap()`, `parseMapStrict()`, `encodeMap()`, and `setModeInMap()` now preserve explicit `"all"` entries when chosen by hand and remove an entry only when **Automatic** (`"auto"`) is selected. Existing `v0.39.1` saved modes remain valid and count as manual overrides.
  - Made settings (`auto_exporter_record_modes`) the **sole source of truth** for active automatic modes across every change path (device page, settings page, overview bulk action, settings reset, and settings import): returning a switch from manual back to Automatic clears stale pending state and queues fresh confirming checks on the next run so it never stays stuck on `All records`.
  - Memoized `RecordMode::parseMap()` and `RecordMode::parseAutoMap()` in memory while the JSON string is unchanged (invalidating immediately when settings change mid-request), eliminating repeated JSON decoding across 2,000-device fleet pages.
  - Stored active automatic mode overrides separately in `auto_exporter_record_modes` (committed **once per run** under `PluginSettings::withSettingsLock()` with a fresh DB read, preserving concurrent user saves — plus an earlier commit before detailed checks only when valid safety returns occur) and stored detailed per-device measurements, reasons, and run metadata in LibreNMS's native `devices_attribs` table (`akvorado_auto_dcc` / `akvorado_auto_dcc_run`) so large fleets never bloat `plugins.settings` loaded on every page and `./validate.php` stays clean without extra tables.
  - Unified effective mode resolution across all pages, REST API v1, and MCP tools (`RecordMode::forDevice()`: manual > active automatic > `All records`), appending `(detected automatically)` to the device page counting badge (`Counting traffic leaving the switch (detected automatically)`) when an automatic mode is active.
- **Resilient Hourly Quick Scan, Quiet-Switch 24h Fallback, Same-Model Consensus & Safety Rules:**
  - Hourly quick scan queries Akvorado grouped by `ExporterAddress` in groups `<= dimensions-limit` (at most 2 concurrent queries with pacing, early stop + saved cursor resume on Akvorado errors or slowness, strictly using `FlowFormatter::seriesAverage()`). Failed or truncated (`Other > 0`) answers are classified as `unknown` (never zero); only `both` switches queue for detailed checks.
  - Isolated failing switches and failing scan groups: after a failed detailed check or scan group, sends one tiny switch-independent Akvorado health probe to distinguish a single bad switch/group from an Akvorado outage. Failing switches record `failed_attempts`, `last_failed_at`, `next_retry_at`, and `fail_reason` with `1h → 6h → 24h` backoff (queued behind healthy due devices and shown as **Check failed** under **Unclear**), and failing scan groups are bisected in halves on the next run (with a configurable per-run extra-query cap reported in CLI/overview) so healthy peers are still scanned while early stops advance past the failed group.
  - Extended `DoubleCountingCheckService` with a **24-hour quiet-switch fallback** when fewer than 3 ports reach 10 Mbps in 60 minutes: SNMP RRD and Akvorado cover the exact same 24-hour window, ports qualify at `>= 1,000` flow records (conservative lower bound from Akvorado's summary-table `fps`, never forcing raw tables for 24h), and the 90–110% matching rules stay unchanged.
  - Added **same-model fallback** for switches that remain too quiet after 24h: applies only when the switch sends both record types, has non-empty LibreNMS `os`, `hardware`, and `version`, and at least 20 other *measured* switches of the exact same `(os, hardware, version)` unanimously agree; marked `same_model` (never `measured`).
  - Safety rules: requires **two detailed checks at least 55 minutes (3,300s) apart** with the same clear recommendation before changing a mode (tolerating normal scheduler jitter); unclear results change nothing; rechecks measured switches every 7 days and sooner on LibreNMS OS version change; commits valid safety returns from the hourly scan **before** detailed checks start so later errors in another switch/group never cancel them, reverting immediately only when the remaining record kind has `>= 20` flow records in the hour and otherwise requiring **3 consecutive valid scans** (`no_data` neither counts nor resets), followed by a 24-hour cooldown; writes one LibreNMS Eventlog entry per mode change; aborts cleanly with zero new mode changes if Akvorado goes down mid-run.
- **Exporter Health SNMP Totals Accuracy (`ExporterHealthService`):**
  - Updated `ExporterHealthService::fetchDeviceSnmpBps()` to exclude non-physical interface types (`DoubleCountingCheckService::NON_PHYSICAL_IF_TYPES`) and aggregate/LAG ports whose members are known in `ports_stack` (preventing double-counted LAG + member SNMP totals while keeping standalone/unknown-member LAGs) using a fixed 3-query fleet batch.
- **Artisan CLI, Native LibreNMS Scheduler & Admin-Only Overview Page (`/plugin/akvorado/double-counting`):**
  - Added `php artisan akvorado:detect-double-counting` (`--dry-run`, `--device=<id>`, `--limit=<n>`, `--now=<ts>`, `--pause-ms=<ms>`, `--json`) registered directly with LibreNMS's own Laravel scheduler (`artisan schedule:run`) and protected by `AutoDetectionLock` (`flock` + `Cache::lock` + MariaDB `GET_LOCK`). `--dry-run` works even when the setting is off, saves nothing, prints findings, and states a second confirming check is needed.
  - Added administrator-only **Double Counting** overview page (`/plugin/akvorado/double-counting`, HTTP 403 for non-admins, zero Akvorado queries on load): last-run timestamp + 3-hour stale-scheduler warning with diagnostic commands, 6 clickable KPI counts (`Automatic`, `Set by hand`, `Fine`, `Waiting for a check`, `Unclear`, `No data`) covering mapped exporters, a single-line count + **Show / Hide** toggle for devices without an exporter address, server-side paginated/searchable/filterable table, and single-row confirmed bulk actions (`Set to Automatic`, fixed mode, `Check again` — skipping manual/unmapped devices with explicit counts and clearing `force_recheck` on final scan answers) with live JS-updated selected-row counts.
- **Tests (`tests/v0400-auto-double-counting.php`, `tests/v0400-review-fixes.php`, `tests/v0400-long-simulation.php`, `tests/e2e/`):**
  - Added `tests/v0400-auto-double-counting.php`, `tests/v0400-review-fixes.php`, and `tests/v0400-long-simulation.php` covering all settings, lifecycle, failure backoff & health probing, early safety-return commits, scan-group bisection, manual→Automatic recovery across all 5 paths, `Check again`, quiet-switch 3-scan safety returns, 55-minute confirmation timing, `RecordMode` JSON parse memoization, overview UI/unmapped filtering, Exporter Health SNMP LAG deduplication, a 2,000-exporter × 50-port scale benchmark, and a 14-day (336-hour) 2,000-switch fleet convergence simulation.
  - Extended real Akvorado + real LibreNMS E2E tests (`tests/e2e/`) with continuous **steady traffic** (`S4`, unbroken before, during, and after the measured hour up to now, verified within `±2%` on Double-counting check, Exporters, Exporter Health, and Top talkers), `v0.39.1 → v0.40.0` upgrade verification, and a **120-exporter** (> 2 groups of 50) 5-pass fleet run exercising every switch category, VFL chassis links, quiet 24h fallback, same-model consensus, manual `"all"`, `fleet-001` manual → Automatic recovery, `fleet-029` immediate (`>= 20` flows on Akvorado `2026.x`) vs 3-scan (unknown `fps` on Akvorado `2.0.0`) safety return, mid-run Akvorado outage, device badge, Eventlog, scheduler registration, admin overview pagination/bulk actions, and non-admin 403.

## v0.39.1

- **Important notice — displayed traffic averages become slightly higher (and more accurate):**
  - Akvorado's `graph/line` endpoint returns `points + 1` time buckets (an extra trailing bucket starting at the requested `end` timestamp that is empty or nearly empty), while Akvorado's own `"average"` field divides by all `points + 1` buckets. That systematically under-reported averages by `N / (N + 1)`: roughly `-14.3%` on 5-point/600s exporter probes (`-16.7%` on strict 5-point grids), `-7.7%` on 12-point double-counting checks, `-4.0%` on 24-point QoS rankings, `-1.6%` on 60-point Top Talkers / Exporter Health / IP Investigator views, and `-1.0%` on 100-point device charts.
  - Fixing this calculation causes averages shown on **Exporters**, **Exporter Health**, **Site Overview**, **Top Talkers**, **QoS**, **IP Investigator**, **Double-counting check**, **Device/Port charts**, **REST API**, and **MCP tools** to rise to their true rates (matching actual wire/SNMP traffic within `±0.5%`). Total transferred volumes that already read Akvorado's `"total"` (`bytes` rankings) are unchanged.
- **Shared Akvorado Series Average Helper & Historical Chart Tail Fix (`FlowFormatter`, `DoubleCountingCheckService`, `ExporterInventory`, `ExporterHealthService`, `QosAnalysisService`, `TrafficService`, `GlobalTrafficService`, `IpInvestigatorService`, `SiteRegionalOverviewService`, `SpikeInvestigationService`, `LagAnalysisService`, `LanPortInvestigationService`, `PeriodComparison`, `AnomalyDetectionService`, `CapacityForecastService`, `IncidentTimelineService`, `McpResponseFormatter`):**
  - Added `FlowFormatter::hasExtraEndBucket()` and `FlowFormatter::seriesAverage()` to detect from response timestamps whether Akvorado returned an extra trailing boundary bucket, computing the average over the requested range only: the extra bucket's time **and** its traffic are left out (on Akvorado's consolidated 1-minute / 5-minute / 1-hour tables it can hold up to one full table row, which would otherwise read up to `+8.3%` too high under steady traffic), with or without `"total"` (Akvorado 2026.x / 2.0.0), and dividing by the real bucket count whenever no extra bucket is present. Handles single-bucket, missing-timestamp, and empty responses safely.
  - Updated `FlowFormatter::line()`, `FlowFormatter::groupedSeries()`, and `McpResponseFormatter::lineSummary()` to exclude the extra boundary bucket on historical windows as well (removing it from `avg`, `p95`, `min`, `last`, and chart plots so historical charts no longer drop to zero at the right edge while preserving real interior zeros).
  - Updated `QosAnalysisService` to recognize Akvorado's real advertised `IPTos` / `Dscp` dimension names alongside `DSCP` / `IPTOS`, fixing empty QoS reports on real Akvorado deployments with `IPTos` enabled.
- **Clearer Double-Counting Check for Ports Without sFlow & Inter-Unit Links (`DoubleCountingCheckService`, `flow-diagnostics.blade.php`):**
  - Added batched `InIfName` / `OutIfName` flow-presence checks (respecting Akvorado's `dimensions-limit`) for every physical port with `>= 1 Mbps` outgoing 60-minute RRD SNMP traffic.
  - Added `DoubleCountingCheckService::classifyInterUnitLink()` using only stored LibreNMS port metadata (complete-name and whole-word matching, zero extra SNMP queries):
    - **Certain** inter-unit links (`aos7` `VFL` in `ifDescr`, `aos6` `Stacking Port <n>/StackA|B`, Cisco `StackPort<n>` / `StackSub-St<n>-<n>` / `stack-port`, Juniper `vcp-*`): when Akvorado has no flow records for them, excluded from the whole-switch SNMP total and explained below the table; if Akvorado does report flows for them, kept in the total.
    - **Possible** inter-unit hints (FortiGate / Palo Alto `ha*`, `peerlink`, or operator-typed `ifAlias` words `VLT` / `VLTi` / `VSX` / `ISL` / `MLAG` / `peer-link`): always kept in the whole-switch SNMP total and annotated `(probably a link between units)` if they sent no flow records.
    - **Normal ports without flow records**: always kept in the whole-switch SNMP total and explicitly listed below the table with their bitrate and share of outgoing SNMP (never hidden as chassis links), appending the unknown-LAG-member note whenever LibreNMS lacks `ports_stack` membership.
- **Tests (`tests/v0391-averages-and-dcc.php`, `tests/recordings/check-inter-unit-links.php`, `tests/e2e/`, `.github/workflows/tests.yml`):**
  - Tightened real Akvorado + real LibreNMS E2E accuracy tolerance from `±2%` to `±0.5%` across Device page, Exporters, Exporter Health, Top Talkers, QoS, IP Investigator, Double-counting check, REST API, and MCP tools, and added real-system tests for S2 with two busy chassis links (both with `"VFL"` and without `"VFL"`) plus a busy normal port without sFlow.
  - Added `tests/v0391-averages-and-dcc.php` covering `5/12/24/60/100`-point `N+1` and `N` shapes with/without `"total"`, the real-switch `1180 Mbps` double-counting case, and hand-written positive/negative inter-unit link examples; updated existing test fixtures to realistic Akvorado `N+1` responses.
  - Added a CI job running `tests/recordings/check-inter-unit-links.php` across all 968 LibreNMS recorded devices (29,051 ports) downloaded at a pinned LibreNMS commit (outside the repository) and printing every match for review.

## v0.39.0

- **Real Akvorado + Real LibreNMS End-to-End Test Suite (`tests/e2e/`, `.github/workflows/tests.yml`, `.github/workflows/e2e-upstream-weekly.yml`):**
  - Added a self-contained Docker Compose E2E stack (`tests/e2e/docker-compose.yml`) running real Akvorado (`orchestrator`, `inlet`, `outlet`, `console`, Kafka, ClickHouse, Valkey/Redis) and real LibreNMS with MariaDB and Redis, pinned to exact image versions with all published ports bound strictly to `127.0.0.1` and ephemeral generated passwords.
  - Added a deterministic pure-Python **sFlow v5** UDP sender (`tests/e2e/sflow_sender.py`) and Akvorado static metadata config (`tests/e2e/akvorado/`, `tests/e2e/akvorado-v2.0/`) simulating three RFC 5737 switches: `S1` (ingress-only), `S2` (OmniSwitch AOS 8 style double records with `Input = 0` leaving copies), and `S3` (LAG `0/4` + members `1/1/23`, `2/1/23`).
  - Added a real LibreNMS Eloquent seeder (`tests/e2e/seed_librenms.php`) and real HTTP verifier (`tests/e2e/verify_e2e.py`) orchestrated by one laptop- and CI-ready command (`tests/e2e/run.sh`) testing plugin installation via `./lnms plugin:add`, `v0.37.0 → v0.39.0` upgrade preservation, Akvorado `InIfName = ""` pre-checks, fixed-window total bytes accuracy (±2%), `All records` / `Leaving only` / `Entering only` modes, double-counting recommendations, LAG display with and without `ports_stack`, custom port name add/rename/remove, REST + MCP numerical parity, restricted-user isolation, and `< 15s` Akvorado-outage behavior with zero PHP errors/warnings in `librenms.log`.
  - Added a required `e2e` matrix job to `.github/workflows/tests.yml` (newest and oldest supported LibreNMS + Akvorado releases, blocking releases on failure) plus a separate non-blocking weekly upstream workflow (`.github/workflows/e2e-upstream-weekly.yml`) testing LibreNMS `edge` (master) and Akvorado `main`.
  - Added an A6 speed report helper (`tests/e2e/measure_speed.php`) measuring Akvorado HTTP request counts, DB query counts, and load times (cold and warm cache) across all tested pages plus MCP `find_devices_and_ports` on 200 devices / 10,000 ports.
- **Bugs discovered and fixed by real LibreNMS + Akvorado E2E tests (`composer.json`, `src/Mcp/McpAvailability.php`, `src/Services/SiteRegionalOverviewService.php`):**
  - Lowered `laravel/mcp` constraint from `^1.4` to `^1.2.1`. Real LibreNMS `26.12.0`–`26.12.2` installations pin `laravel/mcp` to `v1.2.1` in `composer.lock` (via `require-dev` `laravel/boost`), which caused `./lnms plugin:add community/librenms-akvorado` (partial update without `-W`) to fail and revert when `^1.4` was required. All MCP features used by the plugin (`2026-07-28`, `2025-11-25`, `2025-06-18`, `ValidateOrigin`, structured read-only tools) work on both `1.2.1` and `1.4+`.
  - Fixed Site Overview (`SiteRegionalOverviewService`) displaying a fake `0 bps` in the `Observed traffic (avg L3)` KPI card and site rows when Akvorado is unreachable (`collectorReachable === false`); it now returns `null` so the UI displays `Unavailable`.
- **Shared LAG Detection & Vendor LAG Support for Cisco IOS / IOS-XE, HP ProCurve, and Juniper (`LagMembers`, `RecordMode`, `DoubleCountingCheckService`, `FlowFormatter`, `LagAnalysisService`, `AkvoradoAnalyticsApiService`, MCP tools, `akvorado.blade.php`):**
  - Consolidated all `"is this port a LAG?"` checks into `LagMembers::isLagPort()` and replaced every direct `ifType === 'ieee8023adLag'` check across services, MCP tools, `RecordMode`, `DoubleCountingCheckService`, and Blade templates.
  - Added **Cisco IOS / IOS-XE** (`Po<N>`, `Port-channel<N>`) and **HP ProCurve** (`Trk<N>`) support for `propVirtual` and `propMultiplexor` parents only when all active `ports_stack` children are `ethernetCsmacd` ports, keeping non-LAG structures (`StackPort1`, VLAN interfaces with physical children, and `Po1.400 <- Po1` subinterfaces) excluded.
  - Added **Juniper Junos** logical-unit LAG support (`ae<N>.<unit>` `propVirtual` ← member units `propVirtual` ← exactly one `ethernetCsmacd` port each, accepted only when `ae<N>` `ieee8023adLag` exists on the same device), displaying the LAG as `ae<N>`, combining multiple units while counting each physical member once, matching all LAG/unit/member flow names once per query, summing only physical members for SNMP totals, and falling back to original names whenever any part is missing or unauthorized.
  - Added comprehensive from-scratch unit and regression tests (`tests/v0390-vendor-lags.php`) verifying unchanged behavior for OmniSwitch AOS6, Cisco Nexus, Cisco IOS-XR, Aruba CX, Dell OS10, Huawei VRP, and FortiGate.

## v0.38.1

- **Rename or Remove a Custom Port Name Directly from Tables (`PortNameResolver`, `PluginSettings`, `AkvoradoSettingsController`, `port-badges.blade.php`, `panel.blade.php`, `name-port-modal.blade.php`):**
  - Kept the admin-only inline pencil icon (`.akv-port-pencil`) visible on hover, keyboard focus, and touch for ports that already have a custom name across **Top talkers**, **"Who talks to whom"**, **Top conversations**, and **Conversation explorer** with zero layout shift; tooltip displays **"Rename this port"** for custom names and **"Name this port"** for others.
  - Opened a **"Rename port"** modal prefilled with the current custom name, locked protocol, and locked port, plus a **"Remove custom name"** button that deletes only that entry so any built-in, community, or IANA name reappears immediately (even when flow payloads are cached).
  - Replaced or removed only the active displayed line in `custom_port_names` in place—keeping all other entries, `#` comments, blank lines, and ordering unchanged—and displayed **"This name is used for both TCP and UDP"** when editing a protocol-less entry (such as `8443=UniFi`) without silently creating protocol-specific lines.
  - Protected updates and removals behind `web` + `auth` CSRF `POST` routes (`/plugin/akvorado/port-names/update` and `/plugin/akvorado/port-names/delete`), `plugin.admin` authorization, `PluginSettings::withSettingsLock()` + fresh DB reads, optimistic concurrency checks against `old_name` (returning HTTP 409 without overwriting concurrent changes), and safe `return_url` preservation back to the active tab, filters, and time range.

## v0.38.0

- **Breaking Requirement Update (Laravel 11 Dropped):**
  - Added `"laravel/mcp": "^1.4"` and updated `illuminate/support`, `illuminate/http`, and `laravel/framework` constraints to `"^12.41.1 || ^13.0"` while keeping PHP `"^8.2"`. Support for Laravel 11 has been dropped to use the official `laravel/mcp` package.
  - Graceful degradation: if `laravel/mcp` classes are missing from the host vendor tree, the rest of the plugin (tabs, pages, REST API, and settings) continues working and the Settings page clearly explains that MCP is unavailable and why.
- **Built-in, Read-Only MCP Server (`POST /api/v1/akvorado/mcp`):**
  - Added `AkvoradoMcpServer` backed by the official `laravel/mcp` (`^1.4`) package, supporting both the stateless `2026-07-28` protocol (`server/discover`, `tools/list`, `tools/call` with required headers) and legacy `initialize`-based clients (`2025-11-25`, `2025-06-18`).
  - Opt-in admin setting `mcp_enabled` (default **OFF**, env `AKVORADO_FLOW_MCP_ENABLED`), saved via `PluginSettings::withSettingsLock()` / `readFreshSettings()` / `saveFreshSettings()` and read fresh from the database on every request via `EnsureMcpEnabled` middleware so switching it off works immediately (including with cached routes).
  - Security controls: uses LibreNMS's `api` middleware (`Authorization: Bearer <token>`, no OAuth, rejects URL query tokens with HTTP `401`), enforces `30` requests/minute per user (`throttle:30,1`), retains `laravel/mcp`'s `ValidateOrigin` check without ever setting allowed origins to `*`, returns HTTP `404` across `GET`, `POST`, and `DELETE` whenever MCP is off, the plugin is disabled, `laravel/mcp` is missing, or no Akvorado URL is configured, and logs one audit line per tool call (`tool`, `user_id`, `duration_ms`, `status`) without ever logging tokens, arguments, or results.
- **Shared Analytics Service & 8 Read-Only MCP Tools (`AkvoradoAnalyticsApiService`, `src/Mcp/Tools/*`):**
  - Extracted shared query and lookup logic from `AkvoradoApiV1Controller` into `AkvoradoAnalyticsApiService` so REST API v1 and MCP tools run the exact same Akvorado queries, record modes (`All records`, `Leaving only`, `Entering only`), LAG names, custom port names, `"Unavailable"` (`null`) handling, and LibreNMS `view` / `hasAccess()` authorization without internal HTTP calls. Existing REST API endpoints, fields, and `resolveOptionalPort()` behavior remain unchanged; when MCP is disabled, queries, cache keys, pages, and REST responses remain identical to v0.37.0.
  - Exposes exactly 8 `#[IsReadOnly(true)]` tools with strict input validation (`additionalProperties: false`, `period` enum `15|60|360|1440|10080`, ISO 8601 + timezone `start`/`end` alternative, strict port lookup failing with zero Akvorado queries on unknown `ifName`, ambiguity errors listing only authorized matches, identical not-found/access-denied errors, no `raw_filter` or forced cache refresh): `find_devices_and_ports`, `get_exporter_health`, `get_traffic`, `get_top_talkers`, `get_conversations`, `investigate_ip`, `analyze_traffic_spike`, and `get_traffic_anomalies`.
  - Structured + mirrored JSON text answers with exact UTC `start`/`end`, explicit units on every number, `record_mode` + readable label, comprehensive `warnings`, `null` + reason for unavailable values (never `0`), default 10 / max 25 rows, optional `include_points` capped at 60 points per series, ~40 KB valid-JSON size cap (`truncated` + `removed_rows`), redacted upstream errors, and server instructions guarding against prompt injection in network strings while explaining sampling and all three record modes.
- **Settings UI & Documentation (`settings.blade.php`, `AkvoradoSettings`, `README.md`, `docs/mcp-tools.json`):**
  - Added the **AI access (MCP)** section to Plugin Settings with on/off switch, endpoint URL + HTTP-safe copy button, privacy disclosure, dedicated-user guidance, and copyable Antigravity & Claude Code configuration examples using `YOUR_TOKEN` (never displaying or creating real tokens).
  - Updated `README.md` with **Use with AI apps (MCP)** and noted in `docs/mcp-tools.json` that the built-in MCP server is now the recommended integration path while preserving all existing tool names.

## v0.37.0

- **Per-Exporter `"Traffic records to count"` Setting (`RecordMode`, `PluginSettings`, `AkvoradoSettingsController`, `settings.blade.php`):**
  - Added an admin-only per-exporter setting keyed by LibreNMS device ID (`AKVORADO_FLOW_EXPORTER_RECORD_MODES`) with three modes: **All records** (default), **Leaving only** (`InIfName = ""`), and **Entering only** (`InIfName != ""`) so switches that emit both ingress and egress sFlow records can be counted accurately without scaling or dividing traffic.
  - Saved via `POST /plugin/akvorado/exporter-record-mode` (`web` + `auth` CSRF middleware, `plugin.admin` gate) using `withSettingsLock()`, `readFreshSettings()`, and `saveFreshSettings()` so overlapping administrator updates never overwrite each other and saving the main Settings form preserves per-exporter modes.
  - Preserves byte-identical queries, cache keys, and traffic numbers whenever an exporter remains on the default **All records** setting.
- **Centralized Query Enforcement & Complete Service Scope (`FlowQuery`, `TrafficService`, fleet & device services):**
  - Applied per-exporter record modes in one place inside `FlowQuery::filter()` and `FlowQuery::multiExporterFilter()`, grouping multi-exporter clauses per device (`((ExporterAddress = A AND InIfName = "") OR ExporterAddress = B) AND <filters>`) so user, raw, and exclude filters cannot break the grouping.
  - Followed the setting across device and port charts, totals, Top Talkers, Conversations, "Who talks to whom", port mix, network-wide Top Talkers, Site Overview, IP Investigator, Anomalies, Spike Report, Capacity Forecast (Akvorado fallback), Traffic Heatmap, Historical Overlay, Port Comparison, Period Comparison, QoS, LAG Analysis, LAN Port Investigation, Timeline, CSV exports, and REST API v1 (adding the mode to cache keys only when non-default, and keeping **Open in Akvorado** and the displayed filter box aligned with the real query).
  - Kept existence/diagnostic queries on **All records** (switch port names, exporter activity, Flow Diagnostics, Port Visibility, Path Investigator, Broadcast & Multicast, OT Security, Dependencies, Firewall Readiness, and the *Input port → Output port* Sankey diagram), adding an explicit **"Traffic may be counted twice"** notice on bitrate-displaying views whenever a scoped exporter uses a non-default setting.
- **Accurate Selected-Port Handling & LAG Awareness (`RecordMode::resolvePortScope()`, `LagMembers::parentLagForPort()`, `FlowCoverage`, `panel.blade.php`):**
  - In **Leaving only**, selected-port Out uses leaving records (`InIfName = "" AND OutIfName = "P"`), In uses entering records (`InIfName = "P"`), and combined queries use `(InIfName = "P" OR (InIfName = "" AND OutIfName = "P"))`. In **Entering only**, both In and Out use entering records (`InIfName != ""`).
  - When a LAG is selected in **Leaving only**, verified `ports_stack` members (`high_port_id` = member, `low_port_id` = LAG) are always included for Out; if LAG membership is unknown in LibreNMS, Out clearly states that it is not available instead of showing zero. When a verified LAG member is selected in **Entering only**, Out likewise reports unavailable instead of zero.
  - Labeled In as **In may be incomplete** when observed flow traffic is below 80% of SNMP.
- **On-Demand `"Check for double counting"` Diagnostic (`DoubleCountingCheckService`, `AkvoradoTab`, `flow-diagnostics.blade.php`):**
  - Added an admin-only **Check for double counting** action on the device's **Flow diagnostics** page (runs only when clicked, with bounded pooled `l2bps` queries and clear Akvorado error handling, and shows save confirmation/error banners once from `akv_settings_saved` / `akv_settings_error`).
  - Adds a **Whole switch** row summing 60-minute outgoing RRD averages across up to 256 physical ports (excluding LAGs and non-physical interfaces) against exporter total L2 bitrate (`OutIfName != ""`) for **All records**, **Leaving only**, and **Entering only**. Marks the whole-switch row **Incomplete** (returning **No clear recommendation** while still displaying the measured numbers and reason) when there are more than 256 physical ports or when ports without RRD history carried more than 5% of outgoing traffic in the latest poll.
  - Compares up to 5 busy ports/LAGs over the last 60 minutes against historical 60-minute outgoing SNMP from LibreNMS RRD (`LagAnalysisService::readPortHistoricalRrd()`), summing member SNMP against combined LAG + member flows for verified LAGs, skipping unknown LAGs with a note, marking physical ports with `< 10%` entering records under unknown LAG membership as **may belong to a LAG** (still eligible for **Leaving only**), and blocking **Entering only** recommendations when unknown LAGs exist.
  - Says `"double counting was not detected"` only when a complete whole-switch row falls within 90–110% for **All records**; recommends a mode only when the complete whole-switch **All records** total exceeds 110% and both the whole switch and at least 3 ports/LAGs (`>= 10 Mbps`) fall within 90–110% in that mode (preferring **Leaving only** when both fit and noting why); never changes settings automatically, instead offering a **Use this setting** confirmation button.
- **Transparent Counting Indicators & Smarter Exporter Health (`record-mode-badge.blade.php`, `ExporterHealthService`, `ExporterInventory`, `SiteRegionalOverviewService`):**
  - Added a subtle counting badge near totals when non-default (for example **Counting traffic leaving the switch**) with a fast tooltip explaining what may be missing, plus mixed-settings notices on multi-exporter pages.
  - Stopped flagging high unknown ingress as **Degraded** in **Exporter Health** when an exporter is set to **Leaving only**; kept **Degraded** in **All records** with **"This switch may report traffic twice"** and a direct link to the Diagnostics double-counting check.
  - Made exporter bitrates on **Exporter Health**, **Exporters**, **Site Overview**, and REST API `/api/v1/akvorado/exporters` follow each exporter's setting (reusing `ExporterHealthService`'s existing `all` and `InIfName = ""` queries). When the query for an exporter's mode fails or is cut off by Akvorado's `dimensions-limit`, bitrates are reported as **Unavailable** (`null` in REST API — never `0` and never another mode's bitrate), health stays activity-based, Flow/SNMP ratio checks are skipped, and affected exporters are excluded from site/overview sums with explicit **Incomplete** notices, while a successful complete query without an active exporter reports a real `0 bps`.
- **Less Clutter from `"Name this port"` & Inline Port Naming Across Conversation/Talker Tables (`PortNameResolver::nameablePort()`, `port-badges.blade.php`, `panel.blade.php`, `name-port-modal.blade.php`, `AkvoradoSettingsController`):**
  - Revealed `.akv-name-port-btn` only on row hover and keyboard focus (always visible on touch devices), matching the exclude (`−`) button with zero layout shift.
  - Added an admin-only inline pencil icon next to eligible port badges in **Top talkers** (*Service port*), **Who talks to whom** (*Service*), **Top conversations** (*Service port*), and **Conversation explorer** (*Destination port*) — hidden at rest, shown on hover or keyboard focus of that single badge with zero layout shift, and always visible inline on touch devices. Clicking the badge still filters; only the pencil opens the dialog with protocol and port prefilled; hidden for non-admins, already-custom ports, `"Other"`, `"Unclassified"`, port `0`, and non-TCP/UDP protocols; saving returns to the exact same tab, `who_by` mode, filters, and time range and displays the new name immediately even when flow payloads are cached.

## v0.36.1

- **LAG members are read in the direction LibreNMS stores them (`LagMembers`):** LibreNMS keeps the member port in `ports_stack.high_port_id` and the aggregate in `low_port_id`, but the plugin read them the other way round. LAGs were therefore never recognized: switch ports showed `0/4 +1` instead of `LAG 4`, and **Include discovered LAG members**, LAG analysis and capacity forecasts found no members. A selected member port or VLAN interface is no longer treated as an aggregate.
- LAG names still need LAG membership in LibreNMS. If a LAG keeps its original name, run `./lnms device:discover <device> -m ports-stack` and check that the device has rows in `ports_stack`.

## v0.36.0

- **Shared Port Service Name Resolution (`PortNameResolver`, `FlowFormatter`):**
  - Added `PortNameResolver` with deterministic precedence (`Custom names from Settings → Built-in list → Bundled Wikipedia community names when enabled → Akvorado IANA label for ports < 49152`), separate TCP and UDP lookups, source-ordered unknown-protocol resolution (uses the highest-priority source that names TCP or UDP — showing single-protocol names with the protocol in the tooltip such as `WireGuard (UDP)`, deduplicating matching names, and combining distinct TCP/UDP names TCP-first such as `HTTPS / QUIC` with `TCP: HTTPS, UDP: QUIC` in the tooltip — so lower sources never hide or replace higher-source names), and per-request source caching with zero runtime external requests and zero additional Akvorado queries.
  - Preserved Akvorado IANA labels alongside normalized numeric ports (for example `873/rsync` and `2233/infocrypt`) so the same port resolves identically across port charts and legends, port mix, Top Talkers, Conversations, "Who talks to whom", Sankey diagrams and tables, Anomalies, Dependencies, IP Investigator, Firewall Readiness, CSV exports, and REST API v1 (`service_name` and `service_name_source` added while keeping existing fields; `docs/openapi-v1.yaml` updated).
  - Always displays the port number (and protocol when known, e.g. `UDP/51820 WireGuard`) with source tooltips (`"Name from: … Based on the port number."`) and full multi-use alternatives; filters, links, cache keys, and grouping continue to use numeric ports.
  - Kept `FlowFormatter::serviceName()` scoped strictly to custom and built-in names so enabling community names never changes anomaly counts, ephemeral-port filtering, dependency classification, or firewall readiness results.
- **Extended Built-in Port List (`FlowFormatter::builtInServiceName()`):**
  - Added vendor-verified infrastructure ports: Cloudflare Tunnel (`TCP/7844`, `UDP/7844`), Tailscale (`UDP/41641`), ZeroTier (`UDP/9993`), Proxmox VE (`TCP/8006`), WinBox (`TCP/8291`), MikroTik API (`TCP/8728`, `TCP/8729`), iPerf3 (`TCP/5201`, `UDP/5201`), Plex (`TCP/32400`), rsync (`TCP/873`), NFS (`TCP/2049`), and iSCSI (`TCP/3260`), keeping all existing entries and excluding ambiguous multi-product ports (`8123`, `9000`, `9090`).
- **Custom Port Names & Inline "Name this port" Action (`PluginSettings`, `AkvoradoSettingsController`, `settings.blade.php`, `partials/name-port-modal.blade.php`):**
  - Added an admin-only multi-line **Custom Port Names** field (`AKVORADO_FLOW_CUSTOM_PORT_NAMES`, one entry per line: `UDP/51835=WireGuard` or `8443=UniFi`) that preserves blank lines and `#` comments, validates protocols, ports (`1–65535`), names (`1–40` chars without control characters), overlapping duplicates, and the 1,000-entry cap with exact line numbers, and protects HTML, attributes, JS, and CSV exports against XSS and spreadsheet formula injection.
  - Added an admin-only **Name this port** action on unnamed/non-custom ports (including ports where only one protocol has a custom name, preselecting the other protocol in the dialog to avoid duplicate errors) in the Port mix, Top Destination Ports, and Unexpected Destination Ports, backed by `POST /plugin/akvorado/port-names` (`web` + `auth` CSRF middleware + `plugin.admin` gate). All settings writes (`storePortName`, `update`, and `reset`) read and save fresh `App\Models\Plugin` (version 2) rows inside an exclusive file lock (`PluginSettings::withSettingsLock()`, failing cleanly without saving if the lock cannot be acquired), refresh `PluginManager`'s in-memory copy for the rest of the request, and compare the Settings page's custom-port-names hash against the fresh database value so overlapping saves never overwrite each other.
- **Optional Bundled Community Port Names from Wikipedia (`scripts/update-community-ports.php`, `resources/data/community-ports.json`, `.github/workflows/update-community-ports.yml`):**
  - Added an offline generator script (`scripts/update-community-ports.php`) fetching Wikipedia's *List of TCP and UDP port numbers* via the MediaWiki API, trimming em-dash explanations, preferring parenthetical short forms for long names (e.g. `HTTP`, `HTTPS`, `DICOM`, `ONC RPC`), and truncating remaining long names at word boundaries with `…` within 40 characters; committed a real bundled dataset (`resources/data/community-ports.json`, 1,805 entries, CC BY-SA 4.0) with `resources/data/NOTICE-community-ports.md` and a pinned-SHA monthly/manual GitHub Actions workflow that fetches any existing update branch, pushes with an explicit `--force-with-lease`, runs tests, and opens or updates a review PR.
  - Added the opt-in **Use community port names** setting (`AKVORADO_FLOW_COMMUNITY_PORT_NAMES`, off by default) with CC BY-SA 4.0 attribution and multi-use formatting (`First / Second +N` with all uses listed in the tooltip).
- **Unified Directional Switch Ports & `ports_stack` LAG Grouping (`LagMembers::forDevice()`, `FlowFormatter::collapseDirectionPorts()`, `FlowFormatter::resolveDirectionPorts()`, `FlowFormatter::resolvePairSwitchPorts()`, `port-badges.blade.php`, `panel.blade.php`):**
  - Shared one directional switch-port resolver across **Top conversations**, **Conversation explorer**, **Who talks to whom**, and **Anomalies** so separate ingress-only and egress-only `byPair` records combine cleanly into `busiest ingress → busiest egress` (e.g. `2/1/15 → 1/1/1`) instead of `out: 1/1/1 +1`, counting only additional distinct ports in `+N` with directional tooltips (`In: …` / `Out: …` one line per direction), falling back only to exact-direction per-IP observations (`bySource`/`byDestination`) and FDB (never opposite directions), and never showing switch ports for `"Other"` (`—`) without altering any traffic numbers.
  - Added display-only LAG collapsing backed strictly by LibreNMS `ports_stack` (`LagMembers::forDevice()`, never guessing from `"0/N"` names when membership is unknown): when a LAG and its members (or multiple members of one LAG) appear in the same direction, they display as one entry (for example `LAG 4`) counting as one in `+N`, list the seen ports in the tooltip (`LAG 4: 1/1/23, 2/1/23`), and filter with `lag_members=1` when clicked; when only one physical member is seen, it keeps its port name and notes `member of LAG 4` in its tooltip.
- **Shared Fast Tooltips (`partials/tooltip.blade.php`, `partials/shared-style.blade.php`, `partials/host-cell.blade.php`, `hooks/port-badges.blade.php`):**
  - Replaced native `title` tooltips on `+N` badges, switch port and service badges, `?` help icons, port names, and truncated host names with one shared viewport-clamped `position: fixed` tooltip attached to `document.body` (never clipped by scrolling tables or 390px screen edges, styled for light and dark mode, inserted strictly via `textContent` with zero external dependencies or server requests).
  - Opens within 100 ms on hover (stays open when moving the pointer onto the tooltip), opens immediately on keyboard focus (`+N` and `?` are keyboard-focusable with ARIA labels and dynamic `aria-describedby`), toggles on touch tap for `+N`/`?` while letting link taps navigate normally, closes on `Escape` or outside tap, and formats switch port tooltips one line per direction (`In: …` and `Out: …`).

## v0.35.0

> **Breaking / upgrade note — Experimental pages are now off by default:** **OT Security** and **Firewall Readiness** are now opt-in and disabled by default on new installations. When disabled, they are hidden from every menu, sub-navigation bar, and device-tab link, and their page, CSV export, and API endpoints return HTTP `404`.
> - **How to turn them on:** Open **Overview → Plugins → Akvorado — Settings** and enable **Enable OT Security page & API** and/or **Enable Firewall Readiness page & CSV export**, or set `AKVORADO_FLOW_OT_SECURITY_ENABLED=true` and `AKVORADO_FLOW_FIREWALL_READINESS_ENABLED=true` in LibreNMS `.env`.
> - **Upgrading with existing OT zones:** If `ot_zones` is already configured and `ot_security_enabled` has never been saved, **OT Security** stays enabled automatically until you explicitly toggle and save the setting.

- **Hide "Not configured" Devices by Default (`ExporterHealthService`, `SiteRegionalOverviewService`, `ExporterInventory`):**
  - Hid `not_configured` rows on **Exporter Health** and **Exporters**, and all-unconfigured sites/groups on **Site Overview**, replacing them with a single compact toggle line (for example, `83 not configured · Show` / `Hide`, backed by `?show_unconfigured=1`).
  - Explicit filters or searches matching unconfigured devices (`status=not_configured`, search `q`, or scoped site filters) still show them; exporters with status `unknown`, `no_flows`, `delayed`, `idle`, or `device_down` are never hidden.
- **Clearer Site Overview Exporter Card (`SiteRegionalOverviewService`, `overview/index.blade.php`):**
  - Kept v0.34.6's `ExporterHealthService`-backed counts and `status=attention` link, updating the card summary to concise non-zero counts (`N sending (M degraded) · N no flows · N unverified`) and showing the green **All expected exporters sending** banner only when every expected exporter is healthy.
- **Useful Sending Exporter Count on Network-Wide Top Talkers (`GlobalTrafficService`, `global/index.blade.php`):**
  - Replaced `"Scoped to 50 of N authorized exporters"` and `"Showing the top 50 observed exporters out of N mapped authorized devices"` with the count of exporters actively sending flows, showing the per-query limit warning only when more than 50 exporters are sending and explicitly stating when exporter activity could not be measured.
- **Anomalies — Ignore Ephemeral Ports by Default & Readable Chart (`AnomalyDetectionService`, `anomalies.blade.php`):**
  - Excluded unnamed ephemeral destination ports (`>= 32768`, keeping `OtSecurityService::OT_PORTS` and named services from `FlowFormatter::serviceName()`) from **Unexpected Destination Ports** and `totalSignals` before the 10-row cap, with a `N high ports hidden · Show` (`?show_high_ports=1`) toggle.
  - Scaled the **Expected Baseline vs. Observed Traffic** SVG chart strictly to observed and expected values (`AnomalyDetectionService::chartGeometry()`), clipping extreme P95 spikes to the top plot boundary with a visible marker and real P95 value in its tooltip, and expanded the chart to full card width without changing anomaly detection thresholds.
- **Plain Wording & Shared Two-Line Host Cell (`HostCell`, `partials/host-cell.blade.php`, `FlowFormatter`, `FlowQuery`):**
  - Replaced repeated `"completed buckets only"` KPI subtitles with a single tooltip; displayed `::` as `Non-IP` and protocol `0`/`HOPOPT` + port `0` as `Unclassified` without altering filter parameters or links; fixed dimension chart headings (e.g. `"Top source IPs over time"`) and replaced `"L3BPS"` with `"L3 bitrate"`.
  - Standardized host rendering with one shared `partials/host-cell.blade.php` partial (LibreNMS display name on line 1 truncated with full-name tooltip, IP on line 2, or IP only when unnamed) across **Top Talkers** (device and network-wide), **Conversations**, **Exporter Health**, and **Exporters** (fixing **Exporters** to show LibreNMS display names instead of raw IP hostnames).
  - Updated exclude (`−`) buttons to reveal cleanly on row hover and keyboard focus (always visible on touch devices) with accessible `aria-label`s, zero layout shift, and clean single-line alignment in network-wide **Top Conversations**.
- **Device Tab Top Talkers — "Who talks to whom" (`FlowFormatter::whoTalksToWhom()`, `panel.blade.php`, `chart-script.blade.php`):**
  - Replaced the side-by-side **Most active peers** lists and `⇄` divider with one grouped **Who talks to whom** table built directly from `$panel['conversations']` (no extra Akvorado query), showing up to 8 real groups plus `"Other"` last, up to 5 real peers plus `"Other"` last per group, `+N more` links to **Conversations** for hidden peers and hidden groups, exact `in`/`out` switch ports (`—` if unknown, never guessed), per-pair services on peer rows, and a keyboard-accessible URL-synced **By source / By destination** switch that stays preserved across host clicks, `+N more` links, and filter/port form submissions without page reload.
  - Preserved `topSources` and `topDestinations` in the REST API and spike report and removed unused `.akv-peers-*` CSS.

## v0.34.7

- **Targeted Per-IP Switch Port Resolution for Lower-Volume Talkers (`FlowQuery`, `FlowFormatter`, `TrafficService`):**
  - Added `FlowQuery::ipInterfaces()` and `FlowFormatter::ipInterfaces()` / `mergeIpInterfaces()` to issue targeted 2-dimension Sankey queries (`['SrcAddr', 'InIfName']` and `['DstAddr', 'OutIfName']`) in a single `postPool()` batch, restricted to the IPs shown in rankings and conversations, excluding unknown interfaces (`InIfName != ""` / `OutIfName != ""`), and bounded by `AkvoradoClient::boundedLimit()`.
  - When `dimensions-limit` is too low for ~4 rows per displayed IP, `TrafficService::partitionIpInterfaceBatches()` splits the displayed IPs into batches (up to 4 batches per direction) inside the same pool and merges the results so multi-port hosts do not crowd out remaining displayed hosts.
  - Prevents busy multi-interface pairs in the 30-row 4-dimension `conversationInterfaces` query from crowding out switch ports for lower-volume hosts, while keeping the 4-dimension query for the per-conversation column and preserving the `primary direction → FDB → opposite direction → in:/out: fallback` priority.
  - Caches successful per-IP results independently, skips the queries when no IPs are displayed, and degrades gracefully without failing the page or caching transient failures.
- **OT Security — New & Unverified OT Relationship Tables (`OtSecurityService`, `ot/index.blade.php`):**
  - Added a **New OT Communication Relationships** table listing confirmed `newOtPairs` with source, destination, protocol/port (and industrial protocol label), average bitrate, LibreNMS device/PTR names, and Global IP Investigator links.
  - Listed `unverifiedOtPairs` (where historical checks failed or baseline data was unavailable) in a separate **Unverified OT Pairs** table so unverified candidates are never mixed with confirmed new relationships.
  - Normalized protocol labels on OT pairs and ensured all IPs in `newOtPairs`, `unverifiedOtPairs`, and `remoteAccessAlerts` are enriched via `IpEnricher`.
- **OT Security — Honest Unconfigured-Zone States & External IP Badges (`OtSecurityService`, `ot/index.blade.php`):**
  - When `ot_zones` is not configured, Matrix policy violations, OT ↔ Internet flows, and Remote access to OT KPIs and cards display **Not evaluated** with a direct link to Akvorado Settings instead of misleading `0` / `"No violations"` states.
  - Renamed **Observed OT assets** to **Endpoints using OT ports** when zones are not configured, and marked publicly routable IP addresses with an **External** badge (`OtSecurityService::isPublicIp()`).

## v0.34.6

> **Important upgrade notice:** On Akvorado installations using the default `console.dimensions-limit` (50), **OT Security** and **Firewall Readiness** (as well as Dependency Mapping and switch-level anomaly port lookups) sent `limit` values above 50, which Akvorado rejected with an HTTP error — causing **OT Security** and **Firewall Readiness** to silently display empty results or `0 violations`. **Please re-check your OT Security and Firewall Readiness pages after updating to `v0.34.6`.**

- **Respect Akvorado `console.dimensions-limit` Across All Graph Queries:**
  - Added `AkvoradoClient::boundedLimit(int $wanted): int` and applied it across `OtSecurityService`, `FirewallMigrationService`, `DependencyMapService`, `AnomalyDetectionService`, `ExporterHealthService` (fixing `max(50, ...)` ignoring limits below 50), `ExporterInventory`, `TrafficService`, `GlobalTrafficService`, `IpInvestigatorService`, `PathInvestigationService`, `SiteRegionalOverviewService`, `BroadcastMulticastService`, `QosAnalysisService`, `SpikeInvestigationService`, `LanPortInvestigationService`, `PortVisibility`, and `PeriodComparison`.
  - Updated formatter caps, truncation detection, `generalLimit`/`otPortLimit`/`sliceLimit`, and caveat text to reflect the effective bounded limit, and bumped cache key prefixes with the effective limit included so stale failed responses are never reused.
  - Cached failed `AkvoradoClient::consoleConfiguration()` lookups (`ok = false`, limit `50`) for the rest of the request and for 30 seconds under a separate cache key so unreachable collectors do not trigger repeated `/configuration` timeouts per `boundedLimit()` call, without ever overwriting a valid cached configuration.
- **Never Report Failed Queries as "No Findings":**
  - **OT Security (`OtSecurityService`, `ot/index.blade.php`):** Returns `ok = false` when both `detailed` and `ot_flows` fail; when any subset of `detailed`, `ot_flows`, or `prev_ot_flows` fails, returns explicit `partial` warnings shown above the KPIs and marks KPI cards as `Incomplete` / `Unavailable` rather than displaying a clean `0 violations`.
  - **Firewall Readiness (`FirewallMigrationService`, `firewall/index.blade.php`):** Returns `ok = false` when all baseline slices fail; counts and displays failed slices and excludes them from `X/Y windows` denominators instead of treating failed slices as empty traffic; flags unavailable post-migration comparisons without showing false `Preserved`/`Dropped after` statuses; includes failed-slice, truncation-limit, and unavailable post-migration `#` warning lines above the CSV header in `toCsv()` and writes `unavailable` (not `baseline`) in the Migration Status column when post-migration comparison fails.
  - **Dependency Mapping (`DependencyMapService`, `dependencies/index.blade.php`):** Explicitly reports Akvorado query failures when both queries fail; when only the `recent` query fails, preserves baseline dependencies without falsely classifying them as `Missing communication`.
- **Port-Scoped FDB Authorization (`IpEnricher::resolveLocalSwitchPorts()`):**
  - Restricted local switch FDB port resolution to ports the viewer is permitted to view (`Port::hasAccess($viewer)` + `Gate::forUser($viewer)->allows('view', $port)`), closing an information leak for port-restricted users on `PortTab`.
  - Ranked all switch FDB candidates first so when an IP's best access port is hidden from the viewer, no result is returned rather than falling back to a visible trunk/uplink port.
- **Correct Switch Port Resolution for Egress-Only Exporters:**
  - Extracted `FlowFormatter::resolveTalkerSwitchPorts()` from `panel.blade.php` and fixed the priority order to `primary direction → local FDB → opposite direction → directional fallback (in:/out:)`, so an endpoint attached to `1/1/5` on an egress-only exporter resolves to `1/1/5` via the reverse flow instead of `out: 2/1/1` (uplink).
- **Site Overview & Exporter Health Verification and Count/Link Alignment:**
  - Checked `$known['ok']` in both `ExporterHealthService` and `SiteRegionalOverviewService`: when Akvorado's `widget/exporters` list is unavailable, unconfirmed inactive devices are classified as `unknown` (`Status unverified`) with a visible warning rather than `not_configured` (preventing false `"All expected exporters sending"` banners).
  - Aligned Site Overview's `"N require investigation →"` count (`attentionExporters = no_flows + delayed + unknown`, excluding `device_down` and `idle`) with Exporter Health's `status=attention` filter, and added `unknown` and `not_configured` to `ExporterHealthController`'s allowed status filters.
- **Targeted History Verification (`points >= 5`) & Failure Reporting:**
  - Raised targeted historical `graph/line` verification queries in `AnomalyDetectionService` (new conversations) and `OtSecurityService` (new OT relationships) from `points: 4` to `points: 5` to satisfy Akvorado's `min=5,max=2000` validation constraint (verified no other `graph/line` query can drop below 5 points).
  - Updated `anomalies.blade.php` and `ot/index.blade.php` so failed targeted history checks never report `"No newly observed high-volume conversations detected"` or a clean `0` KPI; instead they explicitly report that verification could not be completed and how many candidate pairs were unverified.
- **Consistent Exclusion of Disabled Devices Across Fleet Pages:**
  - Applied `where('disabled', 0)` consistently across `SiteRegionalOverviewService`, `GlobalTrafficService`, `ExporterInventoryController`, `IpInvestigatorService`, `PathInvestigationService`, `OtSecurityService`, `FirewallMigrationService`, `DependencyMapService`, and `DeviceScope` dropdown helpers — matching `ExporterHealthService` so exporter totals stay consistent across all fleet-wide views.
- **Cleanup:**
  - Removed duplicate `AkvoradoTab::buildSwitchPortMap()` in favor of `IpEnricher::switchPortMap()`.
  - Removed the unused `talker_meta` branch from `resources/views/hooks/port-badges.blade.php` (and unused `.akv-talker-ports` CSS).
  - Aligned `TrafficService`'s `conversationInterfaces` request and formatter cap to `FlowQuery::CONVERSATION_IF_LIMIT` (`30`, matching `FlowQuery::sankey()`'s cap and bounded by `dimensions-limit`).

## v0.34.5

- **Spacious, Uncrowded Communications Map (Sankey):**
  - Increased vertical height, doubled inter-node breathing room (`gap: 22px`), and added a `14px` minimum visual bar height (with vertically centered proportional ribbons) so lower-volume interfaces at the bottom no longer collide or stack on top of each other when one dominant uplink carries most traffic.
  - Widened label truncation limits (`26`/`24` chars) so labels such as `destination port unknown` fit cleanly without cutting off, and formatted tiny sub-`0.1%` unknown-ingress banners as `<0.1%` instead of `0.0%`.
- **Direct Port Picker Inside Port Health Tab:**
  - When viewing **Port health** on `"All observed switch traffic"`, added an inline port selector (with live search filter for switches with > 8 ports, an `Inspect port health` button that preserves the time range and stays on the **Port health** tab, quick-pick pills for interfaces currently active in flows, and a shortcut to the **All ports table**).

## v0.34.4

- **Consistent Full-Width Layout & Navigation Across All 10 Global Akvorado Pages:**
  - Unified `.akv-page` shell width and margins in `shared-style.blade.php` across **Site Overview**, **Top Talkers**, **IP Investigator**, **Path Investigator**, **Dependencies**, **Exporter Health**, **Exporters**, **OT Security**, **Firewall Readiness**, and **Settings** so navigating between tabs no longer shifts page width or wraps the sub-navigation bar onto a second line.
  - Added the shared top sub-navigation bar (`partials/subnav.blade.php`) to **Plugin Settings**, standardized `"Akvorado — "` panel headings across all 10 pages, and removed duplicate panel-header quick-jump buttons that duplicated the sub-navigation bar directly above them.
  - Standardized input sizing (`input-sm` / `btn-sm` on **Exporter Inventory**) and widened search/target inputs on **IP Investigator**, **Dependencies**, and **Exporter Inventory** so placeholder text is no longer clipped.
- **UI & Accuracy Fixes Across Global Views:**
  - **Exporter Health (`ExporterHealthService::sortRows()`):** Fixed row ordering so active **Healthy** exporters appear right below issues (`No flows` / `Delayed`) instead of being buried underneath `Not configured` devices; added distinct dashed pill styling for `Not configured` rows.
  - **Site Overview (`SiteRegionalOverviewService`):** Separated unconfirmed auto-matched devices (`not configured`) from genuinely expected silent exporters — matching **Exporter Health** instead of reporting non-exporting APs/sensors/UPS devices as `"require investigation"` / `"silent"`.
  - **Network-wide Top Talkers (`GlobalTrafficService` & `global/index.blade.php`):** Excluded the unattributed port `0` placeholder from **Top Destination Ports**, styled `Other` in **Top Conversations** as muted text instead of pink `<code>`, and ensured tiny bitrate bars remain cleanly visible (`min-width: 2px`).

## v0.34.3

- **Dedicated Switch Port & Service Port Columns in Top Talkers:**
  - Replaced inline stacked badges in **Top by Source/Destination IP** and **Most active peers (Sources / Destinations)** with aligned **Switch port** and **Service port** table columns matching the **Conversations** tab layout (while keeping the **Share** progress bar and centered `⇄` divider).
  - Added egress/ingress fallback tracking (`bySourceFallback` / `byDestinationFallback`) to `FlowFormatter::conversationInterfaces()` so egress-only exporters (such as sFlow switches reporting `InIfName = unknown` with populated `OutIfName`) still display the observed switch port (`out: 2/1/15`) — including for `::` non-IP rows and with `+N` overflow tooltips when an IP traverses more than two ports.

## v0.34.2

- **Switch Port (`ifName`) Column on Anomalies — Unexpected Destination Ports & New Conversations:**
  - Added a clickable **Switch port** (`InIfName → OutIfName`) column to **Unexpected Destination Ports** and **New Conversations** on switch-level **Anomalies** (`section=anomalies`) views.
  - Uses targeted, cached Akvorado Sankey lookups (`['Proto', 'DstPort', 'InIfName', 'OutIfName']` and `['SrcAddr', 'DstAddr', 'InIfName', 'OutIfName']`) scoped strictly to the detected unexpected ports and new conversations so high-volume baseline traffic (e.g. `TCP/443`) cannot crowd them out of top-N rankings; degrades gracefully if unavailable and skips extra lookups when already scoped to a single interface.
  - Clicking a matched LibreNMS switch port badge (with `ifAlias` tooltip) opens that interface on the switch's Akvorado tab filtered directly to the unexpected protocol/port (or conversation) and exact anomaly window; clicking any **Protocol / Port** pill also drills directly into that service in the anomaly window.
  - Fixed PHP float array key truncation on the **Anomalies** filter form (`0.5 Mbps`, `Z ≥ 2.5`, `Z ≥ 3.5` options now preserve exact decimal values and selected state without PHP 8.2+ deprecation notices) and improved dark-mode contrast on protocol/port code badges.

## v0.34.1

- **Context-Aware Site & Fleet Links from Device Tabs:**
  - Pre-filtered the site/fleet navigation links inside a device's **Akvorado** tab (**Diagnostics** and **Security & QoS** dropdowns, plus the unmapped-exporter setup card) using the current switch's context (`InvestigationContext::siteFleetQueryParams()`):
    - **Exporter inventory** now pre-filters to the switch's LibreNMS site (`location_id`) or falls back to `q=<hostname>` (clamped to 80 chars) when the switch has no site assigned.
    - **Site overview**, **OT Security**, and **Firewall Readiness** now carry the switch's site (`location_id` / `location`) and active time window (`period`).
    - **Top talkers** in the **Diagnostics** menu is renamed to **Network top talkers** to distinguish it from the switch's own Top talkers tab, and carries the switch's site (`location_id`), `period`, compatible `metric`, and validated base focus filters (`host`, `src`, `dst`, `exclude_host`, `dst_port`, `exclude_port`, `proto`, `src_as`, `hide_non_ip`).
    - **IP investigator** carries the switch's site (`location_id`), `period`, compatible `metric`, and any active endpoint filter (`host`, `src`, `dst`, or MAC) as `target`.
  - Added a muted **`Site / Fleet views`** section header inside the **Diagnostics** and **Security & QoS** dropdown menus so scope transitions from device-level to site/network-level views are immediately clear.

## v0.34.0

- **Switch Interface & TCP/UDP Service Port Badges in Top Talkers and Conversations:**
  - Added clickable **Switch port** (`InIfName → OutIfName` from Akvorado with authorized LibreNMS ARP/FDB fallback on the current switch) and **Service port** (`TCP/443 HTTPS`, `UDP/53 DNS`, etc., derived from already-fetched `detailedFlows`) columns to **Top conversations**, plus the **Switch port** column to **Conversation explorer — protocol and destination port**.
  - Added inline clickable **Switch port** and **Service port** badges to **Top by Source/Destination IP** and **Most active peers (Sources / Destinations)** on the **Top talkers** tab so engineers can see both which physical switch port carried an endpoint's traffic and which TCP/UDP ports it used without leaving the list.
  - Clicking a matched switch port narrows the investigation directly to that interface on the same switch; clicking a service port filters by protocol and destination port.
  - Removed an accidental duplicate `Top ... over time` chart card on the **Top talkers** tab.

## v0.33.1

- **Fix named ports being ignored:** Akvorado labels known ports with their service name (`443/https`), but the plugin only accepted plain numbers. Port-mix donut links failed with HTTP 422, Sankey clicks, exclude (−) buttons and global "Top Destination Ports" links were missing, and named ports lost their service name.
- **Figures that change after updating:** Traffic on named ports is no longer counted as "Other / Ephemeral" in the application categories, mDNS and other discovery protocols are detected again, and the dependency map shows service names.
- Existing links that contain a `port/service` label now work. Only the port number (0-65535) reaches the query.

## v0.33.0

Comprehensive security, reliability, accuracy, UX consolidation, and static-analysis hardening release addressing every finding from the v0.32.0 code audit.

### Security
- **Block `raw_filter` device-scope escape across Web UI and REST API v1:** Added lexer-aware `FlowQuery::hasBalancedRawFilter()` (rejecting unbalanced parentheses, unmatched quotes, `--` line comments, and `/*` block comments), appended a trailing newline before the closing `)` in `FlowQuery::focusClauses()`, fixed `AkvoradoClient::validateFilter()` to require HTTP 200 with `message === "ok"` and empty `errors`, and enforced the shared `AkvoradoClient::validateFocusRawFilter()` guard (including the `advanced_filter` feature flag) across `/api/v1/akvorado/traffic`, `/top-talkers`, `/conversations`, global top talkers, and the device tab.
- **Fix NAC authorization leak in IP Investigator:** Scoped `ports_nac` queries strictly to `Device::query()->hasAccess($viewer)` plus per-row `Gate::forUser($viewer)->allows('view', $device)` verification so restricted users cannot see usernames or domains from unauthorized switches.
- **Add rate limiting & admin gate on cache bypass:** Added `throttle:30,1` on heavy global analytics & filter-assist endpoints, `throttle:60,1` on `/api/v1/akvorado/*` and `/plugin/akvorado/api/*`, and restricted anomaly `refresh=1` cache bypass to `plugin.admin` users.

### Broken Features Fixed
- **Dependency Map & Firewall Readiness pages:** Implemented missing `DeviceScope::locationOptions()` and `DeviceScope::groupOptions()` helpers.
- **LAG Analysis & Capacity Forecast SQL/RRD fixes:** Removed dropped `ports.ifHighSpeed` (and moved `ifInDiscards_rate`/`ifOutDiscards_rate` reads to the `ports_statistics` relation), updated RRD imports to `App\Data\Graphing\DataSeries` and `App\Graphs\Rrd\RrdSeriesReader` (guarded with `class_exists`), and fixed `CapacityForecastService` + `IncidentTimelineService` to consume the raw array returned by `AkvoradoClient::post()` instead of expecting an `{ok, data}` wrapper.
- **REST API v1 `/port-coverage` & `/traffic`:** Fixed swapped arguments in `AkvoradoApiV1Controller::portCoverage()` (`forDevice($device, $viewer, $minutes, $bounds)`) and populated `line`, `traffic_in`, and `traffic_out` in `/traffic`.
- **Fixed-window `DateTimeImmutable` crash:** Fixed `DateTimeImmutable`-to-`int` casts on `$bounds['start']` / `$bounds['end']` across `AkvoradoTab`, `LanPortInvestigationService`, `QosAnalysisService`, and `BroadcastMulticastService`.
- **Device tab inline JS syntax error:** Replaced `{{ json_encode(...) }}` inside `<script>` with `@json(...)`, restoring the interface filter (`#akv-port-filter`), filter validation (`#akv-raw-filter-check`), autocomplete, and Recent devices list.
- **MAC search & filter autocomplete:** Fixed `SrcMac`/`DstMac` → `SrcMAC`/`DstMAC` in `IpInvestigatorService` and updated `AkvoradoClient::completeFilter()` (`buildCompletePayload()`) to send Akvorado's structured `{what, column, operator, prefix}` payload.

### Analytics Accuracy & Honest Caveats
- **OT Security (marked Experimental):** Restricted likely-response separation to protocol-matched high ephemeral ports (`>= 32768`, never hiding remote-access ports such as RDP `3389` or OT ports), explicitly flagged unzoned private RFC1918 traffic talking to OT (`Other` zone + `unzonedOtAlerts`), raised `FlowFormatter` conversation/flow clamps from `30` to `200`, queried top 100 general + top 60 OT-port flows, and surfaced truncation warnings whenever top-N limits are reached.
- **Firewall Migration Readiness (marked Experimental):** Preserved portless protocols (`ICMP`, `ICMPv6`, `ESP`, `GRE`, `OSPF`, `VRRP`), replaced extrapolated `"8/30 days"` labels with honest `"X/Y windows"` counts for coarse slices, ended pre-migration baselines strictly before the last 24h when comparing post-migration traffic so new flows classify as `new_after`, and exposed per-slice truncation warnings.
- **Exporter Health:** Classified unconfirmed auto-matched devices never seen by Akvorado as `not_configured` (severity 0, excluded from `expectedExporters` and health score) instead of CRITICAL `no_flows`, and replaced the hardcoded top-50 exporter limit with Akvorado's advertised `dimensions-limit` (clamped `50–250`) with truncation disclosure.
- **Dependency Map & Global Totals:** Filtered probable server-to-client ephemeral reply flows (`TCP`/`UDP`, `DstPort >= 32768`) by default with opt-in `include_ephemeral=1`, and added a multi-exporter double-counting caveat on network-wide aggregates when more than one exporter is included.

### Navigation, Design, Saved Views & CI
- **Consolidated Navigation & Shared Stylesheet:** Replaced 10 flat **Plugins** menu entries with a single **Akvorado** entry and shared top sub-navigation bar (`partials/subnav.blade.php` + `partials/shared-style.blade.php`, with opt-in `AKVORADO_FLOW_LEGACY_FLAT_MENUS=true`), and grouped the ~18 device-tab buttons into four dropdowns (`Traffic`, `Port`, `Security & QoS`, `Diagnostics`).
- **Saved Views:** Preserved all newer device sections (`anomalies`, `spike-report`, `lan-port`, `capacity`, `timeline`, `bum`, `qos`, `lag-analysis`) and view parameters (`forecast_days`, `learning_days`, `resolution`) instead of silently saving them as `traffic`.
- **Static Analysis & Integration Tests:** Added `phpstan.neon.dist` + `phpstan-stubs.php`, `tests/inline-js-syntax.mjs` (verifying all inline Blade `<script>` blocks), `tests/integration-v0330.php` (36 execution-based regression checks), and PHPStan + inline JS syntax jobs in `.github/workflows/tests.yml`.

## v0.32.0

- Add Traffic Investigation Timeline (`section=timeline`) correlating Akvorado traffic events with LibreNMS alerts/syslog/eventlog and Fleet-Wide Exporter Coverage summary on Exporter Health.

## v0.31.0

- Add Traffic Change Attribution to the Spike Investigation Dossier and Interface/LAG Capacity Forecasting (`section=capacity` + `/api/v1/akvorado/capacity-forecast`).

## v0.30.0

- Add production shift-aware and calendar-bucketed anomaly baselines supporting per-site timezones, weekday/weekend shifts, holidays, factory shutdowns, planned maintenance, and scheduled backup windows.

## v0.29.0

- Add Firewall Migration Readiness Report (`/plugin/akvorado/firewall-readiness`) with CIDR/VLAN profiling, `/24` destination grouping, before/after comparison, and CSV/print export.

## v0.28.0

- Distinguish confirmed-zero vs. unavailable SNMP counters in LAG analysis and add Application Dependency Mapping (`/plugin/akvorado/dependencies`).

## v0.27.2

- Fix full-duplex directional LAG N−1 failover math, introduce explicit 3-state operational status (`up`/`down`/`unknown`), and add historical RRD window alignment.

## v0.27.1

- Fix missing service imports (`BroadcastMulticastService`, `QosAnalysisService`, `LanPortInvestigationService`) in `AkvoradoTab`.

## v0.27.0

- Add Broadcast/Multicast (`section=bum`) and QoS/DSCP (`section=qos`) troubleshooting views, shared cross-plugin `InvestigationContext` JSON copy/links, and P0/P1 security & resilience tests.

## v0.26.0

- Add Unified LAN Port Investigation (`section=lan-port`), endpoint identification confidence scoring, operational severity separation, LAG health flags, OT response separation, and explicit path evidence labels.

## v0.25.1

- Apply verified 4-status conversation novelty checks and negative-cache TTL to the OT Security dashboard.

## v0.25.0

- Harden anomaly detection: guard unavailable baselines/observations separately, add bounded targeted historical novelty rechecks, per-location timezones, and selectable `5m`/`15m`/`1h`/`1d` resolutions.

## v0.24.3

- Enforce `overview_panel` setting inside the `DeviceOverview` hook and clarify the settings label.

## v0.24.2

- Pass explicit `'both'` direction argument to `FlowQuery::filter()` across Anomaly, Spike, and LAG services.

## v0.24.1

- Add `AkvoradoClient::advertisedDimensions()` and `flowLastTimestamp()` helpers.

## v0.24.0

- Add read-only REST API v1 (`/api/v1/akvorado/*`), OpenAPI 3.1 specification (`docs/openapi-v1.yaml`), and MCP tool manifest (`docs/mcp-tools.json`).

## v0.23.0

- Add one-click Investigation Presets, Application Categories, Packet Size profile, Full-Screen Sankey, Recent Investigations history, and query execution timing.

## v0.22.0

- Add configurable retention-aware time limits (`retention_days`, `max_range_days`, `heatmap_max_days`) for fixed windows, custom ranges, and heatmaps.

## v0.21.0

- Add Network Traffic Path Investigator (`/plugin/akvorado/path-investigator`) with LLDP/CDP hop ordering, inferred hops, and asymmetric routing detection.

## v0.20.0

- Add Advanced LAG Load Distribution (`section=lag-analysis`) with imbalance score, N−1 capacity simulation, and elephant-flow concentration analysis.

## v0.19.0

- Add OT Security Dashboard (`/plugin/akvorado/ot-security`) and Approved vs. Observed Zone Communication Matrix.

## v0.18.0

- Add Automatic Traffic Spike Investigation Dossier (`section=spike-report`), alert template links, and Sanctum JSON endpoint.

## v0.17.0

- Add deterministic Traffic Anomaly Detection (`section=anomalies`) using Median + MAD hour-of-day baselines, novelty detection, and off-hours tagging.

## v0.16.0

- Add proactive Exporter Health dashboard (`/plugin/akvorado/health`), Nagios-compatible `akvorado:check-health` Artisan command, and JSON API.

## v0.15.0

- Add Site & Regional Traffic Overview dashboard (`/plugin/akvorado/overview`) and OS/Device Role scoping.

## v0.14.0

- Enrich Global IP Investigator with hub-and-spoke flow diagram, new peers, first/last seen timestamps, estimated volume, site/VLAN context, and external tool links.

## v0.13.1

- Halt expired fixed-window saved investigations with an explicit warning instead of silently falling back to live rolling traffic.

## v0.13.0

- Add Global IP Investigator (`/plugin/akvorado/ip-investigator`), Location/Device Group scoping, and OT/ICS service labels.

## v0.12.2

- Harden settings bearer-token encryption (3-state `inherit`/`stored`/`disabled`), bounded non-blocking UDP PTR timeouts, duplicate-IP disambiguation, and expired saved view protection.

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
