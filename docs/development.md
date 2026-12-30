# Development and tests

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

## Run real Akvorado + LibreNMS end-to-end tests

On any Linux/macOS machine with Docker (Docker Compose v2) and Python 3 (and a full git clone containing tag `v0.39.1` for the upgrade check):

~~~sh
bash tests/e2e/run.sh
~~~

The script generates random test passwords, starts a real Akvorado stack (`orchestrator`, `inlet`, `outlet`, `console`, Kafka, ClickHouse, Valkey) and a real LibreNMS stack (LibreNMS, MariaDB, Redis) bound strictly to `127.0.0.1`, sends deterministic sFlow v5 packets for RFC 5737 test switches (`S1`, `S2`, `S3`), installs `v0.39.1` and upgrades to the working tree via `./lnms plugin:add`, runs all real-HTTP page/REST/MCP/isolation/outage checks, tests automatic detection with 120 switches, prints a speed report (including `find_devices_and_ports` on 200 devices / 10,000 ports), saves sanitized logs on failure, and removes all containers and volumes on exit.

Override image versions with environment variables if testing another release matrix:

~~~sh
E2E_LIBRENMS_TAG=26.12.0 \
E2E_AKVORADO_IMAGE=ghcr.io/akvorado/akvorado:2.0.0 \
E2E_KAFKA_TAG=4.1.0 \
E2E_VALKEY_TAG=7.2.17 \
E2E_CLICKHOUSE_TAG=25.8.33 \
bash tests/e2e/run.sh
~~~
