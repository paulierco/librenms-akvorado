# LibreNMS Akvorado

A LibreNMS plugin for investigating flow telemetry collected by Akvorado. Its telemetry queries are read-only. Open a device’s **Akvorado** tab to see traffic, find conversations and top talkers, and compare what the collector observed with LibreNMS interface data.

## Features

### Traffic Charts & Investigation UX
- **Multi-metric device & port traffic charts:** Switch between **L3 bits/s**, **L2 bits/s**, **Packets/s (`pps`)**, **Flows/s (`fps`)**, and **Estimated L3 bytes / bucket**, with automatic LibreNMS dark-mode theming.
- **95th Percentile (`P95`) & Bidirectional Mirroring:** Displays completed-bucket **P95** on Average stat cards and as dashed reference lines on the main chart; selected-port views include a persistent **Mirror In/Out** toggle plotting `InIf` above zero and `OutIf` below zero.
- **Fast time navigation & smart refresh:** Quick preset pills (`15m`, `1h`, `6h`, `24h`, `7d`), `← Prev` / `Next →` window stepping, click/drag chart zoom, one-click **Inspect peak (±5m)**, persistent **UTC / Local** timestamp toggle, smarter auto-refresh (live countdown that pauses while hovering charts or typing) + manual refresh button, and keyboard shortcuts (`1`–`5` switch tabs, `[` / `]` step windows, `r` reloads).
- **Top Talkers, Conversations & Protocol/Port Mix:** Full-width borderless zebra-striped tables with hover highlights, vertically aligned progress bars, tabular numeric alignment, a stacked **Top source IPs over time** chart and grouped **Who talks to whom** table (with keyboard-accessible **By source / By destination** switching) on the Top Talkers tab, **Rank by** mode (`Average`, `Peak burst (max)`, `Latest bucket`), and an interactive 1:1 circular **Protocol / port mix** donut with exploded slice pop-out, outer percentage callouts, clickable legend swatches, and well-known service names (`HTTPS`, `QUIC`, `DNS`, `WireGuard`, `VXLAN`, `BGP`, etc.).

### Filtering, Exclusion & Auto-Discovered Akvorado Schema
- **Active filter chips & collapsible drawer:** Always-visible removable filter chips, inline interface search filter, **Hide non-IP (`::`)** toggle, and **Exclude** host/CIDR & destination port (`!=`) filters with one-click `−` exclude buttons on talker and conversation rows.
- **Auto-discovered Akvorado dimensions:** Automatically exposes dimensions advertised by `/api/v0/console/configuration` — including `SrcPort`, `Proto`, `EType` (IPv4/IPv6), `InIfName`, `OutIfName`, `DstAS`, `SrcCountry`, `DstCountry`, `InIfBoundary`, `OutIfBoundary`, `InIfConnectivity`, `OutIfConnectivity`, `InIfDescription`, `OutIfDescription`, `InIfProvider`, `OutIfProvider`, `NextHop`, `BGPNextHop`, `ASPath`, `BGPCommunities`, `TCPFlags`, `ForwardingStatus`, `Dscp`, `IPTTL`, `SrcNetPrefix`, `DstNetPrefix`, `SrcVlan`, `DstVlan`, `SrcMAC`, and `DstMAC` — with schema-gated filter inputs and click-to-filter drill-downs.
- **Opt-in Advanced Akvorado filter:** Enable `AKVORADO_FLOW_ADVANCED_FILTER=true` (or toggle in Plugin Settings) for a raw Akvorado filter expression input with live server-side `/filter/validate` checks and `/filter/complete` autocomplete, always parenthesized inside the authorized exporter/port scope.
- **IP Enrichment (LibreNMS + optional PTR):** Automatically tags matching IPv4/IPv6 addresses with clickable badges linking to authorized LibreNMS devices and interfaces, plus opt-in bounded & cached Reverse DNS (`PTR`) hostname badges (`AKVORADO_FLOW_PTR_LOOKUP=true`).

### Communications Map, Diagnostics & Comparisons
- **Communications map (Sankey):** Six perspectives — *Input port → Output port* (with All / Known / Unknown ingress path filters), *Source IP → Destination IP*, *Source IP → Destination IP → Service port*, *Input port → Service port*, *Source AS → Destination AS*, and *Source Country → Destination Country* — with node-hover path highlighting and click-to-filter navigation.
- **Flow diagnostics & collector schema:** Exporter query status, latest nonzero bucket, historical unknown ingress/egress chart, plus an **Akvorado collector & advertised schema** card showing pipeline liveness (`widget/flow-last`), configured `dimensions-limit`, and advertised dimensions.
- **Port visibility table:** All device ports on one page with latest SNMP rates, named ingress/egress flow observation badges, live search, status filter pills (**All**, **Observed**, **Not observed**, **SNMP active & unobserved**), and clickable column sorting.
- **Comparisons & heatmaps:** Previous-period overlay with largest conversation increases and 8-pair presence rechecks; hourly **Traffic heatmap** (with UTC / Local+UTC tooltips); **Historical SNMP vs. Akvorado L2 overlay**; **Side-by-side port comparison**; aligned native LibreNMS SNMP counter history (traffic, errors, discards); and IF-MIB LAG physical-member discovery.

### Network-Wide Views, Security, Analytics & Native Operations
- **Global IP Investigator (`/plugin/akvorado/ip-investigator`):** Search any IPv4, IPv6, CIDR subnet, or MAC address across all authorized exporters — showing LibreNMS device, site, VLAN, ARP, and switch FDB context, inbound/outbound rates & estimated volume, first/latest observed timestamps, newly observed communication partners (`NEW`), an inline hub-and-spoke flow diagram, OT/IT services, and optional Graylog/Nautobot quick links.
- **Site & Regional Traffic Overview (`/plugin/akvorado/overview`):** Aggregate observed traffic with `% vs previous period` delta, active vs. silent exporter counts, and observation-boundary controls grouped by LibreNMS **Location**, **Device group**, **OS**, **Device role**, or advertised Akvorado **Region / Site / Group / Role / Country**.
- **Proactive Exporter Health & Alerting (`/plugin/akvorado/health`):** Segmented health score bar, collector pipeline lag, per-exporter last-flow age, flow rate (`fps`), unknown ingress %, and smart separation of down/idle switches from malfunctioning silent exporters. Includes a Nagios-compatible CLI check (`php artisan akvorado:check-health --nagios`) and authenticated JSON API (`/plugin/akvorado/api/health`).
- **Deterministic Traffic Anomaly Detection (`section=anomalies`):** Hour-of-day **Median + MAD (Modified Z-Score) + P95** baselines learned directly from Akvorado retention (configurable 3–7d baseline, noise floor, and sensitivity), dual-line baseline vs. observed SVG chart with clickable anomaly hours, off-hours tagging, plus new conversations, unexpected ports, and new destination countries/ASNs.
- **Automatic Traffic Spike Investigation (`section=spike-report`):** 7-point high-utilization dossier (utilization vs. baseline, largest contributing conversations, new pairs, protocol changes, SNMP errors/discards, exporter attribution health, and deterministic explanation) linked directly from LibreNMS port alerts.
- **OT Security Dashboard & Zone Matrix (`/plugin/akvorado/ot-security`, Experimental):** Approved vs. Observed zone communication matrix (`IT`, `OT`, `DMZ`, `Internet`, `Mgmt`, plus `Other` for unzoned RFC1918 traffic talking to OT), port-based OT/ICS protocol summary (Modbus TCP, S7comm, EtherNet/IP, OPC UA, BACnet/IP, DNP3, IEC-104, PROFINET, MQTT — explicitly presented as an estimate, not DPI), direct OT ↔ Internet alerts, possible unauthorized remote access alerts, and explicit top-N truncation disclosure.
- **Firewall Migration Readiness Report (`/plugin/akvorado/firewall-readiness`, Experimental):** Evidence-based CIDR/VLAN flow inventory for Palo Alto / FortiGate migrations with portless protocol support (`ICMP`, `ESP`, `GRE`), `/24` grouping, non-overlapping pre/post-migration comparison, honest window counts, truncation disclosure, and CSV/print export.
- **Advanced LAG Load Distribution (`section=lag-analysis`):** Per-member load bars with saturation highlighting, imbalance score, N−1 failover capacity simulation, logical vs. physical correlation, and concentrated elephant-flow detection.
- **Network Traffic Path Investigator (`/plugin/akvorado/path-investigator`):** Reconstructs observed Akvorado exporter hops ordered by LibreNMS LLDP/CDP neighbors and FDB/ARP hints, explicitly labeling non-exporting hops as **Inferred** and flagging asymmetric forward/reverse routing.
- **Investigation Presets, Retention & Hardening:** One-click schema-aware presets (High bandwidth, Elephant flows, Mice/scan bursts, DNS, Backup, Multicast, QoS, TCP flags, IPv4 vs IPv6, Internet egress, LAG imbalance), average packet-size profile, application category pills, full-screen Sankey, recent investigations history, configurable retention (`1–365` days), encrypted 3-state bearer token (`inherit`/`stored`/`disabled`), bounded non-blocking UDP PTR lookups, duplicate-IP site disambiguation / **Ambiguous** badges, and explicit expired fixed-window protection.
- **Read-Only REST API v1 & Built-in MCP Server (`/api/v1/akvorado/*`, `/api/v1/akvorado/mcp`):** Stable Sanctum-authenticated, per-device-authorized JSON endpoints (`/exporters`, `/traffic`, `/top-talkers`, `/conversations`, `/ip-investigation`, `/anomalies`, `/port-coverage`, `/lag-analysis`, `/incident`, `/ot-security`, `/path`) documented in [docs/openapi-v1.yaml](docs/openapi-v1.yaml), plus an opt-in built-in read-only MCP server powered by `laravel/mcp` (`POST /api/v1/akvorado/mcp`, off by default) for Antigravity, Claude Code, and other MCP clients.
- **Native Plugin Settings UI:** Configure every `.env` option directly in **Overview → Plugins → Akvorado — Settings** (or **Plugin Admin → Settings**) with immediate effect, `.env` fallback, encrypted bearer token storage, live **Test saved connection**, and one-click **Reset to `.env` defaults**.

## Screenshots

### Traffic & charts
![Traffic and charts overview](docs/screenshots/traffic-charts.jpg)

### Network-wide Top Talkers
![Network-wide Top Talkers](docs/screenshots/network-top-talkers.jpg)

### Traffic heatmap
![Hourly traffic heatmap](docs/screenshots/traffic-heatmap.png)

<details>
<summary>More views: Port visibility, Side-by-side port comparison, and Flow diagnostics</summary>

#### Port visibility
![Port visibility](docs/screenshots/port-visibility.jpg)

#### Side-by-side port comparison
![Side-by-side port comparison](docs/screenshots/port-comparison.jpg)

#### Flow diagnostics & collector schema
![Flow diagnostics and collector schema](docs/screenshots/flow-diagnostics.jpg)

</details>

## Supported versions

Verified automatically by the real Akvorado + LibreNMS end-to-end test suite in CI:

| Component | Oldest verified release | Newest verified release | Notes |
| --- | --- | --- | --- |
| **LibreNMS** | **26.12.0** | **26.12.2** | Requires PHP 8.2+ (8.4 in LibreNMS 26.12.x), Laravel 12.41.1+ or 13.x (`laravel/mcp ^1.2.1`, matching LibreNMS 26.12.x's locked `1.2.1` as well as `1.4+`), and `App\Graphs\Rrd\RrdSeriesReader` (introduced in 26.12.0, required by the historical RRD double-counting check). |
| **Akvorado** | **2.0.0** | **2026.12.0** | Requires Akvorado v2 (`orchestrator`/`inlet`/`outlet`/`console`) with `/api/v0/console/*` endpoints and static/SNMP interface metadata. |

A separate non-blocking weekly GitHub Actions workflow also tests against LibreNMS `edge` (`master`) and Akvorado `main`.

## Vendors with tested LAG names

LAG membership is always read strictly from active LibreNMS `ports_stack` rows (`high_port_id` = member, `low_port_id` = aggregate) and is never invented from interface names. Tested vendor structures:

- **Alcatel-Lucent OmniSwitch AOS6 / AOS8:** `0/N` (`ieee8023adLag`) ← physical `ethernetCsmacd` members (displayed as `LAG N`).
- **Cisco IOS / IOS-XE:** `Po<N>` and `Port-channel<N>` (`propVirtual` / `propMultiplexor`) ← all active `ports_stack` children are `ethernetCsmacd`. Non-LAGs such as `StackPort1`, VLAN interfaces, and subinterfaces (`Po1.400 <- Po1`) remain excluded.
- **HP ProCurve / ArubaOS-Switch:** `Trk<N>` (`propMultiplexor` / `propVirtual`) ← all active `ports_stack` children are `ethernetCsmacd`.
- **Juniper Junos:** `ae<N>` (`ieee8023adLag`) resolved through logical units `ae<N>.<unit>` (`propVirtual`) ← member units (`propVirtual`) ← exactly one `ethernetCsmacd` port each. Displayed as `ae<N>`; combines multiple units, counts each physical member once for SNMP, and matches `ae<N>`, its units, member units, and physical ports in flow filters.
- **Standard IF-MIB `ieee8023adLag` platforms:** Cisco Nexus (`Po<N>`), Cisco IOS-XR (`BE<N>`), Aruba CX (`lag<N>`), Dell OS10 (`Po<N>`), Huawei VRP (`Eth-Trunk<N>`), and FortiGate (`lag_*`).

If a switch exposes no `ports_stack` rows (for example, some AOS7 models) or a member port is missing or unauthorized for the current user, the plugin keeps original port names and does not guess LAG membership.

## Install

Use LibreNMS 26.12.0 or newer with Composer plugins and the device tab registry. As of **v0.38.0**, the plugin requires **PHP 8.2 or later** and **Laravel 12.41.1+ or 13.x** (support for Laravel 11 was dropped to support the official `laravel/mcp` package; `v0.39.0` lowers the constraint to `^1.2.1` so `./lnms plugin:add` succeeds on LibreNMS 26.12.x, which pins `laravel/mcp 1.2.1` in its lockfile). The LibreNMS web server must be able to reach the Akvorado Console API.

From the LibreNMS install directory, as the user that runs LibreNMS updates:

~~~sh
composer config --global repositories.akvorado-flow vcs https://github.com/paulierco/librenms-akvorado.git
./lnms plugin:add community/librenms-akvorado 0.40.0 && php artisan config:clear && php artisan view:clear && php artisan route:clear
~~~

The global Composer repository entry lets LibreNMS resolve the package again when it synchronizes plugins. LibreNMS records the package and version constraint in its Composer plugin list. [LibreNMS Composer plugin configuration](https://docs.librenms.org/Support/Environment-Variables/#composer-packages)

### Upgrading and Composer troubleshooting

Run all `./lnms` and `composer` commands as the `librenms` user (never with `sudo` / `root`).

If upgrading fails with `found community/librenms-akvorado[dev-main] but it does not match the constraint`, Composer is still pointed at a local `path` repository (from an earlier local checkout) or a stale cache instead of the GitHub `vcs` repository. Check `~/.config/composer/config.json`, switch the global repository to GitHub VCS, clear Composer's cache, and re-run the upgrade:

~~~sh
composer config --global repositories.akvorado-flow vcs https://github.com/paulierco/librenms-akvorado.git
composer clear-cache
./lnms plugin:add community/librenms-akvorado 0.40.0 && php artisan config:clear && php artisan view:clear && php artisan route:clear
~~~

Enable **akvorado-flow** in the LibreNMS plugin settings (**Overview → Plugins → Plugin Admin**). You can configure all plugin options directly in the web UI under **Overview → Plugins → Akvorado — Settings** (admin-only, takes effect immediately and overrides `.env`), or via LibreNMS `.env`:

~~~dotenv
AKVORADO_FLOW_URL=https://akvorado.example.net
AKVORADO_FLOW_EXPORTER_MAP='{"123":"192.0.2.10","switch.example.net":"192.0.2.20"}'
~~~

| Variable | Default | Purpose |
| --- | --- | --- |
| AKVORADO_FLOW_TOKEN | Empty | Optional bearer token for access to the configured Console endpoint |
| AKVORADO_FLOW_AUTO_MATCH_IP | false | Try the LibreNMS management IP when there is no explicit mapping |
| AKVORADO_FLOW_DEVICE_TAB | true | Register the Akvorado device tab |
| AKVORADO_FLOW_OVERVIEW_PANEL | false | Render the optional inline device overview panel |
| AKVORADO_FLOW_SHOW_LINK | false | Show the direct Console link |
| AKVORADO_FLOW_INVENTORY_ENABLED | true | Enable exporter inventory |
| AKVORADO_FLOW_INVENTORY_PROBE_MINUTES | 60 | Window used to look for recent exporter activity in inventory |
| AKVORADO_FLOW_METADATA_BRIDGE | false | Enable the authenticated interface metadata endpoint |
| AKVORADO_FLOW_METADATA_BRIDGE_PAGE_SIZE | 2000 | Maximum available metadata rows per page |
| AKVORADO_FLOW_TIMEOUT_SECONDS | 7 | Per-request timeout in seconds for Console API queries (clamped 1–60) |
| AKVORADO_FLOW_CACHE_SECONDS | 60 | Cache duration in seconds for successful Console queries (clamped 0–3600) |
| AKVORADO_FLOW_PTR_LOOKUP | false | Opt-in bounded & cached reverse DNS (`PTR`) hostname badges for non-LibreNMS IPs |
| AKVORADO_FLOW_PTR_CACHE_SECONDS | 3600 | Cache TTL in seconds for PTR lookups (clamped 60–86400) |
| AKVORADO_FLOW_PTR_MAX_PER_REQUEST | 20 | Maximum uncached PTR lookups per page load (clamped 1–50; 1.5s wall-clock cap) |
| AKVORADO_FLOW_ADVANCED_FILTER | false | Opt-in raw Akvorado filter expression box with live server-side `/filter/validate` and `/filter/complete` (always scoped to the authorized exporter) |
| AKVORADO_FLOW_OT_SECURITY_ENABLED | false (auto-on on upgrade if `ot_zones` is configured) | Opt-in experimental OT Security page and `/api/v1/akvorado/ot-security` endpoint |
| AKVORADO_FLOW_FIREWALL_READINESS_ENABLED | false | Opt-in experimental Firewall Readiness page and CSV export |
| AKVORADO_FLOW_CUSTOM_PORT_NAMES | Empty | Custom display-only port service names (`UDP/51835=WireGuard`, `8443=UniFi`, one per line; blank lines and `#` comments preserved) |
| AKVORADO_FLOW_COMMUNITY_PORT_NAMES | false | Opt-in bundled Wikipedia community port names (CC BY-SA 4.0, loaded offline with zero external requests) |
| AKVORADO_FLOW_EXPORTER_RECORD_MODES | `{}` | Manual per-exporter JSON map (`{"device_id":"all"|"leaving"|"entering"}`) choosing which sFlow/NetFlow records to count; manual entries always override automatic detection |
| AKVORADO_FLOW_AUTO_DETECT_DOUBLE_COUNTING | false | Opt-in fleet-wide automatic double-counting detection scheduled hourly via LibreNMS's own Laravel scheduler (default OFF; no scheduled queries when off) |
| AKVORADO_FLOW_AUTO_DETECT_LIMIT_PER_RUN | 100 | Maximum number of exporters running detailed SNMP vs. Akvorado checks per hourly run (clamped 1–500, oldest first) |
| AKVORADO_FLOW_MCP_ENABLED | false | Opt-in built-in read-only MCP server at `POST /api/v1/akvorado/mcp` (requires `laravel/mcp ^1.2.1`; returns HTTP 404 when off) |
| AKVORADO_FLOW_LEGACY_FLAT_MENUS | false | Restore the legacy 10 flat **Plugins** menu entries instead of the single consolidated **Akvorado** menu + shared sub-navigation bar |
| AKVORADO_FLOW_ALLOW_HTTP | false | Permit plain HTTP for a trusted lab Console |

If LibreNMS uses cached configuration, rebuild or clear the configuration cache after editing .env. Visit a device’s **Akvorado** tab and open **Flow diagnostics** to check the mapping and query.

## Automatic double-counting detection

Switches that emit both an entering sFlow record (`InIfName != ""`) and a leaving record (`InIfName = ""`) for the same switched packet can double-count traffic totals. In **v0.40.0**, administrators can enable **Detect double counting automatically** in **Overview → Plugins → Akvorado — Settings** (off by default):

- **No extra cron entry:** the plugin registers `akvorado:detect-double-counting` directly with LibreNMS's own Laravel scheduler (`artisan schedule:run`), protected by a cross-poller lock (`AutoDetectionLock`).
- **Safe by design:** runs an hourly quick scan in groups bounded by Akvorado's `dimensions-limit` (at most 2 concurrent queries with pacing and early stop on errors/slowness), never treats failed or truncated answers as zero, reuses `DoubleCountingCheckService` (with a 24-hour quiet-switch fallback requiring `>= 1,000` flow records and unanimous `>= 20`-switch same-model fallback for ultra-quiet switches), requires **two detailed checks at least 1 hour apart** before applying any change, immediately reverts to `All records` (with a 24-hour cooldown) if a switch stops sending its chosen record type, writes a LibreNMS Eventlog entry for each change, and never overrides any manual per-exporter setting (including `All records` chosen by hand).
- **Preview first (even while off):**
  ~~~sh
  php /opt/librenms/artisan akvorado:detect-double-counting --dry-run
  php /opt/librenms/artisan akvorado:detect-double-counting --dry-run --device=42
  php /opt/librenms/artisan akvorado:detect-double-counting --limit=50
  ~~~
- **Admin overview:** visit **Overview → Plugins → Akvorado → Double Counting** (`/plugin/akvorado/double-counting`, administrators only; zero live Akvorado queries) for summary counts, server-side search/filters/pagination, last-run scheduler health, and bulk actions across selected or filtered devices.

## Share an investigation

Use **Copy incident link** on the Akvorado tab to share the time window shown on the page, including when the time range was originally a rolling preset. The link keeps the selected port, filters, and view and follows the same LibreNMS permissions and configurable retention-aware lookback (`retention_days`, default 8 days, up to 365 days) as graph zoom.

Enable AKVORADO_FLOW_SHOW_LINK to open the scoped window directly in Akvorado Visualize. The configured Console URL must be reachable by the user's browser. The scoped link uses Akvorado's v1 visualization URL format, verified with v2026.10.1.

## Use custom time ranges and saved views

Open **Custom time range** on a device’s Akvorado tab and enter the start and end in UTC. The range can be 5 minutes up to the configured `max_range_days` (default 7 days, configurable up to 90 days) and must start within the configured `retention_days` (default 8 days, configurable up to 365 days).

Open **Saved views** and name the current investigation. A saved view keeps the selected port, filters, active section and rolling lookback. Select **Keep fixed UTC dates** to retain the current exact window. When a saved fixed window falls outside the configured retention window, the plugin halts before querying Akvorado and displays an explicit **Historical investigation expired** panel with a one-click option to reopen using the saved rolling lookback. Views are private to your LibreNMS account and device.

Saved views use LibreNMS’s existing user preferences table. Complete the normal LibreNMS database migrations so the preference value can hold the saved settings.

## Export incident data as CSV

Download the CSV beside a conversations table, previous-period comparison, communications map, or port comparison. The file records the fixed UTC window, selected scope, numeric rate units, and any ranking limits. Map exports keep the selected path filter. Port comparisons include matched averages and time buckets, with blank cells for unavailable readings. An empty result contains the investigation context and a \`no_rows\` status.

## Find recurring traffic with the heatmap

Open **Traffic heatmap** in a device’s Akvorado tab. Each row is a UTC date and each cell shows the average sampled L3 bitrate for a complete hour. Choose a device-wide or selected-port scope, or narrow a port to ingress or egress. Presets range from 24 hours up to the configured `heatmap_max_days` (default 28 days, configurable up to 180 days). Custom ranges and saved views also work with the heatmap.

Hover over a cell to see its average and peak collector bucket. Select an active hour within the last eight days to open its traffic investigation. The grid distinguishes unavailable measurements from periods with no sampled traffic. Sample availability depends on Akvorado’s retained data.

## Compare historical SNMP and flow traffic

Select a port on the Akvorado device tab and open **Historical overlay**. Separate ingress and egress charts compare the latest selected window using the same time intervals in bits per second. The view reads LibreNMS RRD history and compares it with Akvorado L2 estimates for the selected port’s full traffic. Akvorado’s zero values are estimates with no matching sampled traffic. Missing readings and partially covered intervals remain gaps. Expand the values table to inspect a bucket.

## Compare two ports

Open **Compare ports** from the device’s Akvorado tab. Pick two ports on the device and use the current fixed window or a rolling lookback. The ingress and egress charts put the two ports’ SNMP rates and sampled Akvorado L2 estimates on one time grid. Average rates and traffic shares for each source use only the buckets with readings from both ports.

## Check port visibility

Open **Port visibility** from the device’s Akvorado tab to see all ports on one page. The table shows the latest LibreNMS SNMP rates and whether Akvorado reported each exact interface name in ingress and egress during the displayed window. Select a port name to investigate it over the same window.

A **Not observed** result can reflect quiet traffic, sampling, or a missing interface name. **Unavailable** indicates that the response did not establish visibility for that direction. Ambiguous interface names are indicated separately.

## Investigate from a port alert

Within the fault loop of a LibreNMS alert template, include the investigation link for each affected port:

~~~blade
@includeIf('akvorado-flow::alerts.port-investigation', ['alert' => $alert, 'fault' => $value, 'html' => true])
~~~

Use false for a plain-text template. The link uses the configured LibreNMS base URL and the existing device and port permissions. It opens the Akvorado tab 15 minutes before the alert through 15 minutes after it, ending at the current time for a recent alert. The previous-period comparison opens automatically. The alert must include a port ID, and the window must fit within the existing fixed-window lookback.

## Investigate subnets, VLANs and MAC addresses

Enter an IPv4 or IPv6 CIDR in **Source IP or CIDR**, **Destination IP or CIDR**, or **Host IP or CIDR**. The host field matches either endpoint. Choose a **Top by** option and open **Top talkers** to see the ranking.

Reported prefix grouping uses the prefixes recorded by Akvorado. Click a specific prefix to filter source or destination addresses within that CIDR. VLAN and MAC filters and rankings appear when the running Console advertises the corresponding fields. Those rankings require flow records with the fields populated. See [Akvorado schema configuration](https://github.com/akvorado/akvorado/blob/main/console/data/docs/50-configuration.md#schema).

## Use with AI apps (MCP)

The plugin includes an optional, read-only Model Context Protocol (MCP) server at `POST /api/v1/akvorado/mcp` powered by `laravel/mcp` (`^1.2.1`). It supports both the stateless `2026-07-28` protocol and legacy `initialize`-based clients (`2025-11-25`, `2025-06-18`). It uses the same shared analytics service, record modes, LAG names, custom port names, and LibreNMS device/port permissions as the web UI and REST API v1.

### Setup

1. Open **Overview → Plugins → Akvorado — Settings**, scroll to **AI access (MCP)**, enable **Enable built-in read-only MCP server** (or set `AKVORADO_FLOW_MCP_ENABLED=true` in `.env`), and save.
2. Create a dedicated LibreNMS user with only the device and port permissions the AI needs, and generate a LibreNMS API token for that user (remember that the same token also grants access to the LibreNMS API).
3. Configure your MCP client using the endpoint URL and `Authorization: Bearer YOUR_TOKEN` header (tokens in URL query strings are rejected with HTTP 401; rate limit is 30 requests/minute per user):

- **Antigravity:**
  ~~~sh
  agy mcp add --type http -H "Authorization: Bearer YOUR_TOKEN" librenms-akvorado https://librenms.example.net/api/v1/akvorado/mcp
  ~~~
- **Claude Code:**
  ~~~sh
  claude mcp add --transport http librenms-akvorado https://librenms.example.net/api/v1/akvorado/mcp --header "Authorization: Bearer YOUR_TOKEN"
  ~~~

### Available read-only tools

| Tool | Purpose |
| --- | --- |
| `find_devices_and_ports` | Search authorized devices and ports (with `device_id`, `port_id`, `ifName`, `ifAlias`, LAG status, and known LAG members). No Akvorado query. |
| `get_exporter_health` | Check Akvorado collector health and which switches are sending flows, degraded, silent, idle, or down. |
| `get_traffic` | Device or port average, peak, and P95 traffic (In and Out), top service ports, and optional previous-period comparison. |
| `get_top_talkers` | Network-wide or location/group-scoped top talkers, exporters, destination ports, and conversations. |
| `get_conversations` | Who talks to whom on a device or port with LibreNMS names, switch ports / LAG labels, and resolved service names. |
| `investigate_ip` | Investigate an IPv4, IPv6, CIDR prefix, or MAC across authorized switches with LibreNMS ARP/FDB context. |
| `analyze_traffic_spike` | 7-point spike investigation dossier for a specific port (contributors, change attribution, protocol shifts, SNMP errors/discards). |
| `get_traffic_anomalies` | Hour-of-day Median/MAD/P95 volume anomalies plus newly observed conversations, unexpected ports, countries, and ASNs. |

### Example questions

- *"Find the uplink ports on `sw-core-01.example.net` and check whether `eth1/1` spiked in the last hour compared to the hour before."*
- *"Which switches are currently degraded or missing flows in Akvorado, and do any of them have high unknown-ingress traffic?"*
- *"Investigate `198.51.100.42` over the last 6 hours — which switches saw it, what services did it use, and did any new peers appear?"*

### Switching off

Uncheck **Enable built-in read-only MCP server** in **Overview → Plugins → Akvorado — Settings** and click **Save settings** (or set `AKVORADO_FLOW_MCP_ENABLED=false`). The setting is checked fresh on every request, so `GET`, `POST`, and `DELETE` on `/api/v1/akvorado/mcp` return HTTP `404` immediately — even with cached routes.

## Understand the results

- The conversation recheck distinguishes a pair observed below the ranking cutoff, a successful query with no sampled traffic for that pair, and an unavailable recheck. Sampling and collector coverage affect all presence results.
- Akvorado reports sampled flow observations. An interface name can be empty because the exporter omitted the interface index or because enrichment could not resolve it. The diagnostic shares use all observed exporter traffic in the selected window. The map’s shares use the ranked paths displayed in that view.
- **Flow diagnostics** charts unknown ingress and egress shares in complete buckets. The values table includes each bucket’s observed L3 rate. A gap means no observed L3 traffic or an unavailable comparison.
- A flow can be sampled at multiple points. SNMP counters and flow estimates use different observation and aggregation methods. A coverage percentage is an estimate and may differ from the interface’s polled counters.
- Link-aggregate member links depend on the relationships LibreNMS has discovered in its port stack. Aggregate traffic may be attributed to physical members or to the logical interface by the exporter.
- The exporter inventory shows both known exporters and addresses observed in a recent, bounded query. A missing address in that result can have several causes, including quiet traffic in the selected window.

See the [architecture notes](ARCHITECTURE.md) for how the plugin queries Akvorado and exposes metadata. Consult [Akvorado’s exporter setup](https://demo.akvorado.net/docs/exporters) for collector configuration.

## Run tests

From this repository:

~~~sh
for suite in tests/*.php; do
    case "$suite" in *diagnose-port.php) continue ;; esac
    php -d zend.assertions=1 -d assert.exception=1 "$suite" || exit 1
done
node tests/sankey-render.js
node tests/incident-sharing.js
node tests/historical-overlay-render.js
~~~

Set LIBRENMS_ROOT to run view tests against an installed LibreNMS environment. Set AKVORADO_TEST_DEVICE_ID to render the investigation view with a device that has flows. A read-only selected-port diagnostic is available separately:

~~~sh
php tests/diagnose-port.php 192.0.2.10 '1/1/1' 60
~~~

### Run real Akvorado + LibreNMS end-to-end tests

On any Linux/macOS machine with Docker (Docker Compose v2) and Python 3 (and a full git clone containing tag `v0.37.0` for the upgrade check):

~~~sh
bash tests/e2e/run.sh
~~~

The script generates random test passwords, starts a real Akvorado stack (`orchestrator`, `inlet`, `outlet`, `console`, Kafka, ClickHouse, Valkey) and a real LibreNMS stack (LibreNMS, MariaDB, Redis) bound strictly to `127.0.0.1`, sends deterministic sFlow v5 packets for RFC 5737 test switches (`S1`, `S2`, `S3`), installs `v0.37.0` and upgrades to the working tree via `./lnms plugin:add`, runs all real-HTTP page/REST/MCP/isolation/outage checks, prints the A6 speed report (including `find_devices_and_ports` on 200 devices / 10,000 ports), saves sanitized logs on failure, and removes all containers and volumes on exit.

Override image versions with environment variables if testing another release matrix:

~~~sh
E2E_LIBRENMS_TAG=26.12.0 \
E2E_AKVORADO_IMAGE=ghcr.io/akvorado/akvorado:2.0.0 \
E2E_KAFKA_TAG=4.1.0 \
E2E_VALKEY_TAG=7.2.17 \
E2E_CLICKHOUSE_TAG=25.8.33 \
bash tests/e2e/run.sh
~~~

## License

The plugin source code is licensed under [MIT](LICENSE).

The optional bundled community port name dataset ([`resources/data/community-ports.json`](resources/data/community-ports.json), off by default) is derived from Wikipedia’s [List of TCP and UDP port numbers](https://en.wikipedia.org/wiki/List_of_TCP_and_UDP_port_numbers) and is licensed under [CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/) — see [`resources/data/NOTICE-community-ports.md`](resources/data/NOTICE-community-ports.md) for the exact revision and attribution details.
