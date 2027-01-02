# Configuration

Change settings in the web interface under **Overview → Plugins → Akvorado — Settings** (administrators only). They take effect immediately and override `.env`. The same options are available as `.env` variables:

| Variable | Default | Purpose |
| --- | --- | --- |
| AKVORADO_FLOW_URL | Empty | Address of the Akvorado console, for example `https://akvorado.example.net` |
| AKVORADO_FLOW_EXPORTER_MAP | `{}` | Which device sends flows from which address: `{"123":"192.0.2.10","switch.example.net":"192.0.2.20"}` (LibreNMS device ID or hostname) |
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
| AKVORADO_FLOW_EXPORTER_RECORD_MODES | `{}` | Which flow records to count, set by hand per device ID: `{"42":"leaving","43":"all"}`. Allowed values are `all`, `leaving` and `entering`. A device that is not listed is automatic. See [Double counting](double-counting.md). |
| AKVORADO_FLOW_AUTO_DETECT_DOUBLE_COUNTING | false | Check all switches for double counting every hour and choose the setting automatically |
| AKVORADO_FLOW_AUTO_DETECT_LIMIT_PER_RUN | 100 | How many switches get a detailed check per hour (1–500) |
| AKVORADO_FLOW_MCP_ENABLED | false | Opt-in built-in read-only MCP server at `POST /api/v1/akvorado/mcp` (requires `laravel/mcp ^1.2.1`; returns HTTP 404 when off) |
| AKVORADO_FLOW_LEGACY_FLAT_MENUS | false | Restore the legacy 10 flat **Plugins** menu entries instead of the single consolidated **Akvorado** menu + shared sub-navigation bar |
| AKVORADO_FLOW_PORT_PAGE_LAYOUT | `classic` | Default port and switch page layout: `classic`, `option_a` (Summary dashboard), or `option_b` (Port sidebar + stacked hosts). Admins can preview any layout with `?layout=...`. |
| AKVORADO_FLOW_RETENTION_DAYS | 8 | How many days back investigations may start (1–365). Set it to what Akvorado really keeps. |
| AKVORADO_FLOW_MAX_RANGE_DAYS | 7 | Longest custom time range in days (1–90) |
| AKVORADO_FLOW_HEATMAP_MAX_DAYS | 28 | Longest traffic heatmap in days (7–180) |
| AKVORADO_FLOW_OT_ZONES | `{}` | Zones for the experimental OT Security page: `{"OT":["198.51.100.0/24"],"IT":["203.0.113.0/24"]}` |
| AKVORADO_FLOW_OT_APPROVED_MATRIX | `{}` | Which zones may talk to each other (JSON) |
| AKVORADO_FLOW_SITE_SCHEDULES | `{}` | Working hours, holidays and maintenance windows per LibreNMS location, used by the anomaly baselines (JSON) |
| AKVORADO_FLOW_ALLOW_HTTP | false | Allow a console address that starts with `http://`. Without it, such an address can't be saved. Only for test systems |

If LibreNMS uses a cached configuration, clear it after editing `.env`: `php artisan config:clear`.
