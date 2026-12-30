# User guide

How to use the main views. For setup, see the [README](../README.md); for all settings, see [Configuration](configuration.md).

- [Share an investigation](#share-an-investigation)
- [Use custom time ranges and saved views](#use-custom-time-ranges-and-saved-views)
- [Export incident data as CSV](#export-incident-data-as-csv)
- [Find recurring traffic with the heatmap](#find-recurring-traffic-with-the-heatmap)
- [Compare historical SNMP and flow traffic](#compare-historical-snmp-and-flow-traffic)
- [Compare two ports](#compare-two-ports)
- [Check port visibility](#check-port-visibility)
- [Investigate from a port alert](#investigate-from-a-port-alert)
- [Investigate subnets, VLANs and MAC addresses](#investigate-subnets-vlans-and-mac-addresses)
- [Understand the results](#understand-the-results)

## Share an investigation

Use **Copy incident link** on the Akvorado tab to share the time window shown on the page, including when the time range was originally a rolling preset. The link keeps the selected port, filters, and view and follows the same LibreNMS permissions and configurable retention-aware lookback (`retention_days`, default 8 days, up to 365 days) as graph zoom.

Enable AKVORADO_FLOW_SHOW_LINK to open the scoped window directly in Akvorado Visualize. The configured Console URL must be reachable by the user's browser. The scoped link uses Akvorado's v1 visualization URL format, verified with v2026.10.1.

## Use custom time ranges and saved views

Open **Custom time range** on a device’s Akvorado tab and enter the start and end in UTC. The range can be 5 minutes up to the configured `max_range_days` (default 7 days, configurable up to 90 days) and must start within the configured `retention_days` (default 8 days, configurable up to 365 days).

Open **Saved views** and name the current investigation. A saved view keeps the selected port, filters, active section and rolling lookback. Select **Keep fixed UTC dates** to retain the current exact window. When a saved fixed window falls outside the configured retention window, the plugin halts before querying Akvorado and displays an explicit **Historical investigation expired** panel with a one-click option to reopen using the saved rolling lookback. Views are private to your LibreNMS account and device.

Saved views use LibreNMS’s existing user preferences table. Complete the normal LibreNMS database migrations so the preference value can hold the saved settings.

## Export incident data as CSV

Download the CSV beside a conversations table, previous-period comparison, communications map, or port comparison. The file records the fixed UTC window, selected scope, numeric rate units, and any ranking limits. Map exports keep the selected path filter. Port comparisons include matched averages and time buckets, with blank cells for unavailable readings. An empty result contains the investigation context and a `no_rows` status.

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

## Understand the results

- The conversation recheck distinguishes a pair observed below the ranking cutoff, a successful query with no sampled traffic for that pair, and an unavailable recheck. Sampling and collector coverage affect all presence results.
- Akvorado reports sampled flow observations. An interface name can be empty because the exporter omitted the interface index or because enrichment could not resolve it. The diagnostic shares use all observed exporter traffic in the selected window. The map’s shares use the ranked paths displayed in that view.
- **Flow diagnostics** charts unknown ingress and egress shares in complete buckets. The values table includes each bucket’s observed L3 rate. A gap means no observed L3 traffic or an unavailable comparison.
- A flow can be sampled at multiple points. SNMP counters and flow estimates use different observation and aggregation methods. A coverage percentage is an estimate and may differ from the interface’s polled counters.
- Link-aggregate member links depend on the relationships LibreNMS has discovered in its port stack. Aggregate traffic may be attributed to physical members or to the logical interface by the exporter.
- The exporter inventory shows both known exporters and addresses observed in a recent, bounded query. A missing address in that result can have several causes, including quiet traffic in the selected window.

See the [architecture notes](../ARCHITECTURE.md) for how the plugin queries Akvorado and exposes metadata. Consult [Akvorado’s exporter setup](https://demo.akvorado.net/docs/exporters) for collector configuration.
