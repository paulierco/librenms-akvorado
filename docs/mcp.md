# Use with AI apps (MCP)

The plugin includes an optional, read-only Model Context Protocol (MCP) server at `POST /api/v1/akvorado/mcp` powered by `laravel/mcp` (`^1.2.1`). It supports both the stateless `2026-07-28` protocol and legacy `initialize`-based clients (`2025-11-25`, `2025-06-18`). It uses the same shared analytics service, record modes, LAG names, custom port names, and LibreNMS device/port permissions as the web UI and REST API v1.

## Setup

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

## Available read-only tools

| Tool | Purpose |
| --- | --- |
| `find_devices_and_ports` | Search authorized devices and ports (with `device_id`, `port_id`, `ifName`, `ifAlias`, LAG status, and known LAG members). No Akvorado query. |
| `get_exporter_health` | Check Akvorado collector health and which switches are sending flows, degraded, silent, idle, or down. |
| `get_traffic` | Device or port average, peak, and P95 traffic (In and Out), top service ports, and optional previous-period comparison. |
| `get_top_talkers` | Network-wide or location/group-scoped top talkers, exporters, destination ports, and conversations. |
| `get_conversations` | Who talks to whom on a device or port with LibreNMS names, switch ports / LAG labels, and resolved service names. |
| `investigate_ip` | Investigate an IPv4, IPv6, CIDR prefix, or MAC across authorized switches with LibreNMS ARP/FDB context. Includes `internal_avg_*` (0.0 for non-CIDR targets) so `outbound_avg + inbound_avg - internal_avg` reconciles with `estimated_total_bytes`. |
| `analyze_traffic_spike` | 7-point spike investigation dossier for a specific port (contributors, change attribution, protocol shifts, SNMP errors/discards). |
| `get_traffic_anomalies` | Hour-of-day Median/MAD/P95 volume anomalies plus newly observed conversations, unexpected ports, countries, and ASNs. |

## Example questions

- *"Find the uplink ports on `sw-core-01.example.net` and check whether `eth1/1` spiked in the last hour compared to the hour before."*
- *"Which switches are currently degraded or missing flows in Akvorado, and do any of them have high unknown-ingress traffic?"*
- *"Investigate `198.51.100.42` over the last 6 hours — which switches saw it, what services did it use, and did any new peers appear?"*

## Switching off

Uncheck **Enable built-in read-only MCP server** in **Overview → Plugins → Akvorado — Settings** and click **Save settings** (or set `AKVORADO_FLOW_MCP_ENABLED=false`). The setting is checked fresh on every request, so `GET`, `POST`, and `DELETE` on `/api/v1/akvorado/mcp` return HTTP `404` immediately — even with cached routes.
