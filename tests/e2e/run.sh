#!/usr/bin/env bash
# Single-command real Akvorado + real LibreNMS end-to-end test runner (v0.40.1).
#
# Usable both on a developer laptop (with Docker + Python 3) and in GitHub Actions.
# Starts the real stack, sends deterministic sFlow v5 packets, tests installation &
# upgrade from v0.39.1, runs steady-traffic ±2% verification, runs 120-exporter
# automatic double-counting E2E checks, runs all A4 real-HTTP checks, records the
# A6 speed report (including MCP find_devices_and_ports on 200 devices / 10,000 ports),
# saves sanitized logs on failure, and removes all containers and volumes at the end.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
COMPOSE_FILE="${SCRIPT_DIR}/docker-compose.yml"
PROJECT_NAME="${E2E_PROJECT:-akv-e2e-$$}"
LOG_DIR="${E2E_LOG_DIR:-${SCRIPT_DIR}/logs}"
WORK_DIR="$(mktemp -d)"

# Pinned default versions (newest tested releases; overridable for oldest matrix & weekly upstream)
export E2E_LIBRENMS_TAG="${E2E_LIBRENMS_TAG:-26.12.2}"
export E2E_AKVORADO_IMAGE="${E2E_AKVORADO_IMAGE:-ghcr.io/akvorado/akvorado:2026.12.0}"
export E2E_KAFKA_TAG="${E2E_KAFKA_TAG:-4.3.2}"
export E2E_VALKEY_TAG="${E2E_VALKEY_TAG:-9.1.5}"
export E2E_CLICKHOUSE_TAG="${E2E_CLICKHOUSE_TAG:-26.8.81}"
export E2E_MARIADB_TAG="${E2E_MARIADB_TAG:-12.3.4}"
export E2E_REDIS_TAG="${E2E_REDIS_TAG:-7.2.17-alpine}"

# Pick the Akvorado config directory matching the pinned Akvorado release schema
# (v2.0.x-v2.4.x expects top-level geoip; v2026.x+ expects outlet.geoip).
if [ -z "${E2E_AKVORADO_CONFIG_DIR:-}" ]; then
  AKV_TAG="${E2E_AKVORADO_IMAGE##*:}"
  case "$AKV_TAG" in
    2.0.*|2.1.*|2.2.*|2.3.*|2.4.*)
      export E2E_AKVORADO_CONFIG_DIR="./akvorado-v2.0"
      ;;
    *)
      export E2E_AKVORADO_CONFIG_DIR="./akvorado"
      ;;
  esac
else
  export E2E_AKVORADO_CONFIG_DIR
fi

export E2E_LIBRENMS_PORT="${E2E_LIBRENMS_PORT:-18000}"
export E2E_AKVORADO_PORT="${E2E_AKVORADO_PORT:-18080}"
export E2E_SFLOW_PORT="${E2E_SFLOW_PORT:-16343}"

# Generate ephemeral test passwords (never hardcoded, never written to logs)
gen_secret() {
  python3 -c 'import secrets; print(secrets.token_hex(16))'
}
export E2E_DB_PASSWORD="$(gen_secret)"
export E2E_DB_ROOT_PASSWORD="$(gen_secret)"
ADMIN_PASSWORD="Adm!$(gen_secret)"
RESTRICTED_PASSWORD="Usr!$(gen_secret)"

LIBRENMS_URL="http://127.0.0.1:${E2E_LIBRENMS_PORT}"
AKVORADO_URL="http://127.0.0.1:${E2E_AKVORADO_PORT}"
STARTED_AT="$(date +%s)"
TEST_FAILED=0

dc() {
  docker compose -f "$COMPOSE_FILE" -p "$PROJECT_NAME" "$@"
}

sanitize_stream() {
  # Strip generated passwords and Bearer/Sanctum tokens before saving logs
  python3 -c '
import os, re, sys
secrets = [v for v in (
    os.environ.get("E2E_DB_PASSWORD", ""),
    os.environ.get("E2E_DB_ROOT_PASSWORD", ""),
    os.environ.get("S_ADMIN_PW", ""),
    os.environ.get("S_USER_PW", ""),
    os.environ.get("S_ADMIN_TOK", ""),
    os.environ.get("S_USER_TOK", ""),
    os.environ.get("S_AKV_TOK", ""),
) if v]
text = sys.stdin.read()
for s in secrets:
    text = text.replace(s, "[REDACTED]")
text = re.sub(r"(?i)(Bearer\s+)[A-Za-z0-9|._-]+", r"\1[REDACTED]", text)
text = re.sub(r"(?i)(password[\"'\''=:\s]+)[^\s\"'\''&]+", r"\1[REDACTED]", text)
sys.stdout.write(text)
'
}

save_sanitized_logs() {
  mkdir -p "$LOG_DIR"
  echo "Saving sanitized container logs to ${LOG_DIR} ..."
  export S_ADMIN_PW="$ADMIN_PASSWORD"
  export S_USER_PW="$RESTRICTED_PASSWORD"
  export S_ADMIN_TOK="${ADMIN_TOKEN:-}"
  export S_USER_TOK="${RESTRICTED_TOKEN:-}"
  export S_AKV_TOK="${TEST_AKV_TOKEN:-}"
  dc ps -a > "${LOG_DIR}/compose-ps.txt" 2>&1 || true
  echo "=== Container status (docker compose ps -a) ==="
  cat "${LOG_DIR}/compose-ps.txt"
  for svc in kafka redis clickhouse akvorado-orchestrator akvorado-inlet akvorado-outlet akvorado-console librenms-db librenms-redis librenms; do
    dc logs --no-color "$svc" 2>&1 | sanitize_stream > "${LOG_DIR}/${svc}.log" || true
  done
  dc exec -T librenms sh -c 'cat /data/logs/librenms.log 2>/dev/null || true' | sanitize_stream > "${LOG_DIR}/librenms-app.log" || true
  dc exec -T clickhouse clickhouse-client --query "SELECT ExporterAddress, InIfName, OutIfName, count(), sum(Bytes * SamplingRate) FROM flows GROUP BY ExporterAddress, InIfName, OutIfName ORDER BY ExporterAddress, InIfName, OutIfName" > "${LOG_DIR}/clickhouse-flows.txt" 2>&1 || true
  echo "=== ClickHouse flows summary ==="
  cat "${LOG_DIR}/clickhouse-flows.txt" || true

  # Print complete sanitized logs of every stopped/exited/unhealthy container directly in job output
  for svc in kafka redis clickhouse akvorado-orchestrator akvorado-inlet akvorado-outlet akvorado-console librenms-db librenms-redis librenms; do
    local cid state health
    cid="$(dc ps -a -q "$svc" 2>/dev/null || true)"
    if [ -z "$cid" ]; then
      continue
    fi
    state="$(docker inspect -f '{{.State.Status}}' "$cid" 2>/dev/null || true)"
    health="$(docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}}' "$cid" 2>/dev/null || true)"
    if [ "$state" != "running" ] || [ "$health" = "unhealthy" ]; then
      echo "=== COMPLETE SANITIZED LOGS FOR STOPPED/UNHEALTHY CONTAINER: ${svc} (state=${state}, health=${health}) ==="
      if [ -s "${LOG_DIR}/${svc}.log" ]; then
        cat "${LOG_DIR}/${svc}.log"
      else
        echo "(no log output)"
      fi
      echo "=== END LOGS: ${svc} ==="
    fi
  done
}

cleanup() {
  local rc=$?
  if [ "$rc" -ne 0 ] || [ "$TEST_FAILED" -ne 0 ]; then
    save_sanitized_logs || true
  fi
  echo "Tearing down E2E stack (${PROJECT_NAME}) ..."
  dc down -v --remove-orphans >/dev/null 2>&1 || true
  rm -rf "$WORK_DIR"
  exit "$rc"
}
trap cleanup EXIT

wait_for_url() {
  local name="$1"
  local url="$2"
  local max_sec="$3"
  local deadline=$(( $(date +%s) + max_sec ))
  while [ "$(date +%s)" -lt "$deadline" ]; do
    if curl -fsS --max-time 3 "$url" >/dev/null 2>&1; then
      echo "READY: ${name} (${url})"
      return 0
    fi
    sleep 3
  done
  echo "TIMEOUT waiting for ${name} at ${url} after ${max_sec}s" >&2
  return 1
}

wait_for_service_healthy() {
  local svc="$1"
  local max_sec="$2"
  local deadline=$(( $(date +%s) + max_sec ))
  while [ "$(date +%s)" -lt "$deadline" ]; do
    local cid state health
    cid="$(dc ps -a -q "$svc" 2>/dev/null || true)"
    if [ -n "$cid" ]; then
      state="$(docker inspect -f '{{.State.Status}}' "$cid" 2>/dev/null || true)"
      health="$(docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}}' "$cid" 2>/dev/null || true)"
      if [ "$state" = "exited" ] || [ "$state" = "dead" ]; then
        echo "ERROR: ${svc} exited unexpectedly (state=${state}, health=${health})" >&2
        return 1
      fi
      if [ "$health" = "healthy" ]; then
        echo "HEALTHY: ${svc}"
        return 0
      fi
    fi
    sleep 3
  done
  echo "TIMEOUT waiting for ${svc} to become healthy after ${max_sec}s" >&2
  return 1
}

echo "=== LibreNMS Akvorado Real E2E Suite ==="
echo "LibreNMS:   librenms/librenms:${E2E_LIBRENMS_TAG}"
echo "Akvorado:   ${E2E_AKVORADO_IMAGE} (config: ${E2E_AKVORADO_CONFIG_DIR})"
echo "Kafka:      apache/kafka:${E2E_KAFKA_TAG}"
echo "Valkey:     valkey/valkey:${E2E_VALKEY_TAG}"
echo "ClickHouse: clickhouse/clickhouse-server:${E2E_CLICKHOUSE_TAG}"
echo "MariaDB:    mariadb:${E2E_MARIADB_TAG}"
echo "Redis:      redis:${E2E_REDIS_TAG}"

# 1. Start the full stack
dc up -d

# 2. Wait for Akvorado pipeline (inlet + outlet + console) to be healthy
wait_for_service_healthy akvorado-orchestrator 180
wait_for_service_healthy akvorado-inlet 180
wait_for_service_healthy akvorado-outlet 180
wait_for_url "Akvorado Console" "${AKVORADO_URL}/api/v0/console/configuration" 180

# 3. Warm up inlet -> Kafka (flows-v5 topic + producer init) -> outlet -> ClickHouse
#    using the 6-sample fleet template (203.0.113.101) before blasting S1-S4, so initial
#    Kafka topic metadata setup cannot drop the first ~40% of the main UDP burst.
python3 "${SCRIPT_DIR}/sflow_sender.py" \
  --host 127.0.0.1 \
  --port "${E2E_SFLOW_PORT}" \
  --mode fleet-template
sleep 3
dc restart akvorado-outlet
wait_for_service_healthy akvorado-outlet 60
python3 "${SCRIPT_DIR}/seed_clickhouse_steady.py" wait-flows \
  --compose-file "$COMPOSE_FILE" \
  --project "$PROJECT_NAME" \
  --exporters "203.0.113.101" \
  --min-rows 6 \
  --timeout 30 \
  --label "pipeline warmup"

# Send deterministic sFlow v5 packets FIRST so flows flush & age past the 120s
# historical bucket boundary while LibreNMS finishes booting and installing the plugin.
MANIFEST_JSON="${WORK_DIR}/sent_manifest.json"
python3 "${SCRIPT_DIR}/sflow_sender.py" \
  --host 127.0.0.1 \
  --port "${E2E_SFLOW_PORT}" \
  --delay-ms 5.0 \
  --manifest "${MANIFEST_JSON}"

# Allow inlet -> Kafka -> outlet to consume all samples, then gracefully restart
# akvorado-outlet so shutdown() flushes the final partial ClickHouse batch immediately,
# and confirm ClickHouse received every sample before proceeding.
EXPECTED_MAIN_SAMPLES="$(python3 "${SCRIPT_DIR}/report.py" json-field "$MANIFEST_JSON" total_samples)"
sleep 5
dc restart akvorado-outlet
wait_for_service_healthy akvorado-outlet 60
python3 "${SCRIPT_DIR}/seed_clickhouse_steady.py" wait-flows \
  --compose-file "$COMPOSE_FILE" \
  --project "$PROJECT_NAME" \
  --exporters "192.0.2.11,192.0.2.12,192.0.2.13,192.0.2.14" \
  --min-rows "$EXPECTED_MAIN_SAMPLES" \
  --timeout 30 \
  --label "S1-S4 main burst"

# Replicate S4 (192.0.2.14) real sFlow-ingested 1-minute template rows backwards 120 minutes
# so S4 has unbroken steady traffic before, during, and after the measured hour up to now.
python3 "${SCRIPT_DIR}/seed_clickhouse_steady.py" seed-s4 \
  --compose-file "$COMPOSE_FILE" \
  --project "$PROJECT_NAME"

# 4. Wait for LibreNMS HTTP + database migrations to finish
wait_for_url "LibreNMS (/up)" "${LIBRENMS_URL}/up" 240
wait_for_url "LibreNMS (/login)" "${LIBRENMS_URL}/login" 180

# 5. Prepare local Composer `git` repo (matching README.md):
#    Default branch `main` starts at v0.40.0 (community/librenms-akvorado), tag v0.40.1 holds PR code.
dc exec -T --user librenms librenms sh /src/e2e/install_plugin.sh prepare-repo
dc exec -T --user librenms librenms sh /src/e2e/install_plugin.sh install community/librenms-akvorado 0.40.0

SEED_JSON="${WORK_DIR}/seed_info.json"
dc exec -T --user librenms librenms php /src/e2e/seed_librenms.php seed "$ADMIN_PASSWORD" "$RESTRICTED_PASSWORD" > "$SEED_JSON"

S1_ID="$(python3 "${SCRIPT_DIR}/report.py" json-field "$SEED_JSON" devices.S1.device_id)"
S2_ID="$(python3 "${SCRIPT_DIR}/report.py" json-field "$SEED_JSON" devices.S2.device_id)"
S3_ID="$(python3 "${SCRIPT_DIR}/report.py" json-field "$SEED_JSON" devices.S3.device_id)"
ADMIN_TOKEN="$(python3 "${SCRIPT_DIR}/report.py" json-field "$SEED_JSON" users.admin.token)"
RESTRICTED_TOKEN="$(python3 "${SCRIPT_DIR}/report.py" json-field "$SEED_JSON" users.restricted.token)"
TEST_AKV_TOKEN="akv-e2e-$(gen_secret)"

# Wait until fixed_end_ts + 125s so fixed window is finalized before Test B device/MCP checks
FIXED_START="$(python3 "${SCRIPT_DIR}/report.py" json-field "$MANIFEST_JSON" fixed_start_ts)"
FIXED_END="$(python3 "${SCRIPT_DIR}/report.py" json-field "$MANIFEST_JSON" fixed_end_ts)"
READY_AT=$(( FIXED_END + 125 ))
NOW_TS="$(date +%s)"
if [ "$NOW_TS" -lt "$READY_AT" ]; then
  WAIT_SEC=$(( READY_AT - NOW_TS ))
  echo "Waiting ${WAIT_SEC}s for fixed window [${FIXED_START}, ${FIXED_END}] to finalize in Akvorado/ClickHouse ..."
  sleep "$WAIT_SEC"
fi

# Test B (before move): save ALL settings on v0.40.0 (URL, encrypted token, exporter map,
# manual record modes incl. "all", automatic results + devices_attribs, custom port names, MCP on).
echo "=== Test B / D / C / E: Package rename move verification ==="
dc exec -T --user librenms librenms php /src/e2e/seed_librenms.php save-move-settings "$S1_ID" "$S2_ID" "$S3_ID" "$TEST_AKV_TOKEN"
dc exec -T --user librenms librenms php /src/e2e/seed_librenms.php snapshot-move-state /tmp/e2e-before-move.json

# Switch default branch `main` of the git repo to v0.40.1 (paulierco/librenms-akvorado)
dc exec -T --user librenms librenms sh /src/e2e/install_plugin.sh switch-default-to-new

# Test D: show on purpose that daily.sh's plugin step fails when old name is still installed
dc exec -T --user librenms librenms sh /src/e2e/install_plugin.sh daily-plugins-step expect-fail
echo "PASS Test D: daily.sh plugin step failed as expected with old package name."

# Test B (move): run exact backup + move + verify-cli blocks from docs/upgrade-from-community-name.md
dc exec -T --user librenms librenms sh /src/e2e/install_plugin.sh run-doc-block backup
dc exec -T --user librenms librenms sh /src/e2e/install_plugin.sh assert-backup-perms
dc exec -T --user librenms librenms sh /src/e2e/install_plugin.sh run-doc-block move
dc exec -T --user librenms librenms sh /src/e2e/install_plugin.sh run-doc-block verify-cli

# Restart PHP-FPM cleanly under s6-overlay so web workers reload opcache with v0.40.1 code
dc exec -T librenms sh -c 's6-svc -r /run/service/php-fpm 2>/dev/null || killall -TERM php-fpm84 2>/dev/null || killall -TERM php-fpm 2>/dev/null || true'
wait_for_url "LibreNMS (/up after move reload)" "${LIBRENMS_URL}/up" 30

dc exec -T --user librenms librenms php /src/e2e/seed_librenms.php compare-move-state /tmp/e2e-before-move.json 1
if ! python3 "${SCRIPT_DIR}/verify_e2e.py" \
  --phase verify-move \
  --librenms-url "$LIBRENMS_URL" \
  --akvorado-url "$AKVORADO_URL" \
  --manifest "$MANIFEST_JSON" \
  --seed-json "$SEED_JSON" \
  --admin-password "$ADMIN_PASSWORD" \
  --restricted-password "$RESTRICTED_PASSWORD" \
  --compose-file "$COMPOSE_FILE" \
  --project "$PROJECT_NAME"; then
  TEST_FAILED=1
  exit 1
fi
echo "PASS Test B: move from community/librenms-akvorado 0.40.0 to paulierco/librenms-akvorado 0.40.1 preserved all settings and devices_attribs."

# Test C: composer.plugins.json contains ONLY new name, and daily.sh plugin step succeeds
dc exec -T --user librenms librenms sh /src/e2e/install_plugin.sh assert-plugins-json paulierco/librenms-akvorado 0.40.1
dc exec -T --user librenms librenms sh /src/e2e/install_plugin.sh daily-plugins-step expect-pass

# Test E: delete plugins row (simulating PluginAdminController cleanupPlugins), restore from backup verbatim
dc exec -T --user librenms librenms php /src/e2e/seed_librenms.php delete-plugin-row
dc exec -T --user librenms librenms sh /src/e2e/install_plugin.sh run-doc-block restore
dc exec -T --user librenms librenms php /src/e2e/seed_librenms.php compare-move-state /tmp/e2e-before-move.json 0
dc exec -T --user librenms librenms sh -c 'rm -f ~/librenms-plugins-backup.sql /tmp/e2e-before-move.json'
echo "PASS Test E: restored plugins table from ~/librenms-plugins-backup.sql (exact match with pre-move snapshot)."

# Also test the doc command removing the old akvorado-flow global Composer repository entry
dc exec -T --user librenms librenms sh /src/e2e/install_plugin.sh run-doc-block remove-repo
dc exec -T --user librenms librenms sh /src/e2e/install_plugin.sh assert-repo-unset

# Test A: clean new installation of paulierco/librenms-akvorado 0.40.1 (all existing checks must pass)
echo "=== Test A: Clean new installation of paulierco/librenms-akvorado 0.40.1 ==="
dc exec -T --user librenms librenms php /src/e2e/seed_librenms.php reset-for-test-a
dc exec -T --user librenms librenms sh /src/e2e/install_plugin.sh remove paulierco/librenms-akvorado
dc exec -T --user librenms librenms sh /src/e2e/install_plugin.sh register-git
dc exec -T --user librenms librenms sh /src/e2e/install_plugin.sh install paulierco/librenms-akvorado 0.40.1
dc exec -T --user librenms librenms php /src/e2e/seed_librenms.php save-v0370-settings "$S2_ID"
dc exec -T --user librenms librenms php /src/e2e/seed_librenms.php verify-upgraded-settings "$S2_ID"

# Restart PHP-FPM cleanly under s6-overlay so web workers reload opcache with clean Test A install
dc exec -T librenms sh -c 's6-svc -r /run/service/php-fpm 2>/dev/null || killall -TERM php-fpm84 2>/dev/null || killall -TERM php-fpm 2>/dev/null || true'
wait_for_url "LibreNMS (/up after Test A reload)" "${LIBRENMS_URL}/up" 30

# Keep S4 steady traffic continuous right up to current UTC second (aligned inside live 5m bucket
# so the extra boundary bucket holds >= 60% of a real 5-minute row, zero future timestamps).
python3 "${SCRIPT_DIR}/seed_clickhouse_steady.py" fill-s4 \
  --compose-file "$COMPOSE_FILE" \
  --project "$PROJECT_NAME"
dc exec -T --user librenms librenms php /src/e2e/seed_librenms.php flush-cache

# 7. Run A2 pre-check + STEADY TRAFFIC (±2%) + A4 checks #1-#8 + #10 (NO retries on failure)
REPORT_JSON="${WORK_DIR}/e2e_report.json"
if ! python3 "${SCRIPT_DIR}/verify_e2e.py" \
  --phase main \
  --librenms-url "$LIBRENMS_URL" \
  --akvorado-url "$AKVORADO_URL" \
  --manifest "$MANIFEST_JSON" \
  --seed-json "$SEED_JSON" \
  --admin-password "$ADMIN_PASSWORD" \
  --restricted-password "$RESTRICTED_PASSWORD" \
  --compose-file "$COMPOSE_FILE" \
  --project "$PROJECT_NAME" \
  --report-out "$REPORT_JSON"; then
  TEST_FAILED=1
  exit 1
fi

# 7a. C3: seed realistic rows in ports_statistics, ports_fdb, ipv4_mac, links, sensors,
#     alert_log, eventlog, and visit EVERY Akvorado tab section, plugin page, REST endpoint,
#     and MCP tool on both version pairs.
echo "=== Running C3 all-pages, REST, and MCP check ==="
dc exec -T --user librenms librenms php /src/e2e/seed_librenms.php seed-c3
dc exec -T --user librenms librenms php /src/e2e/seed_librenms.php enable-mcp
if ! python3 "${SCRIPT_DIR}/verify_e2e.py" \
  --phase c3-all-pages \
  --librenms-url "$LIBRENMS_URL" \
  --akvorado-url "$AKVORADO_URL" \
  --manifest "$MANIFEST_JSON" \
  --seed-json "$SEED_JSON" \
  --admin-password "$ADMIN_PASSWORD" \
  --restricted-password "$RESTRICTED_PASSWORD" \
  --compose-file "$COMPOSE_FILE" \
  --project "$PROJECT_NAME"; then
  TEST_FAILED=1
  exit 1
fi

# 7b. v0.40.0 120-exporter (> 2 groups of 50) real-system automatic double-counting E2E phase
echo "=== Running v0.40.0 120-exporter automatic double-counting E2E phase ==="
python3 "${SCRIPT_DIR}/sflow_sender.py" \
  --host 127.0.0.1 \
  --port "${E2E_SFLOW_PORT}" \
  --mode fleet-template
sleep 4
dc restart akvorado-outlet
wait_for_service_healthy akvorado-outlet 60

FLEET_BASE_TS=$(( ($(date +%s) / 300) * 300 ))
python3 "${SCRIPT_DIR}/seed_clickhouse_steady.py" seed-fleet \
  --compose-file "$COMPOSE_FILE" \
  --project "$PROJECT_NAME" \
  --now-ts "$FLEET_BASE_TS"
# Refresh Akvorado Console's cached flowsTables metadata (oldest timestamps of flows_1m0s/5m0s/1h0m0s)
# after backfilling 28h of fleet flows; Console refreshes 10s after start and then every 10 minutes.
dc restart akvorado-console
wait_for_url "Akvorado Console (after fleet seed)" "${AKVORADO_URL}/api/v0/console/configuration" 60
sleep 12

if ! python3 "${SCRIPT_DIR}/verify_e2e.py" \
  --phase auto-fleet \
  --librenms-url "$LIBRENMS_URL" \
  --akvorado-url "$AKVORADO_URL" \
  --manifest "$MANIFEST_JSON" \
  --seed-json "$SEED_JSON" \
  --admin-password "$ADMIN_PASSWORD" \
  --restricted-password "$RESTRICTED_PASSWORD" \
  --compose-file "$COMPOSE_FILE" \
  --project "$PROJECT_NAME" \
  --fleet-base-ts "$FLEET_BASE_TS"; then
  TEST_FAILED=1
  exit 1
fi

# Wait for akvorado-console to be ready again after mid-run outage check, then clean up 120 fleet switches
wait_for_url "Akvorado Console (after outage check)" "${AKVORADO_URL}/api/v0/console/configuration" 60
dc exec -T --user librenms librenms php /src/e2e/seed_librenms.php cleanup-auto-fleet

# 8. A6 Speed report (measure only, change nothing): every A4 page (cold + warm cache)
#    PLUS MCP find_devices_and_ports with 200 devices / 10,000 ports.
SPEED_MD="${WORK_DIR}/speed_report.md"
python3 "${SCRIPT_DIR}/report.py" traffic-header "$REPORT_JSON" "${E2E_LIBRENMS_TAG}" "${E2E_AKVORADO_IMAGE##*:}" > "$SPEED_MD"

measure_page() {
  local label="$1"
  local uri="$2"
  local cold warm
  cold="$(dc exec -T --user librenms librenms php /src/e2e/measure_speed.php web e2e-admin "$uri" cold)"
  warm="$(dc exec -T --user librenms librenms php /src/e2e/measure_speed.php web e2e-admin "$uri" warm)"
  python3 "${SCRIPT_DIR}/report.py" speed-row "$label" "$cold" "$warm" >> "$SPEED_MD"
}

measure_page "Device page (S1)" "/device/${S1_ID}/akvorado?start=${FIXED_START}&end=${FIXED_END}"
measure_page "Top talkers (global)" "/plugin/akvorado/top-talkers"
measure_page "Conversations (S1)" "/device/${S1_ID}/akvorado?start=${FIXED_START}&end=${FIXED_END}&section=flows"
measure_page "Exporter Health" "/plugin/akvorado/health"
measure_page "Exporters" "/plugin/akvorado/exporters"
measure_page "Site Overview" "/plugin/akvorado/overview"
measure_page "IP Investigator" "/plugin/akvorado/ip-investigator?target=198.51.100.11&period=60"
measure_page "Flow diagnostics (S1)" "/device/${S1_ID}/akvorado?section=diagnostics"

# Measure MCP tool find_devices_and_ports with 200 devices and 10,000 ports (measure only!)
echo "Seeding 200 devices / 10,000 ports for A6 MCP find_devices_and_ports measurement ..."
dc exec -T --user librenms librenms php /src/e2e/seed_librenms.php seed-scale

MCP_FIND_QUERY='{"jsonrpc":"2.0","id":101,"method":"tools/call","params":{"name":"find_devices_and_ports","arguments":{"query":"Uplink","limit":25}}}'
MCP_FIND_ALL='{"jsonrpc":"2.0","id":102,"method":"tools/call","params":{"name":"find_devices_and_ports","arguments":{"limit":25}}}'

mcp_q_cold="$(dc exec -T --user librenms librenms php /src/e2e/measure_speed.php mcp "$ADMIN_TOKEN" "$MCP_FIND_QUERY" cold)"
mcp_q_warm="$(dc exec -T --user librenms librenms php /src/e2e/measure_speed.php mcp "$ADMIN_TOKEN" "$MCP_FIND_QUERY" warm)"
mcp_a_cold="$(dc exec -T --user librenms librenms php /src/e2e/measure_speed.php mcp "$ADMIN_TOKEN" "$MCP_FIND_ALL" cold)"
mcp_a_warm="$(dc exec -T --user librenms librenms php /src/e2e/measure_speed.php mcp "$ADMIN_TOKEN" "$MCP_FIND_ALL" warm)"

python3 "${SCRIPT_DIR}/report.py" mcp-rows "$mcp_q_cold" "$mcp_q_warm" "$mcp_a_cold" "$mcp_a_warm" >> "$SPEED_MD"

dc exec -T --user librenms librenms php /src/e2e/seed_librenms.php cleanup-scale

echo ""
cat "$SPEED_MD"
echo ""

# 9. A4 #9: Stop Akvorado console, flush cache, verify all pages open < 15s with clear error (never fake 0)
echo "Stopping akvorado-console for A4 #9 outage check ..."
dc stop akvorado-console
dc exec -T --user librenms librenms php /src/e2e/seed_librenms.php flush-cache
if ! python3 "${SCRIPT_DIR}/verify_e2e.py" \
  --phase akvorado-stopped \
  --librenms-url "$LIBRENMS_URL" \
  --akvorado-url "$AKVORADO_URL" \
  --manifest "$MANIFEST_JSON" \
  --seed-json "$SEED_JSON" \
  --admin-password "$ADMIN_PASSWORD" \
  --restricted-password "$RESTRICTED_PASSWORD" \
  --compose-file "$COMPOSE_FILE" \
  --project "$PROJECT_NAME"; then
  TEST_FAILED=1
  exit 1
fi

ELAPSED_TOTAL=$(( $(date +%s) - STARTED_AT ))
echo "" >> "$SPEED_MD"
echo "_Total E2E run duration: ${ELAPSED_TOTAL}s_" >> "$SPEED_MD"

echo ""
cat "$SPEED_MD"
if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
  cat "$SPEED_MD" >> "$GITHUB_STEP_SUMMARY"
fi

echo ""
echo "ALL REAL E2E CHECKS PASSED in ${ELAPSED_TOTAL}s."
