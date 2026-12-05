# LibreNMS Akvorado

A LibreNMS plugin for investigating flow telemetry collected by Akvorado. Its telemetry queries are read-only. Open a device’s **Akvorado** tab to see traffic, find conversations and top talkers, and compare what the collector observed with LibreNMS interface data.

## Features

- Device and port traffic charts, top talkers, conversations, quick time-range preset pills (`15m`, `1h`, `6h`, `24h`, `7d`) with `← Prev` / `Next →` window stepping, active filter chips, and collapsible filters for host/source/destination IP or subnet, **exclude** host/port, **hide non-IP (`::`)**, protocol, destination port, ASN, country, VLAN, and MAC—plus inline interface search, one-click peak zoom, UTC/Local time toggle, and opt-in auto-refresh on rolling windows.
- Automatic LibreNMS IP-to-device enrichment (plus opt-in bounded & cached Reverse DNS `PTR` labels) tags matching IPv4 and IPv6 addresses in top talkers, conversations, previous-period comparisons, and Sankey tables with clickable links to authorized LibreNMS devices and ports.
- Auto-discovered `DstAS`, `SrcCountry`, and `DstCountry` rankings and click-to-filter drill-downs when advertised by Akvorado, plus interactive exploded Protocol/Port mix donut slices annotated with well-known service names.
- A **Network-wide Top Talkers** view (`/plugin/akvorado/top-talkers`) and paginated **Exporter inventory** (`/plugin/akvorado/exporters`), both linked directly from LibreNMS's top-bar **Plugins** menu and strictly scoped to the viewer's authorized devices.
- An optional previous-period overlay for the same device, port, and filters. See the largest increases among conversations ranked in both windows and recheck up to eight leading IP pairs from each ranking that did not rank in the other window.
- A communications map with interface, IP, and service views. The interface view can show only known paths or only paths with unknown ingress, with the excluded bitrate share shown alongside the diagram.
- Fixed-time incident links that preserve the investigation filters. An optional link opens Akvorado Visualize with the same time window and flow filter.
- Exporter diagnostics with query status, the latest nonzero flow bucket in the selected window, and historical shares of observed L3 traffic with unknown ingress or egress.
- An all-ports visibility table with each port’s latest SNMP rates and named ingress and egress observations in the selected window.
- Historical overlays compare a selected port’s SNMP rates and Akvorado L2 estimates in shared ingress and egress time buckets.
- Side-by-side port comparison shows two ports’ rates and traffic shares on the same time grid.
- Selected-port SNMP counter history aligned to the investigation window, including traffic, errors, and discards. Flow-to-counter coverage estimates are available for comparable L2 traffic queries.
- A paginated exporter inventory with recent L3 bitrate and busiest-exporter sorting, plus an optional API for supplying LibreNMS interface metadata to Akvorado.

## Screenshots

### Traffic & charts
![Traffic and charts overview](docs/screenshots/traffic-charts.png)

### Communications map (Sankey)
![Communications map Sankey diagram](docs/screenshots/communications-map.png)

### Traffic heatmap
![Hourly traffic heatmap](docs/screenshots/traffic-heatmap.png)

<details>
<summary>More views: Top talkers, Conversations, Port visibility, Flow diagnostics, and Exporter inventory</summary>

#### Top talkers
![Top talkers](docs/screenshots/top-talkers.png)

#### Conversations & conversation explorer
![Conversations](docs/screenshots/conversations.png)

#### Port visibility
![Port visibility](docs/screenshots/port-visibility.png)

#### Flow diagnostics & exporter health history
![Flow diagnostics](docs/screenshots/flow-diagnostics.png)

#### Exporter inventory
![Exporter inventory](docs/screenshots/exporter-inventory.png)

</details>

## Install

Use LibreNMS 26.11 or a compatible release with Composer plugins and the device tab registry. The plugin package requires PHP 8.2 or later. The LibreNMS web server must be able to reach the Akvorado Console API.

From the LibreNMS install directory, as the user that runs LibreNMS updates:

~~~sh
composer config --global repositories.akvorado-flow vcs https://github.com/paulierco/librenms-akvorado.git
./lnms plugin:add community/librenms-akvorado 0.11.0
~~~

The global Composer repository entry lets LibreNMS resolve the package again when it synchronizes plugins. LibreNMS records the package and version constraint in its Composer plugin list. [LibreNMS Composer plugin configuration](https://docs.librenms.org/Support/Environment-Variables/#composer-packages)

### Upgrading and Composer troubleshooting

Run all `./lnms` and `composer` commands as the `librenms` user (never with `sudo` / `root`).

If upgrading fails with `found community/librenms-akvorado[dev-main] but it does not match the constraint`, Composer is still pointed at a local `path` repository (from an earlier local checkout) or a stale cache instead of the GitHub `vcs` repository. Check `~/.config/composer/config.json`, switch the global repository to GitHub VCS, clear Composer's cache, and re-run the upgrade:

~~~sh
composer config --global repositories.akvorado-flow vcs https://github.com/paulierco/librenms-akvorado.git
composer clear-cache
./lnms plugin:add community/librenms-akvorado 0.11.0
php artisan view:clear
php artisan config:clear
~~~

Enable **akvorado-flow** in the LibreNMS plugin settings. Set the Console URL and map devices using the exporter addresses Akvorado receives. Example LibreNMS .env configuration:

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
| AKVORADO_FLOW_ALLOW_HTTP | false | Permit plain HTTP for a trusted lab Console |

If LibreNMS uses cached configuration, rebuild or clear the configuration cache after editing .env. Visit a device’s **Akvorado** tab and open **Flow diagnostics** to check the mapping and query.

## Share an investigation

Use **Copy incident link** on the Akvorado tab to share the time window shown on the page, including when the time range was originally a rolling preset. The link keeps the selected port, filters, and view and follows the same LibreNMS permissions and eight-day fixed-window lookback as graph zoom.

Enable AKVORADO_FLOW_SHOW_LINK to open the scoped window directly in Akvorado Visualize. The configured Console URL must be reachable by the user's browser. The scoped link uses Akvorado's v1 visualization URL format, verified with v2026.10.1.

## Use custom time ranges and saved views

Open **Custom time range** on a device’s Akvorado tab and enter the start and end in UTC. The range can be 5 minutes to 7 days and must start within the last 8 days.

Open **Saved views** and name the current investigation. A saved view keeps the selected port, filters, active section and rolling lookback. Select **Keep fixed UTC dates** to retain the current exact window. When those dates expire, the saved view opens using its saved rolling lookback. Views are private to your LibreNMS account and device.

Saved views use LibreNMS’s existing user preferences table. Complete the normal LibreNMS database migrations so the preference value can hold the saved settings.

## Export incident data as CSV

Download the CSV beside a conversations table, previous-period comparison, communications map, or port comparison. The file records the fixed UTC window, selected scope, numeric rate units, and any ranking limits. Map exports keep the selected path filter. Port comparisons include matched averages and time buckets, with blank cells for unavailable readings. An empty result contains the investigation context and a \`no_rows\` status.

## Find recurring traffic with the heatmap

Open **Traffic heatmap** in a device’s Akvorado tab. Each row is a UTC date and each cell shows the average sampled L3 bitrate for a complete hour. Choose a device-wide or selected-port scope, or narrow a port to ingress or egress. Presets range from 24 hours to 28 days. Custom ranges and saved views also work with the heatmap.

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

## License

[MIT](LICENSE)
