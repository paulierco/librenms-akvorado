#!/usr/bin/env python3
"""
Real HTTP end-to-end verification suite for LibreNMS Akvorado (v0.39.0).

Executes A2 pre-check and A4 checks #1-#10 strictly through real HTTP requests
against the running Akvorado Console API and LibreNMS web/REST/MCP endpoints.
Failed checks are NEVER retried.
"""

from __future__ import annotations

import argparse
import html as html_lib
import http.cookiejar
import json
import os
import re
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from typing import Any


TOLERANCE_PCT = 2.0


class CheckFailure(AssertionError):
    pass


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


class LibreNmsHttpSession:
    def __init__(self, base_url: str) -> None:
        self.base_url = base_url.rstrip("/")
        self.cj = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.cj))
        self.last_csrf: str = ""

    def _extract_csrf(self, body: str) -> str:
        for pat in (
            r'<meta\s+name="csrf-token"\s+content="([^"]+)"',
            r'name="_token"\s+value="([^"]+)"',
            r'value="([^"]+)"\s+name="_token"',
        ):
            m = re.search(pat, body, re.IGNORECASE)
            if m:
                self.last_csrf = html_lib.unescape(m.group(1))
                return self.last_csrf
        return self.last_csrf

    def get(self, path: str, timeout: float = 25.0) -> tuple[int, str, float]:
        url = self.base_url + path
        req = urllib.request.Request(
            url,
            headers={
                "Accept": "text/html,application/xhtml+xml,application/json",
                "User-Agent": "librenms-akvorado-e2e/0.39.0",
            },
        )
        t0 = time.monotonic()
        try:
            with self.opener.open(req, timeout=timeout) as resp:
                body = resp.read().decode("utf-8", errors="replace")
                elapsed = time.monotonic() - t0
                self._extract_csrf(body)
                return resp.status, body, elapsed
        except urllib.error.HTTPError as err:
            body = err.read().decode("utf-8", errors="replace")
            elapsed = time.monotonic() - t0
            return err.code, body, elapsed

    def login(self, username: str, password: str) -> None:
        status, body, _ = self.get("/login")
        if status != 200:
            raise CheckFailure(f"GET /login returned HTTP {status}")
        token = self._extract_csrf(body)
        if not token:
            raise CheckFailure("Could not find CSRF token on /login page")
        payload = urllib.parse.urlencode(
            {"_token": token, "username": username, "password": password}
        ).encode("utf-8")
        req = urllib.request.Request(
            self.base_url + "/login",
            data=payload,
            headers={
                "Content-Type": "application/x-www-form-urlencoded",
                "Accept": "text/html,application/xhtml+xml",
                "Referer": self.base_url + "/login",
                "Origin": self.base_url,
            },
            method="POST",
        )
        try:
            with self.opener.open(req, timeout=25.0) as resp:
                final_url = resp.geturl()
                resp_body = resp.read().decode("utf-8", errors="replace")
                self._extract_csrf(resp_body)
                if "/login" in final_url or 'name="password"' in resp_body:
                    raise CheckFailure(f"Login failed for {username}; landed on {final_url}")
        except urllib.error.HTTPError as err:
            body_err = err.read().decode("utf-8", errors="replace")[:300]
            raise CheckFailure(f"POST /login failed for {username}: HTTP {err.code}: {body_err}")

    def post_form(
        self, path: str, fields: dict[str, str], accept_json: bool = False, timeout: float = 25.0
    ) -> tuple[int, str, float]:
        if not self.last_csrf:
            self.get("/")
        data = dict(fields)
        data["_token"] = self.last_csrf
        encoded = urllib.parse.urlencode(data).encode("utf-8")
        headers = {
            "Content-Type": "application/x-www-form-urlencoded",
            "X-CSRF-TOKEN": self.last_csrf,
            "Origin": self.base_url,
            "Referer": self.base_url + "/",
            "Accept": "application/json" if accept_json else "text/html,application/xhtml+xml",
        }
        req = urllib.request.Request(self.base_url + path, data=encoded, headers=headers, method="POST")
        t0 = time.monotonic()
        try:
            with self.opener.open(req, timeout=timeout) as resp:
                body = resp.read().decode("utf-8", errors="replace")
                elapsed = time.monotonic() - t0
                if not accept_json:
                    self._extract_csrf(body)
                return resp.status, body, elapsed
        except urllib.error.HTTPError as err:
            body = err.read().decode("utf-8", errors="replace")
            elapsed = time.monotonic() - t0
            return err.code, body, elapsed


def http_json(
    url: str,
    method: str = "GET",
    body_obj: Any = None,
    headers: dict[str, str] | None = None,
    timeout: float = 25.0,
) -> tuple[int, Any, str]:
    hdrs = {"Accept": "application/json"}
    if headers:
        hdrs.update(headers)
    raw = None
    if body_obj is not None:
        raw = json.dumps(body_obj).encode("utf-8")
        hdrs.setdefault("Content-Type", "application/json")
    req = urllib.request.Request(url, data=raw, headers=hdrs, method=method)
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            txt = resp.read().decode("utf-8", errors="replace")
            return resp.status, _try_parse_json(txt), txt
    except urllib.error.HTTPError as err:
        txt = err.read().decode("utf-8", errors="replace")
        return err.code, _try_parse_json(txt), txt


def _try_parse_json(txt: str) -> Any:
    s = txt.strip()
    if not s:
        return None
    # Handle MCP SSE wrapper if returned as text/event-stream
    if s.startswith("event:") or s.startswith("data:"):
        for line in s.splitlines():
            if line.startswith("data:"):
                payload = line[5:].strip()
                if payload:
                    try:
                        return json.loads(payload)
                    except json.JSONDecodeError:
                        pass
    try:
        return json.loads(s)
    except json.JSONDecodeError:
        return None


def parse_bitrate_to_bps(text: str) -> float:
    m = re.search(r"([0-9]+(?:\.[0-9]+)?)\s*([KMGTP]?bps)", text, re.IGNORECASE)
    if not m:
        raise CheckFailure(f"Could not parse bitrate from: {text!r}")
    val = float(m.group(1))
    unit = m.group(2).lower()
    mult = {
        "bps": 1.0,
        "kbps": 1e3,
        "mbps": 1e6,
        "gbps": 1e9,
        "tbps": 1e12,
        "pbps": 1e15,
    }[unit]
    return val * mult


def extract_page_kpi_bps(html_body: str, label: str) -> float:
    # Matches stat cards like <div class="akv-stat-label">Average ...</div><div class="akv-stat-val">123.45 Mbps</div>
    pat = re.compile(
        rf"{re.escape(label)}[^<]*</[^>]+>\s*<[^>]+>\s*([0-9]+(?:\.[0-9]+)?\s*[KMGTP]?bps)",
        re.IGNORECASE | re.DOTALL,
    )
    m = pat.search(html_body)
    if not m:
        # Fallback: locate label then next bitrate value within 300 chars
        idx = html_body.lower().find(label.lower())
        if idx == -1:
            raise CheckFailure(f"KPI label {label!r} not found in HTML")
        snippet = html_body[idx : idx + 400]
        return parse_bitrate_to_bps(snippet)
    return parse_bitrate_to_bps(m.group(1))


def pct_diff(actual: float, expected: float) -> float:
    if expected == 0:
        return 0.0 if actual == 0 else 100.0
    return 100.0 * (actual - expected) / expected


def assert_within_pct(actual: float, expected: float, tol_pct: float, desc: str) -> float:
    diff = pct_diff(actual, expected)
    if abs(diff) > tol_pct:
        raise CheckFailure(
            f"{desc}: actual={actual:,.2f}, expected={expected:,.2f}, diff={diff:+.2f}% (limit ±{tol_pct}%)"
        )
    return diff


def docker_exec(compose_file: str, project: str, service: str, cmd: list[str], user: str = "librenms") -> str:
    full = [
        "docker", "compose", "-f", compose_file, "-p", project,
        "exec", "-T", "--user", user, service,
    ] + cmd
    proc = subprocess.run(full, capture_output=True, text=True)
    if proc.returncode != 0:
        raise RuntimeError(f"docker exec failed ({proc.returncode}): {' '.join(cmd)}\nSTDERR: {proc.stderr}\nSTDOUT: {proc.stdout}")
    return proc.stdout


def read_librenms_log_size(compose_file: str, project: str) -> int:
    out = docker_exec(compose_file, project, "librenms", ["sh", "-c", "wc -c < /data/logs/librenms.log 2>/dev/null || echo 0"])
    return int(out.strip() or "0")


def read_librenms_log_since(compose_file: str, project: str, offset: int) -> str:
    out = docker_exec(
        compose_file, project, "librenms",
        ["sh", "-c", f"tail -c +{offset + 1} /data/logs/librenms.log 2>/dev/null || true"],
    )
    return out


def assert_no_php_errors(log_chunk: str, context: str) -> None:
    bad_lines = []
    for line in log_chunk.splitlines():
        if any(tok in line for tok in ("CRITICAL", "ERROR", "PHP Warning", "PHP Notice", "PHP Deprecated", "Undefined ", "TypeError", "ErrorException")):
            # Ignore expected connection-refused warnings during Akvorado-stopped test (A4 #9)
            if "akvorado-stopped" in context and "Akvorado plugin:" in line and "WARNING" in line:
                continue
            bad_lines.append(line)
    if bad_lines:
        sample = "\n".join(bad_lines[:10])
        raise CheckFailure(f"PHP errors/warnings found in librenms.log during {context}:\n{sample}")


def mcp_call(
    base_url: str,
    token: str,
    method: str,
    params: dict[str, Any] | None = None,
    protocol_version: str = "2026-07-28",
    req_id: int = 1,
) -> tuple[int, Any, str]:
    payload: dict[str, Any] = {"jsonrpc": "2.0", "id": req_id, "method": method}
    if params is not None:
        payload["params"] = params
    return http_json(
        base_url.rstrip("/") + "/api/v1/akvorado/mcp",
        method="POST",
        body_obj=payload,
        headers={
            "Authorization": f"Bearer {token}",
            "Accept": "application/json, text/event-stream",
            "MCP-Protocol-Version": protocol_version,
            "Origin": base_url.rstrip("/"),
        },
    )


def extract_mcp_structured(body: Any) -> dict[str, Any]:
    if not isinstance(body, dict) or "result" not in body:
        raise CheckFailure(f"Invalid MCP JSON-RPC response: {body!r}")
    res = body["result"]
    if isinstance(res.get("structuredContent"), dict):
        return res["structuredContent"]
    content = res.get("content", [])
    if isinstance(content, list) and content and isinstance(content[0], dict):
        txt = content[0].get("text", "")
        parsed = _try_parse_json(txt)
        if isinstance(parsed, dict):
            return parsed
    raise CheckFailure(f"MCP result has no structured JSON content: {res!r}")


def run_main_phase(args: argparse.Namespace) -> dict[str, Any]:
    with open(args.manifest, encoding="utf-8") as fh:
        manifest = json.load(fh)
    with open(args.seed_json, encoding="utf-8") as fh:
        seed = json.load(fh)

    results: list[dict[str, Any]] = []
    traffic_report: list[dict[str, Any]] = []

    def record(name: str, ok: bool, detail: str) -> None:
        tag = "PASS" if ok else "FAIL"
        print(f"{tag} {name}: {detail}", flush=True)
        results.append({"name": name, "ok": ok, "detail": detail})
        if not ok:
            raise CheckFailure(f"{name}: {detail}")

    fixed_start = int(manifest["fixed_start_ts"])
    fixed_end = int(manifest["fixed_end_ts"])
    win_sec = int(manifest["fixed_window_seconds"])
    start_iso = time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime(fixed_start))
    end_iso = time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime(fixed_end))

    s1 = seed["devices"]["S1"]
    s2 = seed["devices"]["S2"]
    s3 = seed["devices"]["S3"]
    admin_token = seed["users"]["admin"]["token"]
    restricted_token = seed["users"]["restricted"]["token"]

    # -------------------------------------------------------------------------
    # A2 PRE-CHECK: Directly confirm in Akvorado API that Input=0 -> InIfName=""
    # -------------------------------------------------------------------------
    code, akv_data, raw = http_json(
        args.akvorado_url.rstrip("/") + "/api/v0/console/graph/line",
        method="POST",
        body_obj={
            "start": start_iso,
            "end": end_iso,
            "filter": 'ExporterAddress = 192.0.2.12 AND InIfName = ""',
            "dimensions": [],
            "limit": 1,
            "limitType": "avg",
            "units": "l3bps",
            "points": 60,
        },
    )
    if code != 200 or not isinstance(akv_data, dict) or not akv_data.get("average"):
        record("A2 InIfName empty pre-check", False, f"HTTP {code}, body={raw[:300]}")
    akv_avg_bps = float(akv_data["average"][0])
    akv_bytes = akv_avg_bps * win_sec / 8.0
    expected_s2_leaving = float(manifest["switches"]["S2"]["leaving_l3_bytes"])
    diff_pre = assert_within_pct(akv_bytes, expected_s2_leaving, TOLERANCE_PCT, "A2 Akvorado InIfName='' leaving total")
    record(
        "A2 InIfName empty pre-check",
        True,
        f'Akvorado returned {akv_bytes:,.0f} L3B for Input=0 (InIfName="") vs {expected_s2_leaving:,.0f} L3B sent ({diff_pre:+.2f}%)',
    )

    # Log in as admin via real HTTP /login
    admin_sess = LibreNmsHttpSession(args.librenms_url)
    admin_sess.login("e2e-admin", args.admin_password)

    # -------------------------------------------------------------------------
    # A4 #10: Confirm settings saved in v0.37.0 survived upgrade to PR version
    # -------------------------------------------------------------------------
    st_set, body_set, _ = admin_sess.get("/plugin/settings/akvorado-flow")
    if st_set != 200 or "UpgradePreservedSvc" not in body_set or "http://akvorado-console:8080" not in body_set:
        record("A4 #10 Upgrade settings preserved", False, f"HTTP {st_set}; settings missing expected v0.37.0 values")
    record("A4 #10 Upgrade settings preserved", True, "Settings saved under v0.37.0 (URL, exporter map, record modes, UpgradePreservedSvc) remain active after upgrade")

    # -------------------------------------------------------------------------
    # A4 #1: All 8 pages open HTTP 200 with zero PHP errors/warnings in logs
    # -------------------------------------------------------------------------
    log_offset = read_librenms_log_size(args.compose_file, args.project)
    a4_pages = [
        ("Device page", f"/device/{s1['device_id']}/akvorado?start={fixed_start}&end={fixed_end}", "s1-ingress.example.net"),
        ("Top talkers", "/plugin/akvorado/top-talkers", "Top Talkers"),
        ("Conversations (device)", f"/device/{s1['device_id']}/akvorado?start={fixed_start}&end={fixed_end}&tab=conversations", "198.51.100.11"),
        ("Exporter Health", "/plugin/akvorado/health", "Exporter Health"),
        ("Exporters", "/plugin/akvorado/exporters", "s1-ingress.example.net"),
        ("Site Overview", "/plugin/akvorado/overview", "E2E Lab"),
        ("IP Investigator", f"/plugin/akvorado/ip-investigator?q=198.51.100.11&start={fixed_start}&end={fixed_end}", "198.51.100.11"),
        ("Flow diagnostics", f"/device/{s1['device_id']}/akvorado?section=diagnostics", "Flow diagnostics"),
    ]
    page_bodies: dict[str, str] = {}
    for label, path, marker in a4_pages:
        st, body, elapsed = admin_sess.get(path)
        if st != 200:
            record(f"A4 #1 {label}", False, f"GET {path} returned HTTP {st}")
        if marker.lower() not in body.lower():
            record(f"A4 #1 {label}", False, f"GET {path} missing marker {marker!r}")
        page_bodies[label] = body
    assert_no_php_errors(read_librenms_log_since(args.compose_file, args.project, log_offset), "A4 #1 pages")
    record("A4 #1 All 8 pages open cleanly", True, f"All {len(a4_pages)} pages returned HTTP 200 with zero PHP errors/warnings in librenms.log")

    # -------------------------------------------------------------------------
    # A4 #2: S1 totals equal traffic sent (within 2%)
    # -------------------------------------------------------------------------
    st_r, s1_rest, raw_s1 = http_json(
        f"{args.librenms_url}/api/v1/akvorado/traffic?device_id={s1['device_id']}&start={fixed_start}&end={fixed_end}",
        headers={"Authorization": f"Bearer {admin_token}"},
    )
    if st_r != 200 or not isinstance(s1_rest, dict):
        record("A4 #2 S1 totals", False, f"REST traffic returned HTTP {st_r}: {raw_s1[:250]}")
    s1_avg_bps = float(s1_rest["data"]["line"]["avg"])
    s1_shown_bytes = s1_avg_bps * win_sec / 8.0
    s1_sent_bytes = float(manifest["switches"]["S1"]["all_l3_bytes"])
    s1_diff = assert_within_pct(s1_shown_bytes, s1_sent_bytes, TOLERANCE_PCT, "A4 #2 S1 L3 total bytes")
    s1_page_bps = extract_page_kpi_bps(page_bodies["Device page"], "Average")
    assert_within_pct(s1_page_bps, s1_avg_bps, 0.5, "A4 #2 S1 page KPI vs REST avg")
    traffic_report.append({
        "switch": "S1 (ingress only)", "mode": "All records",
        "sent_bytes": int(s1_sent_bytes), "shown_bytes": int(round(s1_shown_bytes)),
        "diff_pct": round(s1_diff, 2), "avg_bps": round(s1_avg_bps, 1),
    })
    record("A4 #2 S1 totals match sent", True, f"sent={s1_sent_bytes:,.0f} L3B, shown={s1_shown_bytes:,.0f} L3B ({s1_diff:+.2f}%)")

    # -------------------------------------------------------------------------
    # A4 #3: S2 with All records (~2x), Leaving only (1x), Entering only (1x)
    # -------------------------------------------------------------------------
    s2_true_bytes = float(manifest["switches"]["S2"]["leaving_l3_bytes"])
    s2_all_expected = float(manifest["switches"]["S2"]["all_l3_bytes"])
    s2_entering_expected = float(manifest["switches"]["S2"]["entering_l3_bytes"])

    def measure_s2(mode_label: str, expected_bytes: float, expected_badge: str | None) -> None:
        st_p, body_p, _ = admin_sess.get(f"/device/{s2['device_id']}/akvorado?start={fixed_start}&end={fixed_end}")
        if st_p != 200:
            raise CheckFailure(f"S2 page ({mode_label}) HTTP {st_p}")
        if expected_badge and expected_badge not in body_p:
            raise CheckFailure(f"S2 page ({mode_label}) missing badge {expected_badge!r}")
        st_api, api_d, api_raw = http_json(
            f"{args.librenms_url}/api/v1/akvorado/traffic?device_id={s2['device_id']}&start={fixed_start}&end={fixed_end}",
            headers={"Authorization": f"Bearer {admin_token}"},
        )
        if st_api != 200 or not isinstance(api_d, dict):
            raise CheckFailure(f"S2 REST ({mode_label}) HTTP {st_api}: {api_raw[:250]}")
        avg_bps = float(api_d["data"]["line"]["avg"])
        shown_bytes = avg_bps * win_sec / 8.0
        diff = assert_within_pct(shown_bytes, expected_bytes, TOLERANCE_PCT, f"A4 #3 S2 ({mode_label})")
        page_bps = extract_page_kpi_bps(body_p, "Average")
        assert_within_pct(page_bps, avg_bps, 0.5, f"A4 #3 S2 ({mode_label}) page KPI vs REST")
        traffic_report.append({
            "switch": "S2 (double records)", "mode": mode_label,
            "sent_bytes": int(s2_true_bytes), "shown_bytes": int(round(shown_bytes)),
            "diff_pct": round(diff, 2), "avg_bps": round(avg_bps, 1),
        })

    # All records (should be ~2x real traffic)
    measure_s2("All records", s2_all_expected, None)

    # Switch to Leaving only via real HTTP POST
    st_m, _, _ = admin_sess.post_form(
        "/plugin/akvorado/exporter-record-mode",
        {"device_id": str(s2["device_id"]), "mode": "leaving"},
    )
    if st_m not in (200, 302):
        record("A4 #3 S2 Leaving only", False, f"POST exporter-record-mode(leaving) returned HTTP {st_m}")
    measure_s2("Leaving only", s2_true_bytes, "Counting traffic leaving the switch")

    # Switch to Entering only via real HTTP POST
    st_m2, _, _ = admin_sess.post_form(
        "/plugin/akvorado/exporter-record-mode",
        {"device_id": str(s2["device_id"]), "mode": "entering"},
    )
    if st_m2 not in (200, 302):
        record("A4 #3 S2 Entering only", False, f"POST exporter-record-mode(entering) returned HTTP {st_m2}")
    measure_s2("Entering only", s2_entering_expected, "Counting traffic entering the switch")

    # Restore S2 to Leaving only (recommended) or All records
    admin_sess.post_form("/plugin/akvorado/exporter-record-mode", {"device_id": str(s2["device_id"]), "mode": "all"})
    record("A4 #3 S2 All (~2x) / Leaving (1x) / Entering (1x)", True, "S2 All=2x, Leaving=1x, Entering=1x all within ±2% of sent bytes")

    # -------------------------------------------------------------------------
    # A4 #4: Double-counting check recommends Leaving only for S2, clean for S1
    # -------------------------------------------------------------------------
    st_dc2, body_dc2, _ = admin_sess.get(f"/device/{s2['device_id']}/akvorado?section=diagnostics&check_double_counting=1")
    if st_dc2 != 200 or "Recommend: Leaving only" not in body_dc2:
        record("A4 #4 Double-counting check S2", False, f"HTTP {st_dc2}; expected 'Recommend: Leaving only'")
    st_dc1, body_dc1, _ = admin_sess.get(f"/device/{s1['device_id']}/akvorado?section=diagnostics&check_double_counting=1")
    if st_dc1 != 200 or "double counting was not detected" not in body_dc1.lower():
        record("A4 #4 Double-counting check S1", False, f"HTTP {st_dc1}; expected 'double counting was not detected'")
    record("A4 #4 Double-counting check", True, "S2 recommends 'Leaving only'; S1 reports 'double counting was not detected'")

    # -------------------------------------------------------------------------
    # A4 #5: S3 LAG with ports_stack vs without ports_stack
    # -------------------------------------------------------------------------
    s3_lag_pid = s3["ports"]["0/4"]
    st_s3, body_s3, _ = admin_sess.get(f"/device/{s3['device_id']}/akvorado?start={fixed_start}&end={fixed_end}")
    if st_s3 != 200 or "LAG 4" not in body_s3:
        record("A4 #5 S3 LAG display", False, f"HTTP {st_s3}; expected 'LAG 4' on S3 device page")
    st_s3p, body_s3p, _ = admin_sess.get(
        f"/device/{s3['device_id']}/akvorado?port={s3_lag_pid}&lag_members=1&start={fixed_start}&end={fixed_end}"
    )
    if st_s3p != 200 or "1/1/23" not in body_s3p or "2/1/23" not in body_s3p:
        record("A4 #5 S3 LAG members", False, f"HTTP {st_s3p}; expected 1/1/23 and 2/1/23 members on S3 LAG page")

    st_s3r, s3_rest, raw_s3 = http_json(
        f"{args.librenms_url}/api/v1/akvorado/traffic?device_id={s3['device_id']}&port_id={s3_lag_pid}&lag_members=1&start={fixed_start}&end={fixed_end}",
        headers={"Authorization": f"Bearer {admin_token}"},
    )
    if st_s3r != 200 or not isinstance(s3_rest, dict):
        record("A4 #5 S3 LAG total", False, f"REST S3 LAG returned HTTP {st_s3r}: {raw_s3[:250]}")
    s3_out_bps = float(s3_rest["data"]["traffic_out"]["avg"])
    s3_shown_bytes = s3_out_bps * win_sec / 8.0
    s3_sent_bytes = float(manifest["switches"]["S3"]["all_l3_bytes"])
    s3_diff = assert_within_pct(s3_shown_bytes, s3_sent_bytes, TOLERANCE_PCT, "A4 #5 S3 LAG Out L3 total")
    traffic_report.append({
        "switch": "S3 (LAG 0/4 + members)", "mode": "LAG members included",
        "sent_bytes": int(s3_sent_bytes), "shown_bytes": int(round(s3_shown_bytes)),
        "diff_pct": round(s3_diff, 2), "avg_bps": round(s3_out_bps, 1),
    })

    # Same test WITHOUT ports_stack rows: must show original names and NO guessed "LAG 4"
    docker_exec(args.compose_file, args.project, "librenms", ["php", "/src/e2e/seed_librenms.php", "set-s3-stack", "0"])
    try:
        st_s3_no, body_s3_no, _ = admin_sess.get(f"/device/{s3['device_id']}/akvorado?start={fixed_start}&end={fixed_end}")
        if st_s3_no != 200 or "LAG 4" in body_s3_no:
            record("A4 #5 S3 without ports_stack", False, f"HTTP {st_s3_no}; guessed 'LAG 4' appeared without ports_stack")
        if "1/1/23" not in body_s3_no or "2/1/23" not in body_s3_no:
            record("A4 #5 S3 without ports_stack", False, "Original port names 1/1/23 / 2/1/23 missing without ports_stack")
        st_s3p_no, body_s3p_no, _ = admin_sess.get(
            f"/device/{s3['device_id']}/akvorado?port={s3_lag_pid}&start={fixed_start}&end={fixed_end}"
        )
        if st_s3p_no != 200 or "No LAG-member mapping is available" not in body_s3p_no:
            record("A4 #5 S3 LAG port without ports_stack", False, "Expected unknown LAG notice when ports_stack removed")
    finally:
        docker_exec(args.compose_file, args.project, "librenms", ["php", "/src/e2e/seed_librenms.php", "set-s3-stack", "1"])

    record("A4 #5 S3 LAG with and without ports_stack", True, f"With stack: LAG 4 + members (total {s3_diff:+.2f}%); without stack: original port names, no guessed LAG")

    # -------------------------------------------------------------------------
    # A4 #6: Custom port name add, rename, remove immediately visible on pages
    # -------------------------------------------------------------------------
    st_add, body_add, _ = admin_sess.post_form(
        "/plugin/akvorado/port-names",
        {"protocol": "TCP", "port": "8443", "name": "E2E-Custom-App"},
        accept_json=True,
    )
    if st_add != 200:
        record("A4 #6 Add port name", False, f"HTTP {st_add}: {body_add[:250]}")
    _, pg_after_add, _ = admin_sess.get(f"/device/{s1['device_id']}/akvorado?start={fixed_start}&end={fixed_end}")
    if "E2E-Custom-App" not in pg_after_add:
        record("A4 #6 Add port name", False, "E2E-Custom-App did not appear immediately on S1 device page")

    st_ren, body_ren, _ = admin_sess.post_form(
        "/plugin/akvorado/port-names/update",
        {
            "protocol": "TCP",
            "display_protocol": "TCP",
            "port": "8443",
            "old_name": "E2E-Custom-App",
            "name": "E2E-Renamed-App",
        },
        accept_json=True,
    )
    if st_ren != 200:
        record("A4 #6 Rename port name", False, f"HTTP {st_ren}: {body_ren[:250]}")
    _, pg_after_ren, _ = admin_sess.get(f"/device/{s1['device_id']}/akvorado?start={fixed_start}&end={fixed_end}")
    if "E2E-Renamed-App" not in pg_after_ren or "E2E-Custom-App" in pg_after_ren:
        record("A4 #6 Rename port name", False, "E2E-Renamed-App not reflected immediately on S1 device page")

    st_del, body_del, _ = admin_sess.post_form(
        "/plugin/akvorado/port-names/delete",
        {
            "protocol": "TCP",
            "display_protocol": "TCP",
            "port": "8443",
            "old_name": "E2E-Renamed-App",
        },
        accept_json=True,
    )
    if st_del != 200:
        record("A4 #6 Remove port name", False, f"HTTP {st_del}: {body_del[:250]}")
    _, pg_after_del, _ = admin_sess.get(f"/device/{s1['device_id']}/akvorado?start={fixed_start}&end={fixed_end}")
    if "E2E-Renamed-App" in pg_after_del:
        record("A4 #6 Remove port name", False, "E2E-Renamed-App still shown after deletion")
    record("A4 #6 Custom port name add/rename/remove", True, "Add, rename, and remove reflected immediately on cached pages")

    # -------------------------------------------------------------------------
    # A4 #7: REST and MCP return the same numbers as the pages
    # -------------------------------------------------------------------------
    # Confirm MCP is 404 by default (mcp_enabled=false)
    st_off, _, _ = mcp_call(args.librenms_url, admin_token, "tools/list", {})
    if st_off != 404:
        record("A4 #7 MCP disabled by default", False, f"Expected HTTP 404 with mcp_enabled=false, got {st_off}")

    docker_exec(args.compose_file, args.project, "librenms", ["php", "/src/e2e/seed_librenms.php", "enable-mcp"])

    # Older initialize handshake (2025-11-25)
    st_init, body_init, raw_init = mcp_call(
        args.librenms_url,
        admin_token,
        "initialize",
        {
            "protocolVersion": "2025-11-25",
            "capabilities": {},
            "clientInfo": {"name": "e2e-test", "version": "0.39.0"},
        },
        protocol_version="2025-11-25",
    )
    if st_init != 200 or not isinstance(body_init, dict) or "result" not in body_init:
        record("A4 #7 MCP initialize", False, f"HTTP {st_init}: {raw_init[:300]}")

    # Stateless 2026-07-28 get_traffic vs REST vs page
    st_mt, body_mt, raw_mt = mcp_call(
        args.librenms_url,
        admin_token,
        "tools/call",
        {
            "name": "get_traffic",
            "arguments": {
                "device_id": s1["device_id"],
                "start": start_iso,
                "end": end_iso,
                "metric": "l3bps",
            },
        },
    )
    if st_mt != 200:
        record("A4 #7 MCP get_traffic", False, f"HTTP {st_mt}: {raw_mt[:300]}")
    mcp_traffic = extract_mcp_structured(body_mt)
    mcp_s1_avg = float(mcp_traffic["device_traffic"]["avg_l3_bps"])
    assert_within_pct(mcp_s1_avg, s1_avg_bps, 0.1, "A4 #7 MCP vs REST S1 avg_l3_bps")
    assert_within_pct(mcp_s1_avg, s1_page_bps, 0.5, "A4 #7 MCP vs Page S1 avg_l3_bps")

    # Stateless 2026-07-28 get_conversations vs REST
    st_mc, body_mc, raw_mc = mcp_call(
        args.librenms_url,
        admin_token,
        "tools/call",
        {
            "name": "get_conversations",
            "arguments": {"device_id": s1["device_id"], "start": start_iso, "end": end_iso},
        },
    )
    if st_mc != 200:
        record("A4 #7 MCP get_conversations", False, f"HTTP {st_mc}: {raw_mc[:300]}")
    mcp_convs = extract_mcp_structured(body_mc)
    if not mcp_convs.get("conversations"):
        record("A4 #7 MCP get_conversations", False, "MCP returned zero conversations for S1")
    st_rc, rest_convs, _ = http_json(
        f"{args.librenms_url}/api/v1/akvorado/conversations?device_id={s1['device_id']}&start={fixed_start}&end={fixed_end}",
        headers={"Authorization": f"Bearer {admin_token}"},
    )
    if st_rc != 200 or not rest_convs.get("data", {}).get("conversations"):
        record("A4 #7 REST conversations", False, f"HTTP {st_rc}")
    mcp_top_bps = float(mcp_convs["conversations"][0]["avg_l3_bps"])
    rest_top_bps = float(rest_convs["data"]["conversations"][0]["bps"])
    assert_within_pct(mcp_top_bps, rest_top_bps, 0.1, "A4 #7 MCP vs REST top conversation bps")
    record(
        "A4 #7 REST and MCP parity",
        True,
        f"Page ({s1_page_bps/1e6:.2f} Mbps), REST ({s1_avg_bps/1e6:.2f} Mbps), and MCP ({mcp_s1_avg/1e6:.2f} Mbps) agree",
    )

    # -------------------------------------------------------------------------
    # A4 #8: Restricted user (S1-only) NEVER sees S2 or S3 in pages, REST, or MCP
    # -------------------------------------------------------------------------
    s1_sess = LibreNmsHttpSession(args.librenms_url)
    s1_sess.login("e2e-s1only", args.restricted_password)

    forbidden_tokens = ("s2-double.example.net", "s3-lag.example.net", "192.0.2.12", "192.0.2.13")

    st_ok1, body_ok1, _ = s1_sess.get(f"/device/{s1['device_id']}/akvorado?start={fixed_start}&end={fixed_end}")
    if st_ok1 != 200 or "s1-ingress.example.net" not in body_ok1:
        record("A4 #8 Restricted user S1 access", False, f"S1-only user could not open S1 page (HTTP {st_ok1})")

    for forbidden_dev in (s2, s3):
        st_deny, _, _ = s1_sess.get(f"/device/{forbidden_dev['device_id']}/akvorado")
        if st_deny not in (403, 404):
            record("A4 #8 Restricted user web deny", False, f"Expected 403/404 for {forbidden_dev['hostname']}, got {st_deny}")

    for fleet_path in (
        "/plugin/akvorado/overview",
        "/plugin/akvorado/top-talkers",
        "/plugin/akvorado/health",
        "/plugin/akvorado/exporters",
        f"/plugin/akvorado/ip-investigator?q=198.51.100.12&start={fixed_start}&end={fixed_end}",
    ):
        st_f, body_f, _ = s1_sess.get(fleet_path)
        if st_f != 200:
            record("A4 #8 Restricted user fleet page", False, f"GET {fleet_path} returned HTTP {st_f}")
        for tok in forbidden_tokens:
            if tok in body_f:
                record("A4 #8 Restricted user web leak", False, f"Leak of {tok!r} on {fleet_path}")

    # REST isolation
    for forbidden_dev in (s2, s3):
        st_rd, _, _ = http_json(
            f"{args.librenms_url}/api/v1/akvorado/traffic?device_id={forbidden_dev['device_id']}&start={fixed_start}&end={fixed_end}",
            headers={"Authorization": f"Bearer {restricted_token}"},
        )
        if st_rd not in (403, 404):
            record("A4 #8 Restricted REST deny", False, f"Expected 403/404 for {forbidden_dev['hostname']}, got {st_rd}")
    for rest_fleet in (
        "/api/v1/akvorado/exporters",
        "/api/v1/akvorado/top-talkers",
        f"/api/v1/akvorado/ip-investigation?q=198.51.100.12&start={fixed_start}&end={fixed_end}",
    ):
        st_rf, _, raw_rf = http_json(args.librenms_url + rest_fleet, headers={"Authorization": f"Bearer {restricted_token}"})
        if st_rf != 200:
            record("A4 #8 Restricted REST fleet", False, f"GET {rest_fleet} returned HTTP {st_rf}")
        for tok in forbidden_tokens:
            if tok in raw_rf:
                record("A4 #8 Restricted REST leak", False, f"Leak of {tok!r} on {rest_fleet}")

    # MCP isolation (including identical error message for forbidden vs nonexistent device)
    st_mf, body_mf, raw_mf = mcp_call(
        args.librenms_url, restricted_token, "tools/call", {"name": "find_devices_and_ports", "arguments": {}}
    )
    if st_mf != 200:
        record("A4 #8 Restricted MCP find", False, f"HTTP {st_mf}: {raw_mf[:250]}")
    for tok in forbidden_tokens:
        if tok in raw_mf:
            record("A4 #8 Restricted MCP leak", False, f"Leak of {tok!r} in MCP find_devices_and_ports")
    _, body_m_s2, raw_m_s2 = mcp_call(
        args.librenms_url, restricted_token, "tools/call",
        {"name": "get_traffic", "arguments": {"device_id": s2["device_id"]}},
    )
    _, body_m_999, raw_m_999 = mcp_call(
        args.librenms_url, restricted_token, "tools/call",
        {"name": "get_traffic", "arguments": {"device_id": 999999}},
    )
    msg_s2 = json.dumps(body_m_s2.get("result", {}).get("content", [])) if isinstance(body_m_s2, dict) else raw_m_s2
    msg_999 = json.dumps(body_m_999.get("result", {}).get("content", [])) if isinstance(body_m_999, dict) else raw_m_999
    if not body_m_s2.get("result", {}).get("isError") or msg_s2 != msg_999:
        record("A4 #8 Restricted MCP uniform error", False, f"Forbidden S2 error ({msg_s2}) != nonexistent error ({msg_999})")
    _, _, raw_mh = mcp_call(
        args.librenms_url, restricted_token, "tools/call", {"name": "get_exporter_health", "arguments": {}}
    )
    for tok in forbidden_tokens:
        if tok in raw_mh:
            record("A4 #8 Restricted MCP health leak", False, f"Leak of {tok!r} in MCP get_exporter_health")

    assert_no_php_errors(read_librenms_log_since(args.compose_file, args.project, log_offset), "A4 #2-#8")
    record("A4 #8 Restricted user isolation", True, "S1-only user cannot see S2 or S3 across web pages, REST API, or MCP")

    return {"results": results, "traffic_report": traffic_report}


def run_stopped_phase(args: argparse.Namespace) -> dict[str, Any]:
    with open(args.manifest, encoding="utf-8") as fh:
        manifest = json.load(fh)
    with open(args.seed_json, encoding="utf-8") as fh:
        seed = json.load(fh)

    s1 = seed["devices"]["S1"]
    fixed_start = int(manifest["fixed_start_ts"])
    fixed_end = int(manifest["fixed_end_ts"])

    admin_sess = LibreNmsHttpSession(args.librenms_url)
    admin_sess.login("e2e-admin", args.admin_password)

    log_offset = read_librenms_log_size(args.compose_file, args.project)
    pages = [
        ("Device page", f"/device/{s1['device_id']}/akvorado?start={fixed_start}&end={fixed_end}"),
        ("Top talkers", "/plugin/akvorado/top-talkers"),
        ("Exporter Health", "/plugin/akvorado/health"),
        ("Exporters", "/plugin/akvorado/exporters"),
        ("Site Overview", "/plugin/akvorado/overview"),
        ("IP Investigator", f"/plugin/akvorado/ip-investigator?q=198.51.100.11&start={fixed_start}&end={fixed_end}"),
        ("Flow diagnostics", f"/device/{s1['device_id']}/akvorado?section=diagnostics"),
    ]
    error_markers = ("unavailable", "unreachable", "could not", "failed", "error", "timed out", "unverified", "not reachable", "offline")

    timings: list[str] = []
    for label, path in pages:
        st, body, elapsed = admin_sess.get(path, timeout=20.0)
        if st != 200:
            raise CheckFailure(f"A4 #9 {label} returned HTTP {st} with Akvorado stopped")
        if elapsed >= 15.0:
            raise CheckFailure(f"A4 #9 {label} took {elapsed:.2f}s (must be < 15s)")
        lower = body.lower()
        if not any(m in lower for m in error_markers):
            raise CheckFailure(f"A4 #9 {label} did not show a clear unavailable/error message with Akvorado stopped")
        # Never show 0 bps in a main KPI stat card as if it were a real measurement
        if re.search(r'<div[^>]*class="[^"]*akv-stat-val[^"]*"[^>]*>\s*0(?:\.00)?\s*bps\s*<', body, re.IGNORECASE):
            raise CheckFailure(f"A4 #9 {label} showed fake '0 bps' KPI with Akvorado stopped")
        timings.append(f"{label}={elapsed:.2f}s")

    assert_no_php_errors(read_librenms_log_since(args.compose_file, args.project, log_offset), "akvorado-stopped")
    print("PASS A4 #9 Akvorado stopped (<15s, clear error, no fake 0): " + ", ".join(timings), flush=True)
    return {"timings": timings}


def main() -> int:
    parser = argparse.ArgumentParser(description="Run real HTTP E2E assertions against LibreNMS + Akvorado")
    parser.add_argument("--phase", choices=["main", "akvorado-stopped"], required=True)
    parser.add_argument("--librenms-url", required=True)
    parser.add_argument("--akvorado-url", required=True)
    parser.add_argument("--manifest", required=True)
    parser.add_argument("--seed-json", required=True)
    parser.add_argument("--admin-password", required=True)
    parser.add_argument("--restricted-password", required=True)
    parser.add_argument("--compose-file", required=True)
    parser.add_argument("--project", required=True)
    parser.add_argument("--report-out", default="")
    args = parser.parse_args()

    try:
        if args.phase == "main":
            out = run_main_phase(args)
        else:
            out = run_stopped_phase(args)
        if args.report_out:
            with open(args.report_out, "w", encoding="utf-8") as fh:
                json.dump(out, fh, indent=2)
        return 0
    except Exception as exc:
        print(f"FAIL E2E ({args.phase}): {exc}", file=sys.stderr, flush=True)
        return 1


if __name__ == "__main__":
    sys.exit(main())
