#!/usr/bin/env python3
"""Markdown report builder for the real Akvorado + LibreNMS E2E suite (v0.40.0)."""

from __future__ import annotations

import json
import sys
from typing import Any


def _load_json(path: str) -> Any:
    with open(path, encoding="utf-8") as fh:
        return json.load(fh)


def cmd_json_field(path: str, dotted_key: str) -> None:
    obj = _load_json(path)
    for part in dotted_key.split("."):
        obj = obj[part]
    print(obj)


def cmd_traffic_and_header(report_path: str, librenms_tag: str, akvorado_tag: str) -> None:
    report = _load_json(report_path)
    print(f"### Real E2E Traffic Verification (LibreNMS `{librenms_tag}` + Akvorado `{akvorado_tag}`)")
    print("")
    print("| Switch | Record mode | Sent L3 bytes | Shown L3 bytes | Diff | Shown avg L3 |")
    print("|---|---|---:|---:|---:|---:|")
    for row in report.get("traffic_report", []):
        switch = row["switch"]
        mode = row["mode"]
        sent_bytes = int(row["sent_bytes"])
        shown_bytes = int(row["shown_bytes"])
        diff_pct = float(row["diff_pct"])
        avg_mbps = float(row["avg_bps"]) / 1e6
        print(f"| {switch} | {mode} | {sent_bytes:,} | {shown_bytes:,} | {diff_pct:+.2f}% | {avg_mbps:.2f} Mbps |")
    print("")
    if report.get("page_accuracy"):
        print("### Per-Page Average Accuracy (±0.5% tolerance)")
        print("")
        print("| Page / Check | Expected | Shown | Diff | Result |")
        print("|---|---:|---:|---:|---|")
        for row in report["page_accuracy"]:
            exp_mbps = float(row.get("expected", row.get("expected_bps", 0.0))) / 1e6
            act_mbps = float(row.get("actual", row.get("shown_bps", 0.0))) / 1e6
            diff_pct = float(row["diff_pct"])
            status = "PASS" if row.get("ok") else "FAIL"
            print(f"| {row['page']} | {exp_mbps:.2f} Mbps | {act_mbps:.2f} Mbps | {diff_pct:+.2f}% | {status} |")
        print("")
    print("### A6 Speed Report (measure only — empty cache vs warm cache)")
    print("")
    print(
        "| Page / Tool | Empty cache: Akvorado reqs | Empty cache: DB queries | Empty cache: Load time "
        "| Warm cache: Akvorado reqs | Warm cache: DB queries | Warm cache: Load time |"
    )
    print("|---|---:|---:|---:|---:|---:|---:|")


def _format_speed_row(label: str, cold: dict[str, Any], warm: dict[str, Any]) -> str:
    return (
        f"| {label} | {cold['akvorado_requests']} | {cold['db_queries']} | {cold['load_ms']} ms "
        f"| {warm['akvorado_requests']} | {warm['db_queries']} | {warm['load_ms']} ms |"
    )


def cmd_speed_row(label: str, cold_json: str, warm_json: str) -> None:
    cold = json.loads(cold_json)
    warm = json.loads(warm_json)
    print(_format_speed_row(label, cold, warm))


def cmd_mcp_rows(q_cold_json: str, q_warm_json: str, a_cold_json: str, a_warm_json: str) -> None:
    rows = [
        (
            'MCP find_devices_and_ports (200 devs / 10k ports, query="Uplink", limit=25)',
            json.loads(q_cold_json),
            json.loads(q_warm_json),
        ),
        (
            "MCP find_devices_and_ports (200 devs / 10k ports, unfiltered, limit=25)",
            json.loads(a_cold_json),
            json.loads(a_warm_json),
        ),
    ]
    for label, cold, warm in rows:
        print(_format_speed_row(label, cold, warm))


def main(argv: list[str]) -> int:
    if len(argv) < 2:
        print("Usage: report.py {json-field|traffic-header|speed-row|mcp-rows} ...", file=sys.stderr)
        return 1
    cmd = argv[1]
    if cmd == "json-field" and len(argv) == 4:
        cmd_json_field(argv[2], argv[3])
        return 0
    if cmd == "traffic-header" and len(argv) == 5:
        cmd_traffic_and_header(argv[2], argv[3], argv[4])
        return 0
    if cmd == "speed-row" and len(argv) == 5:
        cmd_speed_row(argv[2], argv[3], argv[4])
        return 0
    if cmd == "mcp-rows" and len(argv) == 6:
        cmd_mcp_rows(argv[2], argv[3], argv[4], argv[5])
        return 0
    print(f"Invalid arguments for report.py: {argv[1:]}", file=sys.stderr)
    return 1


if __name__ == "__main__":
    sys.exit(main(sys.argv))
