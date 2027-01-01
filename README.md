# Akvorado for LibreNMS

[![Tests](https://github.com/paulierco/librenms-akvorado/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/paulierco/librenms-akvorado/actions/workflows/tests.yml)
[![Release](https://img.shields.io/github/v/release/paulierco/librenms-akvorado)](https://github.com/paulierco/librenms-akvorado/releases)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

LibreNMS shows **how much** traffic a port carries. [Akvorado](https://github.com/akvorado/akvorado) knows **who** is using it. This plugin brings the two together: open a device or a port in LibreNMS and see the conversations, hosts and services behind the graph.

![Akvorado tab on a LibreNMS device](docs/screenshots/traffic.png)

## What you can do with it

- **Find out who fills a port.** Top talkers, conversations and services for a device, a port or a LAG, with LibreNMS device names and switch ports.
- **Look up one address.** Enter an IP, subnet or MAC address and see its device, site, traffic and peers across all switches.
- **Look back.** Pick a time range, compare it with the previous period, and share a link that keeps the exact time.
- **Check your flow data.** See which switches stopped sending flows, compare flows with SNMP, and detect switches that report the same traffic twice.
- **Use the data elsewhere.** CSV export, a read-only REST API and an optional read-only [MCP server](docs/mcp.md) for AI apps.

Every page follows the LibreNMS device and port permissions of the user. The plugin only reads from Akvorado. → [All features](docs/features.md)

## Screenshots

The screenshots use an invented network with documentation addresses.

| Network-wide top talkers | IP Investigator |
| --- | --- |
| [![Top talkers](docs/screenshots/top-talkers.png)](docs/screenshots/top-talkers.png) | [![IP Investigator](docs/screenshots/ip-investigator.png)](docs/screenshots/ip-investigator.png) |
| **Communications map** | **SNMP and flow data on one graph** |
| [![Communications map](docs/screenshots/communications-map.png)](docs/screenshots/communications-map.png) | [![SNMP and flow overlay](docs/screenshots/snmp-overlay.png)](docs/screenshots/snmp-overlay.png) |
| **Exporter health** | **Traffic heatmap** |
| [![Exporter health](docs/screenshots/exporter-health.png)](docs/screenshots/exporter-health.png) | [![Traffic heatmap](docs/screenshots/heatmap.png)](docs/screenshots/heatmap.png) |

## Requirements

| | Tested versions | Notes |
| --- | --- | --- |
| **LibreNMS** | 26.12.0 to 26.12.2 | PHP 8.4 or later, as LibreNMS itself requires |
| **Akvorado** | 2.0.0 to 2026.12.0 | The LibreNMS web server must reach the Akvorado console |

Each change is tested against the oldest and newest of these versions, with real LibreNMS, real Akvorado and sFlow packets with known traffic. → [How it is tested](docs/development.md)

## Install

Run these commands in the LibreNMS directory as the `librenms` user, not as root:

~~~sh
./lnms plugin:add paulierco/librenms-akvorado 0.41.0 && php artisan config:clear && php artisan view:clear && php artisan route:clear
~~~

Already installed under the old `community/librenms-akvorado` name? Follow the [upgrade guide](docs/upgrade-from-community-name.md) to move without losing your settings.

Then, in LibreNMS:

1. Open **Overview → Plugins → Plugin Admin** and enable **akvorado-flow**.
2. Open **Overview → Plugins → Akvorado — Settings**, enter the address of your Akvorado console, save, and select **Test saved connection**. If the address starts with `http://`, as in Akvorado's quick start (`http://<server>:8081`), also select **Allow plain HTTP (lab only)** before you save. Use HTTPS for anything other than a test system.
3. Tell the plugin which device is which exporter. The simplest way is **Auto-match LibreNMS management IP** in the same settings. If a switch sends flows from another address, add it to the exporter map.
4. Open a device and select the **Akvorado** tab. If it shows no traffic, **Diagnostics → Flow diagnostics** helps to find out why.

To upgrade, run the same command with the new version number.

<details>
<summary>Server cannot reach Packagist, or Composer asks for a GitHub token / says <code>it does not match the constraint</code></summary>

If your LibreNMS server cannot reach Packagist, install directly from GitHub using the `git` repository type (do not use `vcs`, which can hit GitHub's anonymous API limit):

~~~sh
./scripts/composer_wrapper.php config --global repositories.akvorado-flow git https://github.com/paulierco/librenms-akvorado.git
./lnms plugin:add paulierco/librenms-akvorado 0.41.0 && php artisan config:clear && php artisan view:clear && php artisan route:clear
~~~

If Composer asks for a GitHub token or says `it does not match the constraint`, it is still using an older repository entry. Press `Ctrl + C`, clear the cache and run the commands above again. You don't need a token:

~~~sh
./scripts/composer_wrapper.php clear-cache
~~~

If it still does not work, check the `akvorado-flow` entry in `~/.config/composer/config.json`. Its type must be `git`.

These commands use the Composer that comes with LibreNMS, so you don't need to install Composer yourself.

</details>

## Good to know

**Flow data is an estimate.** Most switches sample packets, so quiet ports can show little or nothing, and the numbers differ slightly from SNMP.

**Some switches report traffic twice**, once when it enters and once when it leaves. Totals are then up to twice too high. **Flow diagnostics → Check for double counting** compares the flows with SNMP and recommends the right setting:

![Double-counting check](docs/screenshots/double-counting-check.png)

With many switches, the plugin can check them all and choose the setting by itself. This is off by default. → [Double counting](docs/double-counting.md)

**The same traffic can appear on several switches.** On network-wide pages, a conversation that crosses three switches is counted on each of them.

**LAGs** come only from what LibreNMS discovered (`ports_stack`). The plugin never guesses them from port names. → [Tested vendors](docs/vendors.md)

## Documentation

- [User guide](docs/user-guide.md)
- [Upgrade from `community/librenms-akvorado`](docs/upgrade-from-community-name.md)
- [Configuration](docs/configuration.md)
- [Double counting](docs/double-counting.md)
- [All features](docs/features.md)
- [MCP server for AI apps](docs/mcp.md)
- [REST API (OpenAPI)](docs/openapi-v1.yaml)
- [Architecture](ARCHITECTURE.md)
- [Development and tests](docs/development.md)
- [Changelog](CHANGELOG.md)

## Help and feedback

Please [open an issue](https://github.com/paulierco/librenms-akvorado/issues) for bugs and ideas. Reports from switches we have not tested yet are especially useful. For security problems, see [SECURITY.md](SECURITY.md).

This is a community project. It is not part of LibreNMS or Akvorado.

## License

[MIT](LICENSE). The optional list of community port names comes from Wikipedia and is licensed under [CC BY-SA 4.0](resources/data/NOTICE-community-ports.md).
