#!/usr/bin/env bash
# Single-command real Akvorado + real LibreNMS end-to-end test runner (v0.39.0).
#
# Usable both on a developer laptop (with Docker + Python 3) and in GitHub Actions.
# Starts the real stack, sends deterministic sFlow v5 packets, tests installation &
# upgrade from v0.37.0, runs all A4 real-HTTP checks, records the A6 speed report
# (including MCP find_devices_and_ports on 200 devices / 10,000 ports), saves
# sanitized logs on failure, and removes all containers and volumes at the end.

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
  dc ps -a > "${LOG_DIR}/compose-ps.txt" 2>&1 || true
  echo "=== Container status (docker compose ps -a) ==="
  cat "${LOG_DIR}/compose-ps.txt"
  for svc in kafka redis clickhouse akvorado-orchestrator akvorado-inlet akvorado-outlet akvorado-console librenms-db librenms-redis librenms; do
    dc logs --no-color "$svc" 2>&1 | sanitize_stream > "${LOG_DIR}/${svc}.log" || true
  done
  dc exec -T librenms sh -c 'cat /data/logs/librenms.log 2>/dev/null || true' | sanitize_stream > "${LOG_DIR}/librenms-app.log" || true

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

# 3. Send deterministic sFlow v5 packets FIRST so flows flush & age past the 120s
#    historical bucket boundary while LibreNMS finishes booting and installing the plugin.
MANIFEST_JSON="${WORK_DIR}/sent_manifest.json"
python3 "${SCRIPT_DIR}/sflow_sender.py" \
  --host 127.0.0.1 \
  --port "${E2E_SFLOW_PORT}" \
  --manifest "${MANIFEST_JSON}"

# 4. Wait for LibreNMS HTTP + database migrations to finish
wait_for_url "LibreNMS (/up)" "${LIBRENMS_URL}/up" 240
wait_for_url "LibreNMS (/login)" "${LIBRENMS_URL}/login" 180

# 5. Prepare local Composer VCS repo inside LibreNMS container and run A4 #10 upgrade flow:
#    install v0.37.0 -> seed LibreNMS + save v0.37.0 settings -> upgrade to PR (0.39.0) -> verify settings
dc exec -T --user librenms librenms sh /src/e2e/install_plugin.sh prepare-repo
dc exec -T --user librenms librenms sh /src/e2e/install_plugin.sh install 0.37.0

SEED_JSON="${WORK_DIR}/seed_info.json"
dc exec -T --user librenms librenms php /src/e2e/seed_librenms.php seed "$ADMIN_PASSWORD" "$RESTRICTED_PASSWORD" > "$SEED_JSON"

S1_ID="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["devices"]["S1"]["device_id"])' "$SEED_JSON")"
S2_ID="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["devices"]["S2"]["device_id"])' "$SEED_JSON")"
S3_ID="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["devices"]["S3"]["device_id"])' "$SEED_JSON")"
ADMIN_TOKEN="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["users"]["admin"]["token"])' "$SEED_JSON")"
RESTRICTED_TOKEN="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["users"]["restricted"]["token"])' "$SEED_JSON")"

dc exec -T --user librenms librenms php /src/e2e/seed_librenms.php save-v0370-settings "$S2_ID"

# Upgrade from v0.37.0 to the PR version via LibreNMS's normal plugin procedure
dc exec -T --user librenms librenms sh /src/e2e/install_plugin.sh install 0.39.0
dc exec -T --user librenms librenms php /src/e2e/seed_librenms.php verify-upgraded-settings "$S2_ID"

# Restart PHP-FPM / clear opcache cleanly after Composer upgrade so web requests load the PR code
dc exec -T librenms sh -c 's6-svc -h /run/service/php-fpm 2>/dev/null || killall -USR2 php-fpm84 2>/dev/null || killall -USR2 php-fpm 2>/dev/null || true'
sleep 2

# 6. Wait until fixed_end_ts + 125s so every bucket in [fixed_start_ts, fixed_end_ts] is completed
#    and FlowFormatter treats the fixed window as historical (and ClickHouse has flushed all rows).
FIXED_START="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["fixed_start_ts"])' "$MANIFEST_JSON")"
FIXED_END="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["fixed_end_ts"])' "$MANIFEST_JSON")"
READY_AT=$(( FIXED_END + 125 ))
NOW_TS="$(date +%s)"
if [ "$NOW_TS" -lt "$READY_AT" ]; then
  WAIT_SEC=$(( READY_AT - NOW_TS ))
  echo "Waiting ${WAIT_SEC}s for fixed window [${FIXED_START}, ${FIXED_END}] to finalize in Akvorado/ClickHouse ..."
  sleep "$WAIT_SEC"
fi

# 7. Run A2 pre-check + A4 checks #1-#8 + #10 (NO retries on failure)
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

# 8. A6 Speed report (measure only, change nothing): every A4 page (cold + warm cache)
#    PLUS MCP find_devices_and_ports with 200 devices / 10,000 ports.
SPEED_MD="${WORK_DIR}/speed_report.md"
{
  echo "### Real E2E Traffic Verification (LibreNMS \`${E2E_LIBRENMS_TAG}\` + Akvorado \`${E2E_AKVORADO_IMAGE##*:}\`)"
  echo ""
  echo "| Switch | Record mode | Sent L3 bytes | Shown L3 bytes | Diff | Shown avg L3 |"
  echo "|---|---|---:|---:|---:|---:|"
  python3 -c '
import json, sys
r = json.load(open(sys.argv[1]))
for row in r.get("traffic_report", []):
    print(f"| {row[\"switch\"]} | {row[\"mode\"]} | {row[\"sent_bytes\"]:,} | {row[\"shown_bytes\"]:,} | {row[\"diff_pct\"]:+.2f}% | {row[\"avg_bps\"]/1e6:.2f} Mbps |")
' "$REPORT_JSON"
  echo ""
  echo "### A6 Speed Report (measure only — empty cache vs warm cache)"
  echo ""
  echo "| Page / Tool | Empty cache: Akvorado reqs | Empty cache: DB queries | Empty cache: Load time | Warm cache: Akvorado reqs | Warm cache: DB queries | Warm cache: Load time |"
  echo "|---|---:|---:|---:|---:|---:|---:|"
} > "$SPEED_MD"

measure_page() {
  local label="$1"
  local uri="$2"
  local cold warm
  cold="$(dc exec -T --user librenms librenms php /src/e2e/measure_speed.php web e2e-admin "$uri" cold)"
  warm="$(dc exec -T --user librenms librenms php /src/e2e/measure_speed.php web e2e-admin "$uri" warm)"
  python3 -c '
import json, sys
label, c, w = sys.argv[1], json.loads(sys.argv[2]), json.loads(sys.argv[3])
print(f"| {label} | {c[\"akvorado_requests\"]} | {c[\"db_queries\"]} | {c[\"load_ms\"]} ms | {w[\"akvorado_requests\"]} | {w[\"db_queries\"]} | {w[\"load_ms\"]} ms |")
' "$label" "$cold" "$warm" >> "$SPEED_MD"
}

measure_page "Device page (S1)" "/device/${S1_ID}/akvorado?start=${FIXED_START}&end=${FIXED_END}"
measure_page "Top talkers (global)" "/plugin/akvorado/top-talkers"
measure_page "Conversations (S1)" "/device/${S1_ID}/akvorado?start=${FIXED_START}&end=${FIXED_END}&tab=conversations"
measure_page "Exporter Health" "/plugin/akvorado/health"
measure_page "Exporters" "/plugin/akvorado/exporters"
measure_page "Site Overview" "/plugin/akvorado/overview"
measure_page "IP Investigator" "/plugin/akvorado/ip-investigator?q=198.51.100.11&start=${FIXED_START}&end=${FIXED_END}"
measure_page "Flow diagnostics (S1)" "/device/${S1_ID}/akvorado?section=diagnostics"

# Measure MCP tool find_devices_and_ports with 200 devices and 10,000 ports (measure only!)
echo "Seeding 200 devices / 10,000 ports for A6 MCP find_devices_and_ports measurement ..."
dc exec -T --user librenms librenms php /src/e2e/seed_librenms.php seed-scale

MCP_FIND_QUERY='{"jsonrpc":"2.0","id":101,"method":"tools/call","params":{"name":"find_devices_and_ports","arguments":{"query":"Uplink","limit":50}}}'
MCP_FIND_ALL='{"jsonrpc":"2.0","id":102,"method":"tools/call","params":{"name":"find_devices_and_ports","arguments":{"limit":50}}}'

mcp_q_cold="$(dc exec -T --user librenms librenms php /src/e2e/measure_speed.php mcp "$ADMIN_TOKEN" "$MCP_FIND_QUERY" cold)"
mcp_q_warm="$(dc exec -T --user librenms librenms php /src/e2e/measure_speed.php mcp "$ADMIN_TOKEN" "$MCP_FIND_QUERY" warm)"
mcp_a_cold="$(dc exec -T --user librenms librenms php /src/e2e/measure_speed.php mcp "$ADMIN_TOKEN" "$MCP_FIND_ALL" cold)"
mcp_a_warm="$(dc exec -T --user librenms librenms php /src/e2e/measure_speed.php mcp "$ADMIN_TOKEN" "$MCP_FIND_ALL" warm)"

python3 -c '
import json, sys
for label, cs, ws in [
    ("MCP find_devices_and_ports (200 devs / 10k ports, query=\"Uplink\")", sys.argv[1], sys.argv[2]),
    ("MCP find_devices_and_ports (200 devs / 10k ports, unfiltered)", sys.argv[3], sys.argv[4]),
]:
    c, w = json.loads(cs), json.loads(ws)
    print(f"| {label} | {c[\"akvorado_requests\"]} | {c[\"db_queries\"]} | {c[\"load_ms\"]} ms | {w[\"akvorado_requests\"]} | {w[\"db_queries\"]} | {w[\"load_ms\"]} ms |")
' "$mcp_q_cold" "$mcp_q_warm" "$mcp_a_cold" "$mcp_a_warm" >> "$SPEED_MD"

dc exec -T --user librenms librenms php /src/e2e/seed_librenms.php cleanup-scale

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
