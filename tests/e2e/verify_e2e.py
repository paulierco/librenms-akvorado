#!/usr/bin/env python3
"""
Real HTTP end-to-end verification suite for LibreNMS Akvorado (v0.39.1).

Executes A2 pre-check and A4 checks #1-#10 strictly through real HTTP requests
against the running Akvorado Console API and LibreNMS web/REST/MCP endpoints.
Failed checks are NEVER retried.
"""

from __future__ import annotations

import argparse
import html as html_lib
from html.parser import HTMLParser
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


TOLERANCE_PCT = 0.5
ZERO_METRIC_RE = re.compile(
    r"(?<![0-9.])0(?:\.0+)?\s*(?:[KMGTP]?bps|pps|fps|B|KB|MB|GB|TB)\b",
    re.IGNORECASE,
)


class CheckFailure(AssertionError):
    pass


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
                "User-Agent": "librenms-akvorado-e2e/0.39.1",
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
            snippet = visible_html_text(body)[:240]
            raise CheckFailure(f"Could not find CSRF token on /login page (body={snippet!r})")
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


def strip_non_visible_html(html_body: str) -> str:
    """Remove HTML comments, <script>...</script>, and <style>...</style> blocks."""
    cleaned = re.sub(r"<!--.*?-->", " ", html_body, flags=re.DOTALL)
    cleaned = re.sub(r"<script\b[^>]*>.*?</script>", " ", cleaned, flags=re.IGNORECASE | re.DOTALL)
    cleaned = re.sub(r"<style\b[^>]*>.*?</style>", " ", cleaned, flags=re.IGNORECASE | re.DOTALL)
    return cleaned


def visible_html_text(html_body: str) -> str:
    cleaned = strip_non_visible_html(html_body)
    text = re.sub(r"<[^>]+>", " ", cleaned)
    text = html_lib.unescape(text)
    return re.sub(r"\s+", " ", text).strip()


class _MetricAndTableParser(HTMLParser):
    """Extract KPI card text and table tbody rows from cleaned HTML."""

    KPI_CLASSES = ("akv-stat-value", "akv-stat-val", "akv-ov-kpi-val", "akv-ov-val", "akv-inv-kpi-val")

    def __init__(self) -> None:
        super().__init__(convert_charrefs=True)
        self.kpi_values: list[tuple[str, str]] = []
        self.tables: list[dict[str, Any]] = []
        self._kpi_stack: list[tuple[str, int, list[str]]] = []
        self._depth = 0
        self._table_stack: list[dict[str, Any]] = []
        self._in_tbody = False
        self._current_row: list[str] | None = None
        self._current_cell: list[str] | None = None
        self._cell_depth = 0
        self._section_stack: list[tuple[str, int, list[str]]] = []
        self.sections: dict[str, list[str]] = {}

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        self._depth += 1
        attr_map = {k.lower(): (v or "") for k, v in attrs}
        classes = set(attr_map.get("class", "").split())

        for kcls in self.KPI_CLASSES:
            if kcls in classes:
                self._kpi_stack.append((kcls, self._depth, []))
                break

        sec_attr = attr_map.get("data-akv-section", "").strip()
        if sec_attr:
            self._section_stack.append((sec_attr, self._depth, []))

        if tag == "table":
            tbl = {"classes": classes, "rows": []}
            self._table_stack.append(tbl)
            self.tables.append(tbl)
        elif tag == "tbody" and self._table_stack:
            self._in_tbody = True
        elif tag == "tr" and self._table_stack and self._in_tbody:
            self._current_row = []
        elif tag == "td" and self._current_row is not None and self._current_cell is None:
            self._current_cell = []
            self._cell_depth = self._depth

    def handle_endtag(self, tag: str) -> None:
        if self._kpi_stack and self._kpi_stack[-1][1] == self._depth:
            kcls, _, parts = self._kpi_stack.pop()
            text = re.sub(r"\s+", " ", "".join(parts)).strip()
            self.kpi_values.append((kcls, text))

        if self._section_stack and self._section_stack[-1][1] == self._depth:
            sec_attr, _, parts = self._section_stack.pop()
            text = re.sub(r"\s+", " ", "".join(parts)).strip()
            self.sections.setdefault(sec_attr, []).append(text)

        if tag == "td" and self._current_cell is not None and self._depth == self._cell_depth:
            assert self._current_row is not None
            self._current_row.append(re.sub(r"\s+", " ", "".join(self._current_cell)).strip())
            self._current_cell = None
        elif tag == "tr" and self._current_row is not None:
            if self._table_stack and self._current_row:
                self._table_stack[-1]["rows"].append(self._current_row)
            self._current_row = None
        elif tag == "tbody":
            self._in_tbody = False
        elif tag == "table" and self._table_stack:
            self._table_stack.pop()

        self._depth = max(0, self._depth - 1)

    def handle_data(self, data: str) -> None:
        for entry in self._kpi_stack:
            entry[2].append(data)
        for entry in self._section_stack:
            entry[2].append(data)
        if self._current_cell is not None:
            self._current_cell.append(data)


def parse_html_metrics(html_body: str) -> _MetricAndTableParser:
    parser = _MetricAndTableParser()
    parser.feed(strip_non_visible_html(html_body))
    parser.close()
    return parser


def assert_no_fake_zero_metrics(label: str, html_body: str) -> None:
    parsed = parse_html_metrics(html_body)

    for kcls, text in parsed.kpi_values:
        if ZERO_METRIC_RE.search(text):
            raise CheckFailure(
                f"A4 #9 {label} showed fake zero KPI {text!r} inside .{kcls} with Akvorado stopped"
            )

    if label == "Exporter Health":
        hlth_tables = [t for t in parsed.tables if "akv-hlth-table" in t["classes"]]
        if not hlth_tables or not hlth_tables[0]["rows"]:
            raise CheckFailure("A4 #9 Exporter Health table (.akv-hlth-table) had no rows to inspect")
        for row in hlth_tables[0]["rows"]:
            if len(row) >= 5:
                bitrate_cell = row[4]
                if ZERO_METRIC_RE.search(bitrate_cell):
                    raise CheckFailure(
                        f"A4 #9 Exporter Health showed fake zero bitrate {bitrate_cell!r} for row {row[0]!r} with Akvorado stopped"
                    )

    if label == "Exporters":
        exp_tables = [t for t in parsed.tables if "table" in t["classes"] and t["rows"]]
        if not exp_tables:
            raise CheckFailure("A4 #9 Exporters table had no rows to inspect")
        for row in exp_tables[0]["rows"]:
            if len(row) >= 7:
                bitrate_cell = row[6]
                if ZERO_METRIC_RE.search(bitrate_cell):
                    raise CheckFailure(
                        f"A4 #9 Exporters showed fake zero bitrate {bitrate_cell!r} for row {row[0]!r} with Akvorado stopped"
                    )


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
    cleaned = strip_non_visible_html(html_body)
    pat = re.compile(
        rf"{re.escape(label)}[^<]*</[^>]+>\s*<[^>]+>\s*([0-9]+(?:\.[0-9]+)?\s*[KMGTP]?bps)",
        re.IGNORECASE | re.DOTALL,
    )
    m = pat.search(cleaned)
    if not m:
        idx = cleaned.lower().find(label.lower())
        if idx == -1:
            raise CheckFailure(f"KPI label {label!r} not found in HTML")
        snippet = cleaned[idx : idx + 400]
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


def verify_librenms_log_active(compose_file: str, project: str) -> str:
    """Write a probe through LibreNMS's logger and confirm it appears in the log file we inspect."""
    marker = f"akvorado-e2e-log-probe-{int(time.time())}-{os.getpid()}"
    probe_raw = docker_exec(
        compose_file,
        project,
        "librenms",
        ["php", "/src/e2e/seed_librenms.php", "write-log-probe", marker],
    )
    probe_info = _try_parse_json(probe_raw)
    if not isinstance(probe_info, dict) or probe_info.get("ok") is not True:
        raise CheckFailure(f"write-log-probe failed: {probe_raw[:300]}")

    candidates: list[str] = []
    configured_path = probe_info.get("path")
    if isinstance(configured_path, str) and configured_path.strip():
        candidates.append(configured_path.strip())
    for fallback in ("/data/logs/librenms.log", "/opt/librenms/logs/librenms.log"):
        if fallback not in candidates:
            candidates.append(fallback)

    for candidate in candidates:
        check_proc = subprocess.run(
            [
                "docker", "compose", "-f", compose_file, "-p", project,
                "exec", "-T", "--user", "librenms", "librenms",
                "sh", "-c", f'test -f "$1" && tail -c 65536 "$1"', "--", candidate,
            ],
            capture_output=True,
            text=True,
        )
        if check_proc.returncode == 0 and marker in check_proc.stdout:
            return candidate

    raise CheckFailure(
        f"LibreNMS log probe {marker!r} did not appear in any checked log file: {candidates!r}"
    )


def read_librenms_log_size(compose_file: str, project: str, log_path: str) -> int:
    out = docker_exec(
        compose_file,
        project,
        "librenms",
        ["sh", "-c", 'test -f "$1" && wc -c < "$1"', "--", log_path],
    )
    return int(out.strip())


def read_librenms_log_since(compose_file: str, project: str, log_path: str, offset: int) -> str:
    return docker_exec(
        compose_file,
        project,
        "librenms",
        ["sh", "-c", 'test -f "$1" && tail -c +"$2" "$1"', "--", log_path, str(offset + 1)],
    )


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


def set_record_mode(admin_sess: LibreNmsHttpSession, device_id: int, mode: str) -> None:
    st_m, body_m, _ = admin_sess.post_form(
        "/plugin/akvorado/exporter-record-mode",
        {"device_id": str(device_id), "record_mode": mode},
        accept_json=True,
    )
    parsed = _try_parse_json(body_m)
    if st_m != 200 or not isinstance(parsed, dict) or parsed.get("ok") is not True:
        raise CheckFailure(
            f"POST /plugin/akvorado/exporter-record-mode (record_mode={mode}) failed: HTTP {st_m}, body={body_m[:300]}"
        )


def mcp_call(
    base_url: str,
    token: str,
    method: str,
    params: dict[str, Any] | None = None,
    protocol_version: str = "2026-07-28",
    req_id: int = 1,
) -> tuple[int, Any, str]:
    req_params: dict[str, Any] = dict(params) if params is not None else {}
    headers = {
        "Authorization": f"Bearer {token}",
        "Accept": "application/json, text/event-stream",
        "MCP-Protocol-Version": protocol_version,
        "Origin": base_url.rstrip("/"),
    }
    if protocol_version == "2026-07-28":
        meta = dict(req_params.get("_meta") or {})
        meta["io.modelcontextprotocol/protocolVersion"] = "2026-07-28"
        meta.setdefault("io.modelcontextprotocol/clientCapabilities", {})
        req_params["_meta"] = meta
        headers["Mcp-Method"] = method
        if method == "tools/call" and isinstance(req_params.get("name"), str):
            headers["Mcp-Name"] = req_params["name"]

    payload: dict[str, Any] = {"jsonrpc": "2.0", "id": req_id, "method": method}
    if params is not None or req_params:
        payload["params"] = req_params
    return http_json(
        base_url.rstrip("/") + "/api/v1/akvorado/mcp",
        method="POST",
        body_obj=payload,
        headers=headers,
    )


def extract_mcp_structured(body: Any) -> dict[str, Any]:
    if not isinstance(body, dict):
        raise CheckFailure(f"Invalid MCP JSON-RPC response (non-object): {body!r}")
    if "error" in body and body["error"] is not None:
        raise CheckFailure(f"MCP JSON-RPC returned error: {body['error']!r}")
    if "result" not in body or not isinstance(body["result"], dict):
        raise CheckFailure(f"Invalid MCP JSON-RPC response (missing result): {body!r}")
    res = body["result"]
    if res.get("isError"):
        raise CheckFailure(f"MCP tool returned isError=true: {res!r}")
    if isinstance(res.get("structuredContent"), dict):
        return res["structuredContent"]
    content = res.get("content", [])
    if isinstance(content, list) and content and isinstance(content[0], dict):
        txt = content[0].get("text", "")
        parsed = _try_parse_json(txt)
        if isinstance(parsed, dict):
            return parsed
    raise CheckFailure(f"MCP result has no structured JSON content: {res!r}")


def akvorado_raw_true_average(akv_data: dict[str, Any], expected_end_ts: int) -> float:
    """Compute true average from a raw Akvorado graph/line response (handling N+1 boundary bucket)."""
    times = akv_data.get("t") or []
    pts = akv_data.get("points") or []
    totals = akv_data.get("total") or []
    avgs = akv_data.get("average") or []

    parsed_ts: list[int] = []
    for item in times:
        if isinstance(item, (int, float)):
            v = int(item)
            if v > 100_000_000_000:
                v //= 1000
            parsed_ts.append(v)
        elif isinstance(item, str):
            s = item.strip()
            if s.endswith("Z"):
                s = s[:-1] + "+00:00"
            try:
                from datetime import datetime
                parsed_ts.append(int(datetime.fromisoformat(s).timestamp()))
            except ValueError:
                pass

    has_extra = False
    step = 0
    if len(parsed_ts) >= 2 and parsed_ts[1] > parsed_ts[0]:
        step = parsed_ts[1] - parsed_ts[0]
        if parsed_ts[-1] >= expected_end_ts:
            has_extra = True

    if isinstance(totals, list) and totals and isinstance(totals[0], (int, float)) and step > 0 and len(parsed_ts) >= 2:
        real_buckets = (len(parsed_ts) - 1) if has_extra else len(parsed_ts)
        return float(totals[0]) / float(step * real_buckets)
    if isinstance(pts, list) and pts and isinstance(pts[0], list) and pts[0]:
        numeric_pts = [float(v) for v in pts[0] if isinstance(v, (int, float))]
        if numeric_pts:
            denom = (len(numeric_pts) - 1) if (has_extra and len(numeric_pts) > 1) else len(numeric_pts)
            return sum(numeric_pts) / float(denom)
    if isinstance(avgs, list) and avgs and isinstance(avgs[0], (int, float)):
        return float(avgs[0])
    raise CheckFailure(f"Missing average/points/total in Akvorado response: {json.dumps(akv_data)[:300]}")


def extract_table_cell_bps(html_body: str, row_needle: str, col_idx: int, table_class: str | None = None) -> float:
    parsed = parse_html_metrics(html_body)
    for tbl in parsed.tables:
        if table_class and table_class not in tbl["classes"]:
            continue
        for row in tbl["rows"]:
            if len(row) > col_idx and row_needle.lower() in row[0].lower():
                return parse_bitrate_to_bps(row[col_idx])
    raise CheckFailure(f"Could not find row {row_needle!r} col {col_idx} (class={table_class!r})")


def extract_global_row_bps(html_body: str, needle: str) -> float:
    cleaned = strip_non_visible_html(html_body)
    for m in re.finditer(r'<div\s+class="akv-global-row"[^>]*>(.*?)</div>\s*(?=<div\s+class="akv-global-row"|</div>)', cleaned, re.IGNORECASE | re.DOTALL):
        block = visible_html_text(m.group(1))
        if needle.lower() in block.lower():
            return parse_bitrate_to_bps(block)
    # Fallback: scan text lines around needle
    vis = visible_html_text(html_body)
    idx = vis.lower().find(needle.lower())
    if idx != -1:
        return parse_bitrate_to_bps(vis[idx : idx + 220])
    raise CheckFailure(f"Could not find Top talkers row bitrate for {needle!r}")


def extract_qos_cs0_bps(html_body: str) -> float:
    vis = visible_html_text(html_body)
    m = re.search(
        r"Best Effort\s*[—–-]\s*CS0.*?\(([0-9]+(?:\.[0-9]+)?\s*[KMGTP]?bps)\)",
        vis,
        re.IGNORECASE,
    )
    if not m:
        raise CheckFailure(f"QoS Best Effort — CS0 bitrate not found in visible HTML: {vis[:400]!r}")
    return parse_bitrate_to_bps(m.group(1))


def extract_ip_inv_outbound_bps(html_body: str) -> float:
    vis = visible_html_text(html_body)
    m = re.search(r"↑\s*([0-9]+(?:\.[0-9]+)?\s*[KMGTP]?bps)", vis, re.IGNORECASE)
    if not m:
        raise CheckFailure(f"IP Investigator outbound bitrate not found in visible HTML: {vis[:400]!r}")
    return parse_bitrate_to_bps(m.group(1))


def run_main_phase(args: argparse.Namespace) -> dict[str, Any]:
    with open(args.manifest, encoding="utf-8") as fh:
        manifest = json.load(fh)
    with open(args.seed_json, encoding="utf-8") as fh:
        seed = json.load(fh)

    results: list[dict[str, Any]] = []
    traffic_report: list[dict[str, Any]] = []
    page_accuracy: list[dict[str, Any]] = []
    accuracy_failures: list[str] = []

    def check_accuracy(label: str, actual: float, expected: float, unit: str = "bps") -> float:
        diff = pct_diff(actual, expected)
        ok = abs(diff) <= TOLERANCE_PCT
        row = {
            "page": label,
            "expected": round(expected, 2),
            "actual": round(actual, 2),
            "diff_pct": round(diff, 2),
            "unit": unit,
            "ok": ok,
        }
        page_accuracy.append(row)
        tag = "PASS" if ok else "FAIL"
        if unit == "bps":
            print(
                f"{tag} Accuracy {label}: shown={actual/1e6:.2f} Mbps, expected={expected/1e6:.2f} Mbps, diff={diff:+.2f}% (limit ±{TOLERANCE_PCT}%)",
                flush=True,
            )
        else:
            print(
                f"{tag} Accuracy {label}: shown={actual:,.0f}, expected={expected:,.0f}, diff={diff:+.2f}% (limit ±{TOLERANCE_PCT}%)",
                flush=True,
            )
        if not ok:
            accuracy_failures.append(
                f"{label}: actual={actual:,.2f}, expected={expected:,.2f}, diff={diff:+.2f}% (limit ±{TOLERANCE_PCT}%)"
            )
        return diff

    def record(name: str, ok: bool, detail: str) -> None:
        tag = "PASS" if ok else "FAIL"
        print(f"{tag} {name}: {detail}", flush=True)
        results.append({"name": name, "ok": ok, "detail": detail})
        if not ok:
            raise CheckFailure(f"{name}: {detail}")

    # Verify the LibreNMS log file exists and actually receives Laravel log lines before checking it
    log_path = verify_librenms_log_active(args.compose_file, args.project)
    record("Log file verification", True, f"Verified active LibreNMS log at {log_path}")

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
    if code != 200 or not isinstance(akv_data, dict):
        record("A2 InIfName empty pre-check", False, f"HTTP {code}, body={raw[:300]}")
    akv_avg_bps = akvorado_raw_true_average(akv_data, fixed_end)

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
    log_offset = read_librenms_log_size(args.compose_file, args.project, log_path)
    a4_pages = [
        ("Device page", f"/device/{s1['device_id']}/akvorado?start={fixed_start}&end={fixed_end}", ["s1-ingress.example.net"]),
        ("Top talkers", "/plugin/akvorado/top-talkers", ["Top Talkers"]),
        ("Conversations (device)", f"/device/{s1['device_id']}/akvorado?start={fixed_start}&end={fixed_end}&section=flows", ["Top conversations", "Conversation explorer", "198.51.100.11"]),
        ("Exporter Health", "/plugin/akvorado/health", ["Exporter Health"]),
        ("Exporters", "/plugin/akvorado/exporters", ["s1-ingress.example.net"]),
        ("Site Overview", "/plugin/akvorado/overview", ["E2E Lab"]),
        ("IP Investigator", "/plugin/akvorado/ip-investigator?target=198.51.100.11&period=60", ["198.51.100.11", "Est. traffic volume"]),
        ("Flow diagnostics", f"/device/{s1['device_id']}/akvorado?section=diagnostics", ["Flow diagnostics"]),
    ]
    page_bodies: dict[str, str] = {}
    for label, path, markers in a4_pages:
        st, body, _ = admin_sess.get(path)
        if st != 200:
            record(f"A4 #1 {label}", False, f"GET {path} returned HTTP {st}")
        vis = visible_html_text(body)
        for marker in markers:
            if marker.lower() not in vis.lower():
                record(f"A4 #1 {label}", False, f"GET {path} missing visible marker {marker!r}")
        page_bodies[label] = body

    # Verify Conversations URL really activates section=flows (not ignored like tab=conversations)
    if 'data-akv-initial-section="traffic"' not in page_bodies["Device page"]:
        record("A4 #1 Device page default section", False, 'Expected data-akv-initial-section="traffic" on default Device page')
    if 'data-akv-initial-section="flows"' not in page_bodies["Conversations (device)"]:
        record("A4 #1 Conversations section=flows", False, 'Expected data-akv-initial-section="flows" on Conversations URL')
    conv_parsed = parse_html_metrics(page_bodies["Conversations (device)"])
    flows_text = " ".join(conv_parsed.sections.get("flows", []))
    if "Top conversations" not in flows_text or "198.51.100.11" not in flows_text or "203.0.113.11" not in flows_text:
        record("A4 #1 Conversations content", False, f"Conversations data-akv-section='flows' missing expected flow rows: {flows_text[:250]}")

    assert_no_php_errors(read_librenms_log_since(args.compose_file, args.project, log_path, log_offset), "A4 #1 pages")
    record("A4 #1 All 8 pages open cleanly", True, f"All {len(a4_pages)} pages returned HTTP 200 with zero PHP errors/warnings in {log_path}")

    # -------------------------------------------------------------------------
    # A4 #2: S1 totals equal traffic sent (within 0.5%)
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
    s1_expected_10m_bps = s1_sent_bytes * 8.0 / float(win_sec)
    s1_diff = check_accuracy("Device page (S1 10m fixed)", s1_avg_bps, s1_expected_10m_bps)
    s1_page_bps = extract_page_kpi_bps(page_bodies["Device page"], "Average")
    assert_within_pct(s1_page_bps, s1_avg_bps, 0.2, "A4 #2 S1 page KPI vs REST avg")
    traffic_report.append({
        "switch": "S1 (ingress only)", "mode": "All records",
        "sent_bytes": int(s1_sent_bytes), "shown_bytes": int(round(s1_shown_bytes)),
        "diff_pct": round(s1_diff, 2), "avg_bps": round(s1_avg_bps, 1),
    })

    # -------------------------------------------------------------------------
    # Item 12: Compare Exporters, Exporter Health, Top talkers, QoS, IP Investigator
    #          and Double-counting check against exact sent traffic (within 0.5%)
    # -------------------------------------------------------------------------
    s1_expected_60m_l3_bps = s1_sent_bytes * 8.0 / 3600.0
    s1_sent_l2_bytes = float(manifest["switches"]["S1"]["all_l2_bytes"])
    s1_expected_60m_l2_bps = s1_sent_l2_bytes * 8.0 / 3600.0

    # Exporters (/plugin/akvorado/exporters — points=5, 60m window)
    exporters_s1_bps = extract_table_cell_bps(page_bodies["Exporters"], "s1-ingress.example.net", 6, "table")
    check_accuracy("Exporters (S1 60m, 5 pts)", exporters_s1_bps, s1_expected_60m_l3_bps)

    # Exporter Health (/plugin/akvorado/health + REST /api/v1/akvorado/exporters — points=60, 60m window)
    health_s1_page_bps = extract_table_cell_bps(page_bodies["Exporter Health"], "s1-ingress.example.net", 4, "akv-hlth-table")
    check_accuracy("Exporter Health page (S1 60m, 60 pts)", health_s1_page_bps, s1_expected_60m_l3_bps)
    st_eh, eh_rest, raw_eh = http_json(
        f"{args.librenms_url}/api/v1/akvorado/exporters",
        headers={"Authorization": f"Bearer {admin_token}"},
    )
    if st_eh != 200 or not isinstance(eh_rest, dict):
        accuracy_failures.append(f"REST /exporters returned HTTP {st_eh}: {raw_eh[:200]}")
    else:
        eh_rows = [r for r in (eh_rest.get("data", {}).get("rows") or []) if r.get("hostname") == "s1-ingress.example.net"]
        if not eh_rows or eh_rows[0].get("bitrate_bps") is None:
            accuracy_failures.append("REST /exporters missing bitrate_bps for s1-ingress.example.net")
        else:
            check_accuracy("Exporter Health REST (S1 60m)", float(eh_rows[0]["bitrate_bps"]), s1_expected_60m_l3_bps)

    # Top talkers (/plugin/akvorado/top-talkers + REST /api/v1/akvorado/top-talkers — points=60, 60m window)
    tt_s1_page_bps = extract_global_row_bps(page_bodies["Top talkers"], "s1-ingress.example.net")
    check_accuracy("Top talkers page — Exporter S1 (60m, 60 pts)", tt_s1_page_bps, s1_expected_60m_l3_bps)
    st_tt, tt_rest, raw_tt = http_json(
        f"{args.librenms_url}/api/v1/akvorado/top-talkers?period=60",
        headers={"Authorization": f"Bearer {admin_token}"},
    )
    if st_tt != 200 or not isinstance(tt_rest, dict):
        accuracy_failures.append(f"REST /top-talkers returned HTTP {st_tt}: {raw_tt[:200]}")
    else:
        tt_exps = [r for r in (tt_rest.get("data", {}).get("exporters") or []) if r.get("label") == "192.0.2.11"]
        tt_srcs = [r for r in (tt_rest.get("data", {}).get("rankings") or []) if r.get("label") == "198.51.100.11"]
        if tt_exps:
            check_accuracy("Top talkers REST — Exporter S1 (60m)", float(tt_exps[0]["value"]), s1_expected_60m_l3_bps)
        else:
            accuracy_failures.append("REST /top-talkers missing exporter 192.0.2.11")
        if tt_srcs:
            check_accuracy("Top talkers REST — SrcAddr 198.51.100.11 (60m)", float(tt_srcs[0]["value"]), s1_expected_60m_l3_bps)
        else:
            accuracy_failures.append("REST /top-talkers missing SrcAddr 198.51.100.11")

    # QoS (/device/{s1}/akvorado?section=qos&period=60 — points=24, 60m window)
    st_qos, body_qos, _ = admin_sess.get(f"/device/{s1['device_id']}/akvorado?section=qos&period=60")
    if st_qos != 200:
        accuracy_failures.append(f"QoS page returned HTTP {st_qos}")
    else:
        try:
            qos_cs0_bps = extract_qos_cs0_bps(body_qos)
            check_accuracy("QoS page — CS0 (S1 60m, 24 pts)", qos_cs0_bps, s1_expected_60m_l3_bps)
        except CheckFailure as qerr:
            print(f"FAIL Accuracy QoS page — CS0 (S1 60m, 24 pts): {qerr}", flush=True)
            accuracy_failures.append(f"QoS page (S1 60m): {qerr}")

    # IP Investigator (/plugin/akvorado/ip-investigator + REST /api/v1/akvorado/ip-investigation — points=60, 60m window)
    ip_inv_out_page_bps = extract_ip_inv_outbound_bps(page_bodies["IP Investigator"])
    check_accuracy("IP Investigator page — Outbound (60m, 60 pts)", ip_inv_out_page_bps, s1_expected_60m_l3_bps)
    st_ipi, ipi_rest, raw_ipi = http_json(
        f"{args.librenms_url}/api/v1/akvorado/ip-investigation?target=198.51.100.11&period=60",
        headers={"Authorization": f"Bearer {admin_token}"},
    )
    if st_ipi != 200 or not isinstance(ipi_rest, dict):
        accuracy_failures.append(f"REST /ip-investigation returned HTTP {st_ipi}: {raw_ipi[:200]}")
    else:
        ipi_data = ipi_rest.get("data") or {}
        check_accuracy("IP Investigator REST — Outbound (60m)", float(ipi_data.get("outboundAvg") or 0.0), s1_expected_60m_l3_bps)
        obs_exps = [e for e in (ipi_data.get("observingExporters") or []) if e.get("ip") == "192.0.2.11"]
        if obs_exps:
            check_accuracy("IP Investigator REST — Observing exporter S1 (60m)", float(obs_exps[0]["value"]), s1_expected_60m_l3_bps)
        else:
            accuracy_failures.append("IP Investigator REST missing observing exporter 192.0.2.11")
        dest_sum = sum(float(d.get("bps") or 0.0) for d in (ipi_data.get("destinations") or []))
        check_accuracy("IP Investigator REST — Destinations sum (60m)", dest_sum, s1_expected_60m_l3_bps)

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
        if expected_badge and expected_badge not in visible_html_text(body_p):
            raise CheckFailure(f"S2 page ({mode_label}) missing visible badge {expected_badge!r}")
        st_api, api_d, api_raw = http_json(
            f"{args.librenms_url}/api/v1/akvorado/traffic?device_id={s2['device_id']}&start={fixed_start}&end={fixed_end}",
            headers={"Authorization": f"Bearer {admin_token}"},
        )
        if st_api != 200 or not isinstance(api_d, dict):
            raise CheckFailure(f"S2 REST ({mode_label}) HTTP {st_api}: {api_raw[:250]}")
        avg_bps = float(api_d["data"]["line"]["avg"])
        shown_bytes = avg_bps * win_sec / 8.0
        expected_bps = expected_bytes * 8.0 / float(win_sec)
        diff = check_accuracy(f"S2 {mode_label} (10m fixed)", avg_bps, expected_bps)
        page_bps = extract_page_kpi_bps(body_p, "Average")
        assert_within_pct(page_bps, avg_bps, 0.2, f"A4 #3 S2 ({mode_label}) page KPI vs REST")
        traffic_report.append({
            "switch": "S2 (double records)", "mode": mode_label,
            "sent_bytes": int(s2_true_bytes), "shown_bytes": int(round(shown_bytes)),
            "diff_pct": round(diff, 2), "avg_bps": round(avg_bps, 1),
        })

    # All records (should be ~2x real traffic)
    measure_s2("All records", s2_all_expected, None)

    # Switch to Leaving only via real HTTP POST with record_mode + JSON verification
    set_record_mode(admin_sess, int(s2["device_id"]), "leaving")
    measure_s2("Leaving only", s2_true_bytes, "Counting traffic leaving the switch")

    # Switch to Entering only via real HTTP POST with record_mode + JSON verification
    set_record_mode(admin_sess, int(s2["device_id"]), "entering")
    measure_s2("Entering only", s2_entering_expected, "Counting traffic entering the switch")

    # Restore S2 to All records
    set_record_mode(admin_sess, int(s2["device_id"]), "all")

    # -------------------------------------------------------------------------
    # A4 #4: Double-counting check recommends Leaving only for S2, clean for S1
    # -------------------------------------------------------------------------
    st_dc2, body_dc2, _ = admin_sess.get(f"/device/{s2['device_id']}/akvorado?section=diagnostics&check_double_counting=1")
    if st_dc2 != 200 or "Recommend: Leaving only" not in visible_html_text(body_dc2):
        record("A4 #4 Double-counting check S2", False, f"HTTP {st_dc2}; expected 'Recommend: Leaving only'")
    st_dc1, body_dc1, _ = admin_sess.get(f"/device/{s1['device_id']}/akvorado?section=diagnostics&check_double_counting=1")
    if st_dc1 != 200 or "double counting was not detected" not in visible_html_text(body_dc1).lower():
        record("A4 #4 Double-counting check S1", False, f"HTTP {st_dc1}; expected 'double counting was not detected'")
    dc1_whole_all_bps = extract_table_cell_bps(body_dc1, "Whole switch", 2)
    check_accuracy("Double-counting check (S1 Whole switch L2, 12 pts)", dc1_whole_all_bps, s1_expected_60m_l2_bps)
    record("A4 #4 Double-counting check", True, "S2 recommends 'Leaving only'; S1 reports 'double counting was not detected'")

    # -------------------------------------------------------------------------
    # Points 16 & 17: Real-system S2 double-counting check with two busy chassis
    # links without flow records (once with "VFL" in ifDescr, once without),
    # plus a busy normal port without sFlow that must stay visible in the list.
    # -------------------------------------------------------------------------
    try:
        # 16A: Two busy AOS7 VFL ports (1/1/25, 1/1/26, 3 Mbps RRD each, no sFlow) -> excluded from Whole switch SNMP (80 Mbps)
        docker_exec(args.compose_file, args.project, "librenms", ["php", "/src/e2e/seed_librenms.php", "set-s2-chassis-links", "vfl"])
        st_vfl, body_vfl, _ = admin_sess.get(f"/device/{s2['device_id']}/akvorado?section=diagnostics&check_double_counting=1")
        vis_vfl = visible_html_text(body_vfl)
        vfl_whole_snmp = extract_table_cell_bps(body_vfl, "Whole switch", 1)
        if st_vfl != 200 or "Recommend: Leaving only" not in vis_vfl:
            record("Point 16A S2 with VFL chassis links", False, f"HTTP {st_vfl}; expected 'Recommend: Leaving only'")
        assert_within_pct(vfl_whole_snmp, 80_000_000.0, 1.0, "Point 16A Whole switch SNMP excludes VFL links (80 Mbps)")
        if (
            "2 port(s) identified as links between units sent no flow records and were excluded from the whole-switch SNMP total: 1/1/25, 1/1/26"
            not in vis_vfl
        ):
            record("Point 16A S2 VFL note", False, f"Expected excluded inter-unit link note naming 1/1/25, 1/1/26 in visible text")
        if "data-akv-dc-no-flow-ports" in body_vfl:
            record("Point 16A S2 VFL no unexplained silent ports", False, "Unexpected unexplained silent-port note when only VFL links lacked flows")
        record("Point 16A S2 with VFL chassis links", True, "Excluded 1/1/25, 1/1/26 from whole-switch SNMP (80 Mbps), explained below table, recommended Leaving only")

        # 16B: Two busy non-VFL chassis links (1/1/25, 1/1/26, 3 Mbps RRD each, no sFlow) -> kept in SNMP (86 Mbps) + explained
        docker_exec(args.compose_file, args.project, "librenms", ["php", "/src/e2e/seed_librenms.php", "set-s2-chassis-links", "plain"])
        st_pln, body_pln, _ = admin_sess.get(f"/device/{s2['device_id']}/akvorado?section=diagnostics&check_double_counting=1")
        vis_pln = visible_html_text(body_pln)
        pln_whole_snmp = extract_table_cell_bps(body_pln, "Whole switch", 1)
        if st_pln != 200 or "Recommend: Leaving only" not in vis_pln:
            record("Point 16B S2 with non-VFL chassis links", False, f"HTTP {st_pln}; expected 'Recommend: Leaving only'")
        assert_within_pct(pln_whole_snmp, 86_000_000.0, 1.0, "Point 16B Whole switch SNMP keeps non-VFL links (86 Mbps)")
        if (
            "2 port(s) sent no flow records: 1/1/25, 1/1/26" not in vis_pln
            or "This is normal for links between chassis. Otherwise, check that sFlow is enabled on them." not in vis_pln
        ):
            record("Point 16B S2 non-VFL note", False, "Expected no-flow ports note naming 1/1/25, 1/1/26 and chassis-link explanation")
        record("Point 16B S2 with non-VFL chassis links", True, "Kept 1/1/25, 1/1/26 in whole-switch SNMP (86 Mbps), listed with share below table, recommended Leaving only")

        # 17: Busy normal port 1/1/10 (ifAlias='Stack room uplink', 2 Mbps RRD, no sFlow) alongside VFL links -> stays visible, never hidden!
        docker_exec(args.compose_file, args.project, "librenms", ["php", "/src/e2e/seed_librenms.php", "set-s2-chassis-links", "normal-port"])
        st_np, body_np, _ = admin_sess.get(f"/device/{s2['device_id']}/akvorado?section=diagnostics&check_double_counting=1")
        vis_np = visible_html_text(body_np)
        np_whole_snmp = extract_table_cell_bps(body_np, "Whole switch", 1)
        if st_np != 200 or "Recommend: Leaving only" not in vis_np:
            record("Point 17 S2 busy normal port without sFlow", False, f"HTTP {st_np}; expected 'Recommend: Leaving only'")
        assert_within_pct(np_whole_snmp, 82_000_000.0, 1.0, "Point 17 Whole switch SNMP keeps normal port 1/1/10 (82 Mbps)")
        if (
            "1 port(s) sent no flow records: 1/1/10" not in vis_np
            or "1/1/10 (probably" in vis_np
            or "excluded from the whole-switch SNMP total: 1/1/25, 1/1/26" not in vis_np
        ):
            record("Point 17 S2 normal port visibility", False, "Expected 1/1/10 visible in no-flow list and NOT hidden as a chassis link")
        record("Point 17 Busy normal port without sFlow", True, "VFL 1/1/25, 1/1/26 excluded; normal port 1/1/10 ('Stack room uplink') kept in SNMP (82 Mbps) and visible in no-flow list")
    finally:
        docker_exec(args.compose_file, args.project, "librenms", ["php", "/src/e2e/seed_librenms.php", "set-s2-chassis-links", "none"])

    # -------------------------------------------------------------------------
    # A4 #5: S3 LAG with ports_stack vs without ports_stack
    # -------------------------------------------------------------------------
    s3_lag_pid = s3["ports"]["0/4"]
    st_s3, body_s3, _ = admin_sess.get(f"/device/{s3['device_id']}/akvorado?start={fixed_start}&end={fixed_end}")
    if st_s3 != 200 or "LAG 4" not in visible_html_text(body_s3):
        record("A4 #5 S3 LAG display", False, f"HTTP {st_s3}; expected 'LAG 4' on S3 device page")
    st_s3p, body_s3p, _ = admin_sess.get(
        f"/device/{s3['device_id']}/akvorado?port={s3_lag_pid}&lag_members=1&start={fixed_start}&end={fixed_end}"
    )
    vis_s3p = visible_html_text(body_s3p)
    if st_s3p != 200 or "1/1/23" not in vis_s3p or "2/1/23" not in vis_s3p:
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
    s3_expected_10m_bps = s3_sent_bytes * 8.0 / float(win_sec)
    s3_diff = check_accuracy("S3 LAG Out (10m fixed)", s3_out_bps, s3_expected_10m_bps)
    traffic_report.append({
        "switch": "S3 (LAG 0/4 + members)", "mode": "LAG members included",
        "sent_bytes": int(s3_sent_bytes), "shown_bytes": int(round(s3_shown_bytes)),
        "diff_pct": round(s3_diff, 2), "avg_bps": round(s3_out_bps, 1),
    })

    # Fail now if any accuracy check exceeded ±0.5% (after printing all pages for comparison).
    if accuracy_failures:
        record(
            "Accuracy (±0.5% across all pages)",
            False,
            f"{len(accuracy_failures)} page(s) outside ±{TOLERANCE_PCT}%: " + " | ".join(accuracy_failures),
        )
    record("A4 #2/#3/#12 All pages match sent traffic (±0.5%)", True, f"All {len(page_accuracy)} accuracy checks within ±{TOLERANCE_PCT}%")

    # Same test WITHOUT ports_stack rows: must show original names and NO guessed "LAG 4"
    docker_exec(args.compose_file, args.project, "librenms", ["php", "/src/e2e/seed_librenms.php", "set-s3-stack", "0"])
    try:
        st_s3_no, body_s3_no, _ = admin_sess.get(f"/device/{s3['device_id']}/akvorado?start={fixed_start}&end={fixed_end}")
        vis_s3_no = visible_html_text(body_s3_no)
        if st_s3_no != 200 or "LAG 4" in vis_s3_no:
            record("A4 #5 S3 without ports_stack", False, f"HTTP {st_s3_no}; guessed 'LAG 4' appeared without ports_stack")
        if "1/1/23" not in vis_s3_no or "2/1/23" not in vis_s3_no:
            record("A4 #5 S3 without ports_stack", False, "Original port names 1/1/23 / 2/1/23 missing without ports_stack")
        st_s3p_no, body_s3p_no, _ = admin_sess.get(
            f"/device/{s3['device_id']}/akvorado?port={s3_lag_pid}&start={fixed_start}&end={fixed_end}"
        )
        if st_s3p_no != 200 or "No LAG-member mapping is available" not in visible_html_text(body_s3p_no):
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
    add_json = _try_parse_json(body_add)
    if st_add != 200 or not isinstance(add_json, dict) or add_json.get("ok") is not True:
        record("A4 #6 Add port name", False, f"HTTP {st_add}: {body_add[:250]}")
    _, pg_after_add, _ = admin_sess.get(f"/device/{s1['device_id']}/akvorado?start={fixed_start}&end={fixed_end}")
    if "E2E-Custom-App" not in visible_html_text(pg_after_add):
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
    ren_json = _try_parse_json(body_ren)
    if st_ren != 200 or not isinstance(ren_json, dict) or ren_json.get("ok") is not True:
        record("A4 #6 Rename port name", False, f"HTTP {st_ren}: {body_ren[:250]}")
    _, pg_after_ren, _ = admin_sess.get(f"/device/{s1['device_id']}/akvorado?start={fixed_start}&end={fixed_end}")
    vis_after_ren = visible_html_text(pg_after_ren)
    if "E2E-Renamed-App" not in vis_after_ren or "E2E-Custom-App" in vis_after_ren:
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
    del_json = _try_parse_json(body_del)
    if st_del != 200 or not isinstance(del_json, dict) or del_json.get("ok") is not True:
        record("A4 #6 Remove port name", False, f"HTTP {st_del}: {body_del[:250]}")
    _, pg_after_del, _ = admin_sess.get(f"/device/{s1['device_id']}/akvorado?start={fixed_start}&end={fixed_end}")
    if "E2E-Renamed-App" in visible_html_text(pg_after_del):
        record("A4 #6 Remove port name", False, "E2E-Renamed-App still shown after deletion")
    record("A4 #6 Custom port name add/rename/remove", True, "Add, rename, and remove reflected immediately on cached pages")

    # -------------------------------------------------------------------------
    # A4 #7: REST and MCP return the same numbers as the pages
    # -------------------------------------------------------------------------
    # Confirm MCP returns 404 by default (mcp_enabled=false)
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
            "clientInfo": {"name": "e2e-test", "version": "0.39.1"},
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
    mcp_s1_avg = float(mcp_traffic["device_traffic"]["avg_bps"])
    assert_within_pct(mcp_s1_avg, s1_avg_bps, 0.1, "A4 #7 MCP vs REST S1 avg_bps")
    assert_within_pct(mcp_s1_avg, s1_page_bps, 0.5, "A4 #7 MCP vs Page S1 avg_bps")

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

    # Point 18: Also verify MCP parity with REST/Pages on Exporter Health, Top talkers, and IP Investigator
    st_meh, body_meh, raw_meh = mcp_call(args.librenms_url, admin_token, "tools/call", {"name": "get_exporter_health", "arguments": {}})
    if st_meh != 200:
        record("Point 18 MCP get_exporter_health", False, f"HTTP {st_meh}: {raw_meh[:250]}")
    meh_data = extract_mcp_structured(body_meh)
    meh_s1 = [e for e in (meh_data.get("exporters") or []) if e.get("hostname") == "s1-ingress.example.net"]
    if not meh_s1 or meh_s1[0].get("avg_l3_bps") is None:
        record("Point 18 MCP get_exporter_health", False, f"Missing S1 avg_l3_bps in MCP get_exporter_health: {meh_data}")
    assert_within_pct(float(meh_s1[0]["avg_l3_bps"]), s1_expected_60m_l3_bps, TOLERANCE_PCT, "Point 18 MCP get_exporter_health S1 vs sent")

    st_mtt, body_mtt, raw_mtt = mcp_call(args.librenms_url, admin_token, "tools/call", {"name": "get_top_talkers", "arguments": {"period": 60}})
    if st_mtt != 200:
        record("Point 18 MCP get_top_talkers", False, f"HTTP {st_mtt}: {raw_mtt[:250]}")
    mtt_data = extract_mcp_structured(body_mtt)
    mtt_s1 = [e for e in (mtt_data.get("exporters") or []) if e.get("exporter_ip") == "192.0.2.11"]
    if not mtt_s1:
        record("Point 18 MCP get_top_talkers", False, f"Missing S1 exporter in MCP get_top_talkers: {mtt_data}")
    mtt_val = float(mtt_s1[0].get("avg_l3_bps") or 0.0)
    assert_within_pct(mtt_val, s1_expected_60m_l3_bps, TOLERANCE_PCT, "Point 18 MCP get_top_talkers S1 vs sent")
    mtt_src = [r for r in (mtt_data.get("rankings") or []) if r.get("label") == "198.51.100.11"]
    if not mtt_src:
        record("Point 18 MCP get_top_talkers ranking", False, f"Missing 198.51.100.11 ranking in MCP get_top_talkers")
    assert_within_pct(float(mtt_src[0].get("value_bps") or 0.0), s1_expected_60m_l3_bps, TOLERANCE_PCT, "Point 18 MCP get_top_talkers SrcAddr vs sent")

    st_mip, body_mip, raw_mip = mcp_call(args.librenms_url, admin_token, "tools/call", {"name": "investigate_ip", "arguments": {"target": "198.51.100.11", "period": 60}})
    if st_mip != 200:
        record("Point 18 MCP investigate_ip", False, f"HTTP {st_mip}: {raw_mip[:250]}")
    mip_data = extract_mcp_structured(body_mip)
    assert_within_pct(float(mip_data.get("outbound_avg_bps") or 0.0), s1_expected_60m_l3_bps, TOLERANCE_PCT, "Point 18 MCP investigate_ip outbound vs sent")
    mip_exp = [e for e in (mip_data.get("observing_exporters") or []) if e.get("exporter_ip") == "192.0.2.11"]
    if not mip_exp:
        record("Point 18 MCP investigate_ip exporter", False, f"Missing 192.0.2.11 in MCP investigate_ip observing_exporters")
    assert_within_pct(float(mip_exp[0].get("avg_bps") or 0.0), s1_expected_60m_l3_bps, TOLERANCE_PCT, "Point 18 MCP investigate_ip observing exporter vs sent")
    mip_dest_sum = sum(float(d.get("avg_l3_bps") or 0.0) for d in (mip_data.get("destinations") or []))
    assert_within_pct(mip_dest_sum, s1_expected_60m_l3_bps, TOLERANCE_PCT, "Point 18 MCP investigate_ip destinations sum vs sent")

    record(
        "A4 #7 REST and MCP parity",
        True,
        f"Page ({s1_page_bps/1e6:.2f} Mbps), REST ({s1_avg_bps/1e6:.2f} Mbps), and MCP ({mcp_s1_avg/1e6:.2f} Mbps) agree across traffic, conversations, exporter health, top talkers, and IP investigator",
    )

    # -------------------------------------------------------------------------
    # A4 #8: Restricted user (S1-only) NEVER sees S2 or S3 in pages, REST, or MCP
    # -------------------------------------------------------------------------
    s1_sess = LibreNmsHttpSession(args.librenms_url)
    s1_sess.login("e2e-s1only", args.restricted_password)

    forbidden_tokens = ("s2-double.example.net", "s3-lag.example.net", "192.0.2.12", "192.0.2.13")

    st_ok1, body_ok1, _ = s1_sess.get(f"/device/{s1['device_id']}/akvorado?start={fixed_start}&end={fixed_end}")
    if st_ok1 != 200 or "s1-ingress.example.net" not in visible_html_text(body_ok1):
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
        "/plugin/akvorado/ip-investigator?target=198.51.100.12&period=60",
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
        "/api/v1/akvorado/ip-investigation?target=198.51.100.12&period=60",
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
    extract_mcp_structured(body_mf)
    for tok in forbidden_tokens:
        if tok in raw_mf:
            record("A4 #8 Restricted MCP leak", False, f"Leak of {tok!r} in MCP find_devices_and_ports")
    st_m_s2, body_m_s2, raw_m_s2 = mcp_call(
        args.librenms_url, restricted_token, "tools/call",
        {"name": "get_traffic", "arguments": {"device_id": s2["device_id"]}},
    )
    st_m_999, body_m_999, raw_m_999 = mcp_call(
        args.librenms_url, restricted_token, "tools/call",
        {"name": "get_traffic", "arguments": {"device_id": 999999}},
    )
    if st_m_s2 != 200 or st_m_999 != 200:
        record("A4 #8 Restricted MCP deny HTTP", False, f"Expected HTTP 200 JSON-RPC tool error, got S2={st_m_s2}, 999999={st_m_999}")
    msg_s2 = json.dumps(body_m_s2.get("result", {}).get("content", [])) if isinstance(body_m_s2, dict) else raw_m_s2
    msg_999 = json.dumps(body_m_999.get("result", {}).get("content", [])) if isinstance(body_m_999, dict) else raw_m_999
    if not body_m_s2.get("result", {}).get("isError") or msg_s2 != msg_999:
        record("A4 #8 Restricted MCP uniform error", False, f"Forbidden S2 error ({msg_s2}) != nonexistent error ({msg_999})")
    st_mh, body_mh, raw_mh = mcp_call(
        args.librenms_url, restricted_token, "tools/call", {"name": "get_exporter_health", "arguments": {}}
    )
    if st_mh != 200:
        record("A4 #8 Restricted MCP health", False, f"HTTP {st_mh}: {raw_mh[:250]}")
    extract_mcp_structured(body_mh)
    for tok in forbidden_tokens:
        if tok in raw_mh:
            record("A4 #8 Restricted MCP health leak", False, f"Leak of {tok!r} in MCP get_exporter_health")

    assert_no_php_errors(read_librenms_log_since(args.compose_file, args.project, log_path, log_offset), "A4 #2-#8")
    record("A4 #8 Restricted user isolation", True, "S1-only user cannot see S2 or S3 across web pages, REST API, or MCP")

    return {"results": results, "traffic_report": traffic_report, "page_accuracy": page_accuracy}


def run_stopped_phase(args: argparse.Namespace) -> dict[str, Any]:
    with open(args.manifest, encoding="utf-8") as fh:
        manifest = json.load(fh)
    with open(args.seed_json, encoding="utf-8") as fh:
        seed = json.load(fh)

    s1 = seed["devices"]["S1"]
    fixed_start = int(manifest["fixed_start_ts"])
    fixed_end = int(manifest["fixed_end_ts"])

    log_path = verify_librenms_log_active(args.compose_file, args.project)
    admin_sess = LibreNmsHttpSession(args.librenms_url)
    admin_sess.login("e2e-admin", args.admin_password)

    log_offset = read_librenms_log_size(args.compose_file, args.project, log_path)

    # Each entry: (label, path, list_of_required_groups) where EVERY group is a tuple
    # of acceptable exact visible phrases (at least one phrase per group must appear
    # AFTER stripping <script>, <style>, and HTML comments).
    pages: list[tuple[str, str, list[tuple[str, ...]]]] = [
        (
            "Device page",
            f"/device/{s1['device_id']}/akvorado?start={fixed_start}&end={fixed_end}",
            [("Akvorado traffic query failed",)],
        ),
        (
            "Conversations (device)",
            f"/device/{s1['device_id']}/akvorado?start={fixed_start}&end={fixed_end}&section=flows",
            [("Akvorado traffic query failed",)],
        ),
        (
            "Top talkers",
            "/plugin/akvorado/top-talkers",
            [(
                "Akvorado did not return data for this network-wide query.",
                "Could not reach Akvorado for network-wide traffic analytics.",
            )],
        ),
        (
            "Exporter Health",
            "/plugin/akvorado/health",
            [("Akvorado collector unavailable: Could not reach the Akvorado Console API.",)],
        ),
        (
            "Exporters",
            "/plugin/akvorado/exporters",
            [
                ("Akvorado exporter inventory unavailable; status is unknown.",),
                ("Recent flow activity could not be measured; current export status is unknown.",),
            ],
        ),
        (
            "Site Overview",
            "/plugin/akvorado/overview",
            [("Akvorado collector unavailable: Could not reach the Akvorado Console API",)],
        ),
        (
            "IP Investigator",
            "/plugin/akvorado/ip-investigator?target=198.51.100.11&period=60",
            [(
                "Akvorado did not return data for this investigation.",
                "Could not reach Akvorado for this investigation.",
            )],
        ),
        (
            "Flow diagnostics",
            f"/device/{s1['device_id']}/akvorado?section=diagnostics",
            [("Query failed or returned an unusable response",)],
        ),
    ]

    timings: list[str] = []
    failures: list[str] = []
    for label, path, required_groups in pages:
        st, body, elapsed = admin_sess.get(path, timeout=20.0)
        page_errs: list[str] = []
        if st != 200:
            page_errs.append(f"HTTP {st}")
        if elapsed >= 15.0:
            page_errs.append(f"took {elapsed:.2f}s (must be < 15s)")
        vis = visible_html_text(body)
        for group in required_groups:
            if not any(phrase in vis for phrase in group):
                page_errs.append(f"missing exact visible error {group!r}")
        try:
            assert_no_fake_zero_metrics(label, body)
        except CheckFailure as zerr:
            page_errs.append(str(zerr))
        if page_errs:
            msg = f"A4 #9 {label} ({elapsed:.2f}s): " + "; ".join(page_errs)
            print("FAIL " + msg, flush=True)
            failures.append(msg)
        else:
            print(f"PASS A4 #9 {label}: HTTP 200 in {elapsed:.2f}s (exact visible error, no fake 0)", flush=True)
        timings.append(f"{label}={elapsed:.2f}s")

    assert_no_php_errors(read_librenms_log_since(args.compose_file, args.project, log_path, log_offset), "akvorado-stopped")
    if failures:
        raise CheckFailure(" | ".join(failures))
    print("PASS A4 #9 Akvorado stopped (<15s, exact visible errors, no fake 0): " + ", ".join(timings), flush=True)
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
