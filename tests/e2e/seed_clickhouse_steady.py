#!/usr/bin/env python3
"""
Schema-agnostic ClickHouse steady-traffic & 120-exporter fleet seeder for real E2E tests.

Always clones real Akvorado-ingested template rows from `flows` (produced by real sFlow v5
packets sent through akvorado-inlet -> Kafka -> akvorado-outlet -> ClickHouse) so that:
  - Both Akvorado 2.0.0 (ClickHouse 25.8) and Akvorado 2026.12.0 (ClickHouse 26.8) schemas
    work identically without hardcoding version-specific columns.
  - All ClickHouse materialized views (flows_1m0s, flows_5m0s, flows_1h0m0s) are populated
    automatically via normal INSERT INTO flows.
  - Zero future timestamps are ever inserted (all timestamps <= current UTC second).

Modes:
  seed-s4     Replicate S4 (192.0.2.14) real 1-minute template rows backwards for 120 minutes
              so traffic runs continuously before, during, and after the measured hour up to now.
  fill-s4     Fill any newly elapsed 1-minute slots for S4 up to current UTC second so steady
              traffic continues unbroken right up to the live query edge.
  seed-fleet  Expand the real fleet template exporter (203.0.113.101) into 120 distinct exporters
              (203.0.113.101..220) covering busy double-records, entering-only, leaving-only,
              silent, quiet 24h double-records (>= 1,000 consolidated flow records/port),
              safety-revert switch (leaving stops in final hour), and ultra-quiet same-model switches.
"""

from __future__ import annotations

import argparse
import subprocess
import sys
import time


def ch_query(compose_file: str, project: str, sql: str) -> str:
    cmd = [
        "docker", "compose", "-f", compose_file, "-p", project,
        "exec", "-T", "clickhouse", "clickhouse-client", "--query", sql,
    ]
    res = subprocess.run(cmd, capture_output=True, text=True)
    if res.returncode != 0:
        raise RuntimeError(f"ClickHouse query failed (exit {res.returncode}): {res.stderr.strip()}\nSQL:\n{sql[:800]}")
    return res.stdout.strip()


def get_flows_columns(compose_file: str, project: str) -> list[tuple[str, str]]:
    out = ch_query(
        compose_file,
        project,
        "SELECT name, type FROM system.columns "
        "WHERE database = currentDatabase() AND table = 'flows' "
        "AND default_kind NOT IN ('MATERIALIZED', 'ALIAS', 'EPHEMERAL') "
        "ORDER BY position FORMAT TabSeparated",
    )
    cols: list[tuple[str, str]] = []
    for line in out.splitlines():
        if "\t" in line:
            name, ctype = line.split("\t", 1)
            cols.append((name.strip(), ctype.strip()))
    if not cols:
        raise RuntimeError("Could not discover columns of ClickHouse table `flows`.")
    return cols


def ip_expr(col_type: str, ip_str_expr: str) -> str:
    if "IPv6" in col_type:
        return f"toIPv6({ip_str_expr})"
    if "IPv4" in col_type:
        return f"toIPv4({ip_str_expr})"
    return ip_str_expr


def ip_match(col_name: str, col_type: str, ip_literal: str) -> str:
    return f"{col_name} = {ip_expr(col_type, repr(ip_literal))}"


def ts_shift_expr(col_name: str, delta_sec_expr: str) -> str:
    return f"({col_name} + toIntervalSecond({delta_sec_expr}))"


def seed_s4(compose_file: str, project: str) -> None:
    cols = get_flows_columns(compose_file, project)
    col_types = dict(cols)
    exp_cond = ip_match("ExporterAddress", col_types["ExporterAddress"], "192.0.2.14")

    # Wait briefly to make sure S4's 30 template samples landed in ClickHouse
    cnt = int(ch_query(compose_file, project, f"SELECT count() FROM flows WHERE {exp_cond}"))
    if cnt == 0:
        raise RuntimeError("No S4 (192.0.2.14) template rows found in ClickHouse `flows`.")

    min_max = ch_query(
        compose_file,
        project,
        f"SELECT toUnixTimestamp(min(TimeReceived)), toUnixTimestamp(max(TimeReceived)) "
        f"FROM flows WHERE {exp_cond} FORMAT TabSeparated",
    )
    min_ts, max_ts = [int(x) for x in min_max.split("\t")]
    print(f"S4 template rows in ClickHouse: count={cnt}, range=[{min_ts}, {max_ts}]")

    # Replicate the exact 1-minute template backwards for 120 consecutive minutes:
    # shifts = -60, -120, ..., -7200 (zero overlap with existing template rows!)
    col_names = ", ".join(name for name, _ in cols)
    select_parts: list[str] = []
    for name, _ in cols:
        if name in ("TimeReceived", "TimeFlowStart", "TimeFlowEnd"):
            select_parts.append(f"({name} - toIntervalSecond((n.number + 1) * 60))")
        else:
            select_parts.append(name)

    sql = (
        f"INSERT INTO flows ({col_names}) "
        f"SELECT {', '.join(select_parts)} "
        f"FROM (SELECT {col_names} FROM flows WHERE {exp_cond} AND TimeReceived >= toDateTime({min_ts})) AS tpl "
        f"CROSS JOIN numbers(0, 120) AS n"
    )
    ch_query(compose_file, project, sql)
    new_cnt = int(ch_query(compose_file, project, f"SELECT count() FROM flows WHERE {exp_cond}"))
    print(f"Seeded S4 steady history: {new_cnt} rows across 121 unbroken minutes.")


def fill_s4_up_to_now(compose_file: str, project: str, wait_bucket_min: int, wait_bucket_max: int) -> None:
    cols = get_flows_columns(compose_file, project)
    col_types = dict(cols)
    exp_cond = ip_match("ExporterAddress", col_types["ExporterAddress"], "192.0.2.14")

    # Optionally wait so the current 5-minute ClickHouse bucket (`flows_5m0s`) is >= 60% full
    # (180..255s into the 300s bucket). That ensures real steady traffic right up to `now` puts
    # >= 60% of a full 5-minute row in the extra boundary bucket (guaranteed > 2% bias on commit
    # 3e12573, and 0% bias on b929579), without ever inserting future timestamps!
    if wait_bucket_min > 0:
        while True:
            rem = int(time.time()) % 300
            if wait_bucket_min <= rem <= wait_bucket_max:
                break
            sleep_s = (wait_bucket_min - rem) if rem < wait_bucket_min else (300 - rem + wait_bucket_min)
            sleep_s = min(sleep_s, 15)
            print(f"Aligning steady-traffic probe to live 5m bucket (pos={rem}s, waiting {sleep_s}s) ...", flush=True)
            time.sleep(sleep_s)

    max_ts = int(ch_query(compose_file, project, f"SELECT toUnixTimestamp(max(TimeReceived)) FROM flows WHERE {exp_cond}"))
    now_ts = int(time.time())
    missing_mins = (now_ts - max_ts) // 60
    if missing_mins <= 0:
        print(f"S4 already steady up to now (max_ts={max_ts}, now={now_ts}).")
        return

    # Use the latest 1-minute slice as template and step forward minute-by-minute up to <= now_ts
    col_names = ", ".join(name for name, _ in cols)
    select_parts: list[str] = []
    for name, _ in cols:
        if name in ("TimeReceived", "TimeFlowStart", "TimeFlowEnd"):
            select_parts.append(f"({name} + toIntervalSecond((n.number + 1) * 60))")
        else:
            select_parts.append(name)

    sql = (
        f"INSERT INTO flows ({col_names}) "
        f"SELECT {', '.join(select_parts)} "
        f"FROM (SELECT {col_names} FROM flows WHERE {exp_cond} AND TimeReceived > toDateTime({max_ts - 55})) AS tpl "
        f"CROSS JOIN numbers(0, {missing_mins}) AS n"
    )
    ch_query(compose_file, project, sql)
    new_max = int(ch_query(compose_file, project, f"SELECT toUnixTimestamp(max(TimeReceived)) FROM flows WHERE {exp_cond}"))
    print(f"Filled {missing_mins} steady minute(s) for S4 up to {new_max} (now={now_ts}, bucket_pos={now_ts % 300}s).")


def seed_fleet(compose_file: str, project: str, now_ts: int) -> None:
    """
    Expand the real sFlow-ingested template rows for 203.0.113.101 (3 entering + 3 leaving,
    1 sample each = 15,000,000 L2B per row) into all 120 fleet switches (203.0.113.101..220):
      #001..#028, #030 (29): busy double records (3 ports x 20 Mbps L2 each over [now-6h, now])
      #029              (1): safety-revert switch (double records over [now-6h, now-3h], ONLY entering
                             over [now-3h, now] with 900 consolidated rows/hr >= 20 so Akvorado 2026.x
                             reverts immediately on Pass 3 while Akvorado 2.0.0 without fps reverts
                             after 3 consecutive valid scans on Pass 5)
      #031..#070       (40): busy entering only (3 ports x 20 Mbps L2 each over [now-6h, now])
      #071..#090       (20): busy leaving only (3 ports x 20 Mbps L2 each over [now-6h, now])
      #091..#110       (20): silent (no flows)
      #111..#118        (8): quiet double records (3 ports x 2 Mbps L2 over [now-30h, now], >= 1,000 flow records/port/24h)
      #119..#120        (2): ultra-quiet double records (3 ports x 0.2 Mbps L2 over [now-30h, now], < 1,000 flow records/port/24h -> same-model test!)
    """
    cols = get_flows_columns(compose_file, project)
    col_types = dict(cols)
    exp_type = col_types["ExporterAddress"]
    tpl_cond = ip_match("ExporterAddress", exp_type, "203.0.113.101")

    tpl_cnt = int(ch_query(compose_file, project, f"SELECT count() FROM flows WHERE {tpl_cond}"))
    if tpl_cnt < 6:
        raise RuntimeError(f"Expected >= 6 template rows for 203.0.113.101, found {tpl_cnt}.")

    tpl_ts = int(ch_query(compose_file, project, f"SELECT toUnixTimestamp(max(TimeReceived)) FROM flows WHERE {tpl_cond}"))
    # Align base timestamp to a clean 5-minute boundary <= now_ts
    base_ts = (now_ts // 300) * 300
    col_names = ", ".join(name for name, _ in cols)

    def build_select(
        exp_ip_sql: str,
        ts_offset_sec_sql: str,
        bytes_mult: int = 1,
        src_port_offset_sql: str | None = None,
        sampling_rate_override: int | None = None,
    ) -> str:
        parts: list[str] = []
        for name, ctype in cols:
            if name == "ExporterAddress":
                parts.append(ip_expr(exp_type, exp_ip_sql))
            elif name == "ExporterName":
                parts.append("concat('fleet-', leftPad(toString(sw_idx), 3, '0'), '.example.net')")
            elif name in ("TimeReceived", "TimeFlowStart", "TimeFlowEnd"):
                parts.append(f"(toDateTime({base_ts}) - toIntervalSecond({ts_offset_sec_sql}))")
            elif name == "Bytes" and bytes_mult != 1:
                parts.append(f"CAST(Bytes * {bytes_mult} AS {ctype})")
            elif name == "Packets" and bytes_mult != 1:
                parts.append(f"CAST(Packets * {bytes_mult} AS {ctype})")
            elif name == "SamplingRate" and sampling_rate_override is not None:
                parts.append(f"CAST({sampling_rate_override} AS {ctype})")
            elif name == "SrcPort" and src_port_offset_sql is not None:
                parts.append(f"CAST(SrcPort + {src_port_offset_sql} AS {ctype})")
            elif name == "SrcAS" and src_port_offset_sql is not None:
                # SrcAS is part of Akvorado's consolidated table sorting keys (flows_1m0s/5m0s/1h0m0s),
                # so distinct private/documentation ASNs (RFC 5398: 64512+) preserve distinct rows in flows_5m0s.
                parts.append(f"CAST(64512 + ({src_port_offset_sql}) AS {ctype})")
            else:
                parts.append(name)
        return ", ".join(parts)

    # One template row = 15,000,000 L2B (1 packet * 10,000 sampling * 1,500 L2B).
    # For 20.0 Mbps L2 over a 5-minute (300s) slot: need 750,000,000 L2B = 50x template row!
    # Check 50 * 15,000,000 * 8 / 300 = 20,000,000 bps = EXACT 20.000 Mbps L2!
    # 6 hours = 72 five-minute slots (slots 0..71 -> [base_ts - 21360, base_ts - 60]),
    # covering all 5 hourly passes t1..t5 ([base_ts - 5h, base_ts]).

    # 1. Busy double-record switches (#001..#028 and #030) -> both entering & leaving across 72 x 5m slots (6h)
    sel_busy = build_select("concat('203.0.113.', toString(100 + sw_idx))", "slot.number * 300 + 60", bytes_mult=50)
    sql_double = (
        f"INSERT INTO flows ({col_names}) "
        f"SELECT {sel_busy} "
        f"FROM (SELECT {col_names} FROM flows WHERE {tpl_cond} AND TimeReceived >= toDateTime({tpl_ts - 30}) LIMIT 6) AS tpl "
        f"CROSS JOIN (SELECT number + 1 AS sw_idx FROM numbers(0, 30) WHERE number + 1 != 29) AS sw "
        f"CROSS JOIN numbers(0, 72) AS slot"
    )
    ch_query(compose_file, project, sql_double)

    # 2. Safety-revert switch (#029):
    #    - Entering records across all 72 slots (full 6h: [base_ts - 6h, base_ts])
    #    - Extra 300-SrcAS entering burst per hour in the final 3 hours (hr in 0, 1, 2 -> [base_ts - 3h, base_ts]):
    #      3 ports * 300 distinct SrcAS = 900 consolidated rows in one 5m bucket = 3.0 fps -> 900 counted flow
    #      records/hr (>= 20), so Akvorado 2026.x reverts IMMEDIATELY on Pass 3 while Akvorado 2.0.0 (no fps unit)
    #      requires 3 consecutive valid scans and reverts on Pass 5.
    #    - Leaving records ONLY in slots 36..71 ([base_ts - 6h, base_ts - 3h]) -> stops at base_ts - 3h!
    sql_rev_ent = (
        f"INSERT INTO flows ({col_names}) "
        f"SELECT {sel_busy} "
        f"FROM (SELECT {col_names} FROM flows WHERE {tpl_cond} AND TimeReceived >= toDateTime({tpl_ts - 30}) AND InIfName != '' LIMIT 3) AS tpl "
        f"CROSS JOIN (SELECT 29 AS sw_idx) AS sw "
        f"CROSS JOIN numbers(0, 72) AS slot"
    )
    ch_query(compose_file, project, sql_rev_ent)
    sel_rev_ent_burst = build_select(
        "concat('203.0.113.', toString(100 + sw_idx))",
        "hr.number * 3600 + 1505 + (sp.number % 290)",
        bytes_mult=1,
        src_port_offset_sql="sp.number",
        sampling_rate_override=2000,
    )
    sql_rev_ent_burst = (
        f"INSERT INTO flows ({col_names}) "
        f"SELECT {sel_rev_ent_burst} "
        f"FROM (SELECT {col_names} FROM flows WHERE {tpl_cond} AND TimeReceived >= toDateTime({tpl_ts - 30}) AND InIfName != '' LIMIT 3) AS tpl "
        f"CROSS JOIN (SELECT 29 AS sw_idx) AS sw "
        f"CROSS JOIN numbers(0, 3) AS hr "
        f"CROSS JOIN numbers(0, 300) AS sp"
    )
    ch_query(compose_file, project, sql_rev_ent_burst)
    sql_rev_lv = (
        f"INSERT INTO flows ({col_names}) "
        f"SELECT {sel_busy} "
        f"FROM (SELECT {col_names} FROM flows WHERE {tpl_cond} AND TimeReceived >= toDateTime({tpl_ts - 30}) AND InIfName = '' LIMIT 3) AS tpl "
        f"CROSS JOIN (SELECT 29 AS sw_idx) AS sw "
        f"CROSS JOIN (SELECT number + 36 AS number FROM numbers(0, 36)) AS slot"
    )
    ch_query(compose_file, project, sql_rev_lv)

    # 3. Entering-only switches (#031..#070) -> 40 switches, entering only across 72 x 5m slots
    sql_ent_only = (
        f"INSERT INTO flows ({col_names}) "
        f"SELECT {sel_busy} "
        f"FROM (SELECT {col_names} FROM flows WHERE {tpl_cond} AND TimeReceived >= toDateTime({tpl_ts - 30}) AND InIfName != '' LIMIT 3) AS tpl "
        f"CROSS JOIN (SELECT number + 31 AS sw_idx FROM numbers(0, 40)) AS sw "
        f"CROSS JOIN numbers(0, 72) AS slot"
    )
    ch_query(compose_file, project, sql_ent_only)

    # 4. Leaving-only switches (#071..#090) -> 20 switches, leaving only across 72 x 5m slots
    sql_lv_only = (
        f"INSERT INTO flows ({col_names}) "
        f"SELECT {sel_busy} "
        f"FROM (SELECT {col_names} FROM flows WHERE {tpl_cond} AND TimeReceived >= toDateTime({tpl_ts - 30}) AND InIfName = '' LIMIT 3) AS tpl "
        f"CROSS JOIN (SELECT number + 71 AS sw_idx FROM numbers(0, 20)) AS sw "
        f"CROSS JOIN numbers(0, 72) AS slot"
    )
    ch_query(compose_file, project, sql_lv_only)

    # 5. Quiet double-record switches (#111..#118):
    #    Akvorado's graph/line casts each bucket's COUNT(*)/interval to an integer (`int(xps)`).
    #    With 5-minute buckets (points=288 -> flows_5m0s, 300s), each 5-minute burst needs >= 300
    #    consolidated rows (1 fps) to register.
    #    - 4 burst hours (hr in 5, 10, 16, 22 — strictly inside ALL FIVE 24h windows t1..t5):
    #      300 distinct SrcAS rows/dir (600 total rows in ONE 5m bucket = 2.0 fps -> 600 counted rows/burst
    #      x 4 bursts = 2,400 counted flow records >= 1,000!), SamplingRate=2000 (3 MB L2B/row -> 900 MB/hr = EXACT 2.000 Mbps!).
    #    - 26 non-burst hours (hr in 0..29 excluding 5, 10, 16, 22 — includes hr=0..4 for 1h quickScan):
    #      12 x 5m slots with bytes_mult=5 (75 MB L2B/5m = 900 MB/hr = EXACT 2.000 Mbps!).
    sel_quiet_burst = build_select(
        "concat('203.0.113.', toString(100 + sw_idx))",
        "hr.number * 3600 + 1505 + (sp.number % 290)",
        bytes_mult=1,
        src_port_offset_sql="sp.number",
        sampling_rate_override=2000,
    )
    sql_quiet_burst = (
        f"INSERT INTO flows ({col_names}) "
        f"SELECT {sel_quiet_burst} "
        f"FROM (SELECT {col_names} FROM flows WHERE {tpl_cond} AND TimeReceived >= toDateTime({tpl_ts - 30}) LIMIT 6) AS tpl "
        f"CROSS JOIN (SELECT number + 111 AS sw_idx FROM numbers(0, 8)) AS sw "
        f"CROSS JOIN (SELECT number FROM numbers(0, 30) WHERE number IN (5, 10, 16, 22)) AS hr "
        f"CROSS JOIN numbers(0, 300) AS sp"
    )
    ch_query(compose_file, project, sql_quiet_burst)

    sel_quiet_bg = build_select(
        "concat('203.0.113.', toString(100 + sw_idx))",
        "hr.number * 3600 + slot.number * 300 + 60",
        bytes_mult=5,
    )
    sql_quiet_bg = (
        f"INSERT INTO flows ({col_names}) "
        f"SELECT {sel_quiet_bg} "
        f"FROM (SELECT {col_names} FROM flows WHERE {tpl_cond} AND TimeReceived >= toDateTime({tpl_ts - 30}) LIMIT 6) AS tpl "
        f"CROSS JOIN (SELECT number + 111 AS sw_idx FROM numbers(0, 8)) AS sw "
        f"CROSS JOIN (SELECT number FROM numbers(0, 30) WHERE number NOT IN (5, 10, 16, 22)) AS hr "
        f"CROSS JOIN numbers(0, 12) AS slot"
    )
    ch_query(compose_file, project, sql_quiet_bg)

    # 6. Ultra-quiet double-record switches (#119..#120):
    #    12 x 5m slots/hr over 30h with SamplingRate=1000, bytes_mult=5 -> 7.5 MB L2B/5m = EXACT 200 Kbps L2 per port,
    #    only 2 rows/5m bucket (< 1 fps -> 0 < 1,000 counted rows) -> tooQuiet -> #119 uses same_model, #120 stays unclear!
    sel_ultra_quiet = build_select(
        "concat('203.0.113.', toString(100 + sw_idx))",
        "hr.number * 3600 + slot.number * 300 + 60",
        bytes_mult=5,
        sampling_rate_override=1000,
    )
    sql_ultra_quiet = (
        f"INSERT INTO flows ({col_names}) "
        f"SELECT {sel_ultra_quiet} "
        f"FROM (SELECT {col_names} FROM flows WHERE {tpl_cond} AND TimeReceived >= toDateTime({tpl_ts - 30}) LIMIT 6) AS tpl "
        f"CROSS JOIN (SELECT number + 119 AS sw_idx FROM numbers(0, 2)) AS sw "
        f"CROSS JOIN numbers(0, 30) AS hr "
        f"CROSS JOIN numbers(0, 12) AS slot"
    )
    ch_query(compose_file, project, sql_ultra_quiet)

    # #091..#110 are intentionally silent (0 rows in ClickHouse).
    distinct_exps = int(ch_query(
        compose_file,
        project,
        "SELECT uniqExact(ExporterAddress) FROM flows WHERE toString(ExporterAddress) LIKE '%203.0.113.%'",
    ))
    print(f"Seeded 120-exporter fleet in ClickHouse (100 active exporters + 20 silent; observed distinct={distinct_exps}, base_ts={base_ts}).")
    if distinct_exps != 100:
        raise RuntimeError(f"Expected 100 active fleet exporters in ClickHouse, found {distinct_exps}.")


def wait_flows(
    compose_file: str,
    project: str,
    exporters: list[str],
    min_rows: int,
    timeout_s: int,
    label: str,
) -> None:
    cols = get_flows_columns(compose_file, project)
    exp_type = dict(cols)["ExporterAddress"]
    cond = " OR ".join(ip_match("ExporterAddress", exp_type, ip) for ip in exporters)
    deadline = time.monotonic() + max(1, timeout_s)
    last_cnt = 0
    while True:
        last_cnt = int(ch_query(compose_file, project, f"SELECT count() FROM flows WHERE {cond}"))
        if last_cnt >= min_rows:
            print(f"READY ClickHouse flows ({label}): {last_cnt} row(s) (expected >= {min_rows}).", flush=True)
            return
        if time.monotonic() >= deadline:
            detail = ch_query(
                compose_file,
                project,
                f"SELECT ExporterAddress, count() FROM flows WHERE {cond} GROUP BY ExporterAddress ORDER BY ExporterAddress FORMAT TabSeparated",
            )
            raise RuntimeError(
                f"Timed out after {timeout_s}s waiting for ClickHouse flows ({label}): "
                f"got {last_cnt}, expected >= {min_rows}.\n{detail}"
            )
        time.sleep(1.0)


def main() -> int:
    parser = argparse.ArgumentParser(description="ClickHouse steady-traffic & 120-exporter fleet E2E seeder")
    parser.add_argument("action", choices=["seed-s4", "fill-s4", "seed-fleet", "wait-flows"])
    parser.add_argument("--compose-file", required=True)
    parser.add_argument("--project", required=True)
    parser.add_argument("--now-ts", type=int, default=0)
    parser.add_argument("--wait-bucket-min", type=int, default=185)
    parser.add_argument("--wait-bucket-max", type=int, default=250)
    parser.add_argument("--exporters", default="", help="Comma-separated exporter IPs for wait-flows")
    parser.add_argument("--min-rows", type=int, default=1, help="Minimum expected rows for wait-flows")
    parser.add_argument("--timeout", type=int, default=30, help="Timeout seconds for wait-flows")
    parser.add_argument("--label", default="flows", help="Label for wait-flows log output")
    args = parser.parse_args()

    if args.action == "seed-s4":
        seed_s4(args.compose_file, args.project)
    elif args.action == "fill-s4":
        fill_s4_up_to_now(args.compose_file, args.project, args.wait_bucket_min, args.wait_bucket_max)
    elif args.action == "seed-fleet":
        seed_fleet(args.compose_file, args.project, args.now_ts if args.now_ts > 0 else int(time.time()))
    elif args.action == "wait-flows":
        exps = [x.strip() for x in args.exporters.split(",") if x.strip()]
        if not exps:
            raise ValueError("--exporters is required for wait-flows")
        wait_flows(args.compose_file, args.project, exps, args.min_rows, args.timeout, args.label)
    return 0


if __name__ == "__main__":
    sys.exit(main())
