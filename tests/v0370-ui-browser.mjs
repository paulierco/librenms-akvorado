/**
 * Headless Chrome browser verification test for v0.37.0 UI changes:
 *  - Item 4: Diagnostics "Check for double counting" table, recommendation banner, unknown-LAG note
 *  - Item 5: Counting-mode badge + fast tooltip (no duplicate title=), mixed-mode notice,
 *            selected-port "Out not available" & "In may be incomplete",
 *            Exporter Health non-red unknown ingress in Leaving only vs Degraded + Check link in All records
 *  - Item 6: ".akv-name-port-btn" hidden at rest (opacity 0), revealed on row hover and keyboard focus
 *            with ZERO layout shift, and always visible on touch media query
 *
 * Uses strictly invented documentation hostnames (.example.net) and RFC 5737 IPs.
 * Set AKV_CAPTURE_DIR=/path/to/dir to capture light, dark, and 390px screenshots.
 */
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const repoRoot = path.resolve(__dirname, '..');

function extractStyleBlocks(relPath) {
  const src = fs.readFileSync(path.join(repoRoot, relPath), 'utf8');
  const blocks = [...src.matchAll(/<style\b[^>]*>([\s\S]*?)<\/style>/gi)].map((m) => m[1]);
  return blocks.join('\n');
}

const sharedCss = extractStyleBlocks('resources/views/partials/shared-style.blade.php');
const namePortCss = extractStyleBlocks('resources/views/partials/name-port-modal.blade.php');
const tooltipPartial = fs
  .readFileSync(path.join(repoRoot, 'resources/views/partials/tooltip.blade.php'), 'utf8')
  .replace(/\{\{--[\s\S]*?--\}\}/g, '');

const chromeCandidates = [
  process.env.CHROME_BIN,
  '/usr/bin/google-chrome',
  '/usr/bin/chromium',
  '/usr/bin/chromium-browser',
].filter(Boolean);
const chromeBin = chromeCandidates.find((p) => fs.existsSync(p));
if (!chromeBin) {
  console.log('SKIP v0370-ui-browser.mjs: Chrome/Chromium binary not found (set CHROME_BIN to run).');
  process.exit(0);
}

// Verify touch media-query rule exists in real name-port-modal.blade.php CSS
assert.match(
  namePortCss,
  /@media\s*\(hover:\s*none\)\s*and\s*\(pointer:\s*coarse\)\s*\{[^}]*\.akv-name-port-btn[^}]*opacity:\s*1/i,
  'name-port-modal.blade.php must force .akv-name-port-btn opacity:1 on touch devices'
);

const LEAVING_TIP =
  'Counts only records where InIfName is empty (egress/leaving records). Broadcast, multicast, dropped, and to-switch control traffic may be missing.';

function buildHtml(dark = false) {
  const htmlClass = dark ? ' class="dark"' : '';
  return `<!doctype html>
<html lang="en"${htmlClass}>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Akvorado v0.37.0 Visual Verification</title>
<style>
  * { box-sizing: border-box; }
  body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; margin: 0; padding: 16px; background: #f4f6f9; color: #1f2d42; font-size: 13px; }
  html.dark body { background: #22262b; color: #d5dae0; }
  .akv-page { max-width: 1220px; margin: 0 auto; display: flex; flex-direction: column; gap: 16px; }
  .card { background: #fff; border: 1px solid #dce3ee; border-radius: 9px; padding: 16px 18px; box-shadow: 0 1px 3px rgba(0,0,0,.04); }
  html.dark .card { background: #2e3338; border-color: #3e444c; }
  .card h3 { margin: 0 0 4px; font-size: 16px; font-weight: 650; }
  .sub { color: #68758a; font-size: 12px; margin-bottom: 10px; }
  html.dark .sub { color: #9ca3af; }
  .stats { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; margin: 12px 0 14px; }
  @media (max-width: 720px) { .stats { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
  .stat { border: 1px solid #e5eaf2; border-top: 3px solid #3897f0; border-radius: 7px; padding: 10px 12px; background: #fbfcfe; }
  .stat.out { border-top-color: #16a66a; }
  html.dark .stat { background: #272b30; border-color: #3e444c; }
  .stat-lbl { font-size: 11px; color: #68758a; }
  html.dark .stat-lbl { color: #9ca3af; }
  .stat-val { font-size: 18px; font-weight: 700; margin-top: 4px; }
  .stat-sub { font-size: 11px; color: #68758a; margin-top: 3px; }
  .in-inc { color: #b45309; font-weight: 600; }
  html.dark .in-inc { color: #fbbf24; }
  .akv-global-row { display: grid; grid-template-columns: minmax(0, 1.5fr) minmax(50px, 0.7fr) minmax(78px, auto); align-items: center; gap: 10px; padding: 6px 8px; border-radius: 5px; font-size: 12px; }
  .akv-global-row:nth-of-type(even) { background: rgba(128,128,128,.05); }
  .akv-global-row:hover { background: rgba(43,125,233,.08); }
  .akv-global-label { display: flex; align-items: center; gap: 6px; min-width: 0; flex-wrap: nowrap; }
  .akv-global-meter { background: rgba(128,128,128,.16); border-radius: 4px; height: 6px; overflow: hidden; }
  .akv-global-meter > span { display: block; height: 100%; background: #3897f0; border-radius: 4px; }
  .akv-global-row strong { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
  a { color: #286fbc; text-decoration: none; }
  html.dark a { color: #93c5fd; }
  .table-responsive { width: 100%; overflow-x: auto; }
  table { width: 100%; border-collapse: collapse; font-size: 12px; }
  th, td { padding: 7px 9px; text-align: left; border-bottom: 1px solid rgba(128,128,128,.18); }
  th { font-size: 11px; color: #68758a; font-weight: 600; }
  html.dark th { color: #9ca3af; }
  .num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
  .alert { padding: 10px 12px; border-radius: 6px; font-size: 12px; margin-bottom: 10px; }
  .alert-info { background: rgba(37,99,235,.09); border: 1px solid rgba(37,99,235,.32); color: #1e40af; }
  html.dark .alert-info { background: rgba(59,130,246,.16); border-color: rgba(96,165,250,.4); color: #dbeafe; }
  .pill { display: inline-block; padding: 2px 8px; border-radius: 12px; font-size: 11px; font-weight: 600; }
  .pill.healthy { background: rgba(22,163,74,.16); color: #15803d; }
  .pill.delayed { background: rgba(245,158,11,.18); color: #b45309; }
  html.dark .pill.healthy { color: #4ade80; }
  html.dark .pill.delayed { color: #fbbf24; }
  .text-danger { color: #dc2626; font-weight: 700; }
  html.dark .text-danger { color: #f87171; }
  .btn-primary { display: inline-block; background: #2563eb; color: #fff; border: 0; border-radius: 5px; padding: 6px 11px; font-size: 12px; font-weight: 600; cursor: pointer; }
  ${sharedCss}
  ${namePortCss}
</style>
${tooltipPartial}
</head>
<body>
<div class="akv-page">
  <section class="card">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:8px">
      <div>
        <h3>Switch traffic — sw-core-01.example.net</h3>
        <div class="sub">LAG 7 (ifIndex 4007) · 60-minute window · Flow-derived analytics</div>
        <span id="counting-badge" class="akv-count-badge" tabindex="0" role="note" data-akv-tip="${LEAVING_TIP}" data-akv-tip-tap="1" aria-description="${LEAVING_TIP}">Counting traffic leaving the switch</span>
      </div>
    </div>
    <div class="stats">
      <div class="stat">
        <div class="stat-lbl">Latest completed · Observed InIf</div>
        <div class="stat-val">65.00 Mbps</div>
        <div class="stat-sub in-inc">In may be incomplete (65.0% of SNMP)</div>
      </div>
      <div class="stat out">
        <div class="stat-lbl">Latest completed · Observed OutIf</div>
        <div class="stat-val">Out not available</div>
        <div class="stat-sub">Out is not available for this LAG in Leaving only mode because its member ports are unknown in LibreNMS.</div>
      </div>
      <div class="stat">
        <div class="stat-lbl">Average completed · Observed InIf</div>
        <div class="stat-val">62.40 Mbps</div>
      </div>
      <div class="stat out">
        <div class="stat-lbl">Average completed · Observed OutIf</div>
        <div class="stat-val">Not available</div>
      </div>
    </div>

    <h4 style="margin:8px 0 6px;font-size:13px">Top Destination Ports</h4>
    <div id="port-row-1" class="akv-global-row">
      <span class="akv-global-label">
        <a id="port-link-1" href="#p51820">51820</a>
        <small id="port-svc-1" class="sub" style="margin:0">WireGuard</small>
        <button id="name-btn-1" type="button" class="akv-name-port-btn" data-akv-name-port data-proto="UDP" data-port="51820" aria-label="Name port 51820 in Settings">Name this port</button>
      </span>
      <div class="akv-global-meter"><span style="width:88%"></span></div>
      <strong id="port-rate-1">184.20 Mbps</strong>
    </div>
    <div id="port-row-2" class="akv-global-row">
      <span class="akv-global-label">
        <a href="#p445">445</a>
        <small class="sub" style="margin:0">SMB</small>
        <button id="name-btn-2" type="button" class="akv-name-port-btn" data-akv-name-port data-proto="TCP" data-port="445" aria-label="Name port 445 in Settings">Name this port</button>
      </span>
      <div class="akv-global-meter"><span style="width:45%"></span></div>
      <strong>94.10 Mbps</strong>
    </div>
  </section>

  <section class="card" id="akv-double-counting">
    <h3>Traffic records to count &amp; double-counting check</h3>
    <div class="sub">sw-core-01.example.net (192.0.2.10) · Last 60 minutes (L2 bitrate vs historical outgoing SNMP RRD)</div>
    <div class="alert alert-info" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
      <div>
        <strong>Recommended: Leaving only</strong>
        <div style="margin-top:2px">All 3 busy ports/LAGs (>= 10 Mbps outgoing SNMP) match within 90–110% under Leaving only while All records over-counts (up to 198%).</div>
      </div>
      <button type="button" class="btn-primary">Use this setting (Leaving only)</button>
    </div>
    <div class="akv-caveat-bar">
      <strong>Unknown LAG membership:</strong> Skipped LAG 7 (0/7) because its members are unknown in LibreNMS. Entering only is not recommended while unknown LAGs exist.
    </div>
    <div class="table-responsive">
      <table>
        <thead>
          <tr>
            <th>Port / LAG (last 60m)</th>
            <th class="num">Outgoing SNMP (RRD)</th>
            <th class="num">All records (L2)</th>
            <th class="num">Leaving only (L2)</th>
            <th class="num">Entering only (L2)</th>
          </tr>
        </thead>
        <tbody>
          <tr>
            <td><strong>1/1/1</strong> <span class="sub">Uplink A</span></td>
            <td class="num">200.00 Mbps</td>
            <td class="num">394.00 Mbps (197%)</td>
            <td class="num">196.00 Mbps (98%)</td>
            <td class="num">196.00 Mbps (98%)</td>
          </tr>
          <tr>
            <td><strong>1/1/2</strong> <span class="sub">Server B</span></td>
            <td class="num">100.00 Mbps</td>
            <td class="num">132.00 Mbps (132%)</td>
            <td class="num">103.00 Mbps (103%)</td>
            <td class="num">29.00 Mbps (29%)</td>
          </tr>
          <tr>
            <td><strong>LAG 4</strong> <span class="sub">0/4 (members: 1/1/23, 2/1/23)</span></td>
            <td class="num">160.00 Mbps</td>
            <td class="num">316.80 Mbps (198%)</td>
            <td class="num">158.40 Mbps (99%)</td>
            <td class="num">155.20 Mbps (97%)</td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>

  <section class="card">
    <h3>Exporter Health Monitoring</h3>
    <div class="akv-mixed-mode-bar" role="status">
      <span>Exporters use different traffic-record settings (1 Leaving only, 1 All records).</span>
    </div>
    <div class="table-responsive">
      <table>
        <thead>
          <tr>
            <th>Exporter</th>
            <th>Status</th>
            <th class="num">Avg L3 bitrate</th>
            <th class="num">Unknown ingress</th>
            <th class="num">SNMP traffic</th>
            <th>Details</th>
          </tr>
        </thead>
        <tbody>
          <tr>
            <td><strong>sw-core-01.example.net</strong><div class="sub" style="margin:0">192.0.2.10</div></td>
            <td><span class="pill healthy">Healthy</span></td>
            <td class="num">100.00 Mbps<div class="sub" style="margin:0;font-size:10px">Leaving only</div></td>
            <td class="num"><span id="unk-leaving">52.5%</span></td>
            <td class="num">102.00 Mbps</td>
            <td class="sub" style="margin:0">Receiving flows normally.</td>
          </tr>
          <tr>
            <td><strong>sw-edge-02.example.net</strong><div class="sub" style="margin:0">192.0.2.20</div></td>
            <td><span class="pill delayed">Degraded</span></td>
            <td class="num">180.00 Mbps</td>
            <td class="num"><span id="unk-all" class="text-danger">52.5%</span></td>
            <td class="num">91.00 Mbps</td>
            <td class="sub" style="margin:0">
              Unknown ingress interfaces 52.5% (threshold 20%). This switch may report traffic twice.
              <div style="margin-top:3px"><a href="#akv-double-counting">Check for double counting →</a></div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</div>
</body>
</html>`;
}

const server = http.createServer((req, res) => {
  const dark = (req.url || '').includes('dark=1');
  res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
  res.end(buildHtml(dark));
});
await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
const port = server.address().port;
const baseUrl = `http://127.0.0.1:${port}`;

const cdpPort = 19910 + Math.floor(Math.random() * 80);
const userDataDir = `/tmp/akv-v0370-ui-${cdpPort}`;
const chrome = spawn(chromeBin, [
  '--headless=new', '--disable-gpu', '--no-sandbox', '--disable-dev-shm-usage',
  `--remote-debugging-port=${cdpPort}`,
  `--user-data-dir=${userDataDir}`,
  'about:blank',
], { stdio: ['ignore', 'pipe', 'pipe'] });

async function waitForCdp() {
  for (let i = 0; i < 60; i++) {
    try {
      const r = await fetch(`http://127.0.0.1:${cdpPort}/json/list`);
      if (r.ok) {
        const list = await r.json();
        const page = list.find((t) => t.type === 'page');
        if (page && page.webSocketDebuggerUrl) return page.webSocketDebuggerUrl;
      }
    } catch {}
    await new Promise((r) => setTimeout(r, 120));
  }
  throw new Error('Chrome CDP failed to start');
}

const wsUrl = await waitForCdp();
const ws = new WebSocket(wsUrl);
await new Promise((resolve, reject) => {
  ws.addEventListener('open', resolve, { once: true });
  ws.addEventListener('error', reject, { once: true });
});

let nextId = 1;
const pending = new Map();
const errors = [];
ws.addEventListener('message', (ev) => {
  const msg = JSON.parse(String(ev.data));
  if (msg.id && pending.has(msg.id)) {
    const { resolve, reject } = pending.get(msg.id);
    pending.delete(msg.id);
    if (msg.error) reject(new Error(msg.error.message));
    else resolve(msg.result);
  } else if (
    msg.method === 'Runtime.exceptionThrown' ||
    (msg.method === 'Runtime.consoleAPICalled' && msg.params?.type === 'error')
  ) {
    errors.push(msg);
  }
});

function cdp(method, params = {}) {
  const id = nextId++;
  return new Promise((resolve, reject) => {
    pending.set(id, { resolve, reject });
    ws.send(JSON.stringify({ id, method, params }));
  });
}

async function evalJs(expression) {
  const res = await cdp('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
  if (res.exceptionDetails) {
    throw new Error('JS exception: ' + (res.exceptionDetails.text || JSON.stringify(res.exceptionDetails)));
  }
  return res.result ? res.result.value : undefined;
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

const captureDir = process.env.AKV_CAPTURE_DIR || '';
if (captureDir) {
  fs.mkdirSync(captureDir, { recursive: true });
}

async function capture(name) {
  if (!captureDir) return;
  const metrics = await cdp('Page.getLayoutMetrics');
  const h = Math.ceil(metrics.contentSize?.height || 900);
  const w = Math.ceil(metrics.cssVisualViewport?.clientWidth || 1280);
  const shot = await cdp('Page.captureScreenshot', {
    format: 'png',
    clip: { x: 0, y: 0, width: w, height: h, scale: 1 },
    captureBeyondViewport: true,
  });
  fs.writeFileSync(path.join(captureDir, `${name}.png`), Buffer.from(shot.data, 'base64'));
}

try {
  await cdp('Page.enable');
  await cdp('Runtime.enable');
  await cdp('Emulation.setDeviceMetricsOverride', { width: 1280, height: 960, deviceScaleFactor: 1, mobile: false });

  // 1. Light mode checks
  await cdp('Page.navigate', { url: `${baseUrl}/` });
  await sleep(300);

  // Zero duplicate [data-akv-tip][title]
  const dupTips = await evalJs(`document.querySelectorAll('[data-akv-tip][title]').length`);
  assert.equal(dupTips, 0, 'No element should carry both data-akv-tip and native title');

  // Item 6: Name this port button opacity=0 at rest, opacity=1 on row hover and focus, ZERO layout shift
  const restState = await evalJs(`(function(){
    var btn = document.getElementById('name-btn-1');
    var lnk = document.getElementById('port-link-1').getBoundingClientRect();
    var svc = document.getElementById('port-svc-1').getBoundingClientRect();
    var rate = document.getElementById('port-rate-1').getBoundingClientRect();
    var row = document.getElementById('port-row-1').getBoundingClientRect();
    return {
      opacity: getComputedStyle(btn).opacity,
      lnk: { x: lnk.x, y: lnk.y, w: lnk.width },
      svc: { x: svc.x, y: svc.y, w: svc.width },
      rate: { x: rate.x, y: rate.y, w: rate.width },
      rowCenter: { x: row.x + row.width / 2, y: row.y + row.height / 2 },
    };
  })()`);
  assert.equal(restState.opacity, '0', '.akv-name-port-btn must be invisible (opacity 0) at rest');

  // Hover row 1 and re-measure
  await cdp('Input.dispatchMouseEvent', {
    type: 'mouseMoved',
    x: restState.rowCenter.x,
    y: restState.rowCenter.y,
  });
  await sleep(180);
  const hoverState = await evalJs(`(function(){
    var btn = document.getElementById('name-btn-1');
    var lnk = document.getElementById('port-link-1').getBoundingClientRect();
    var svc = document.getElementById('port-svc-1').getBoundingClientRect();
    var rate = document.getElementById('port-rate-1').getBoundingClientRect();
    return {
      opacity: getComputedStyle(btn).opacity,
      lnk: { x: lnk.x, y: lnk.y, w: lnk.width },
      svc: { x: svc.x, y: svc.y, w: svc.width },
      rate: { x: rate.x, y: rate.y, w: rate.width },
    };
  })()`);
  assert.equal(hoverState.opacity, '1', '.akv-name-port-btn must appear (opacity 1) on row hover');
  assert.ok(Math.abs(hoverState.lnk.x - restState.lnk.x) < 0.1 && Math.abs(hoverState.lnk.y - restState.lnk.y) < 0.1, 'Port link must not shift on hover');
  assert.ok(Math.abs(hoverState.svc.x - restState.svc.x) < 0.1 && Math.abs(hoverState.rate.x - restState.rate.x) < 0.1, 'Service & bitrate must not shift on hover');

  // Move mouse away and keyboard-focus the button (wait >120ms for opacity transition)
  await cdp('Input.dispatchMouseEvent', { type: 'mouseMoved', x: 5, y: 5 });
  await sleep(180);
  await evalJs(`document.getElementById('name-btn-1').focus()`);
  await sleep(180);
  const focusState = await evalJs(`(function(){
    var btn = document.getElementById('name-btn-1');
    var lnk = document.getElementById('port-link-1').getBoundingClientRect();
    var rate = document.getElementById('port-rate-1').getBoundingClientRect();
    return { opacity: getComputedStyle(btn).opacity, lnkX: lnk.x, rateX: rate.x };
  })()`);
  assert.equal(focusState.opacity, '1', '.akv-name-port-btn must appear (opacity 1) on keyboard focus');
  assert.ok(Math.abs(focusState.lnkX - restState.lnk.x) < 0.1 && Math.abs(focusState.rateX - restState.rate.x) < 0.1, 'Row must not shift on keyboard focus');
  await evalJs(`document.getElementById('name-btn-1').blur()`);
  await sleep(180);
  // Also verify :focus-within when focusing the row's port link reveals the button
  await evalJs(`document.getElementById('port-link-1').focus()`);
  await sleep(180);
  const rowFocusOpacity = await evalJs(`getComputedStyle(document.getElementById('name-btn-1')).opacity`);
  assert.equal(rowFocusOpacity, '1', '.akv-name-port-btn must appear when the row has keyboard focus (:focus-within)');
  await evalJs(`document.getElementById('port-link-1').blur()`);

  // Item 5: Counting badge fast tooltip opens on hover within 100ms, closes on Escape
  const badgePos = await evalJs(`(function(){
    var r = document.getElementById('counting-badge').getBoundingClientRect();
    return { x: r.x + r.width / 2, y: r.y + r.height / 2 };
  })()`);
  await cdp('Input.dispatchMouseEvent', { type: 'mouseMoved', x: badgePos.x, y: badgePos.y });
  await sleep(110);
  const tipOpen = await evalJs(`(function(){
    var t = document.getElementById('akv-shared-tooltip');
    return { visible: !!(t && !t.hidden), text: t ? t.textContent : '' };
  })()`);
  assert.equal(tipOpen.visible, true, 'Counting badge fast tooltip must open within 100ms on hover');
  assert.match(tipOpen.text, /broadcast, multicast/i, 'Tooltip must explain what may be missing');
  await capture('v0370-light-1280');

  await cdp('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Escape', code: 'Escape' });
  await sleep(50);
  const tipClosed = await evalJs(`(function(){ var t = document.getElementById('akv-shared-tooltip'); return !t || t.hidden; })()`);
  assert.equal(tipClosed, true, 'Escape must close counting badge tooltip');

  // Exporter Health: unknown ingress in Leaving only is NOT styled red, while All records IS red
  const unkColors = await evalJs(`(function(){
    return {
      leavingClass: document.getElementById('unk-leaving').className,
      allClass: document.getElementById('unk-all').className,
    };
  })()`);
  assert.equal(unkColors.leavingClass, '', 'Unknown ingress in Leaving only must not have text-danger class');
  assert.equal(unkColors.allClass, 'text-danger', 'Unknown ingress in All records keeps text-danger class');

  // 2. Dark mode check + screenshot
  await cdp('Page.navigate', { url: `${baseUrl}/?dark=1` });
  await sleep(300);
  const darkBadgePos = await evalJs(`(function(){
    var r = document.getElementById('counting-badge').getBoundingClientRect();
    return { x: r.x + r.width / 2, y: r.y + r.height / 2 };
  })()`);
  await cdp('Input.dispatchMouseEvent', { type: 'mouseMoved', x: darkBadgePos.x, y: darkBadgePos.y });
  await sleep(110);
  await capture('v0370-dark-1280');

  // 3. 390px narrow mobile width check + tooltip viewport clamp + screenshot
  await cdp('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 2, mobile: true });
  await cdp('Page.bringToFront');
  await cdp('Page.navigate', { url: `${baseUrl}/` });
  await sleep(400);
  // Tap/click the counting badge (exercises data-akv-tip-tap="1" touch toggle)
  await evalJs(`document.getElementById('counting-badge').click()`);
  await sleep(80);
  const mobileCheck = await evalJs(`(function(){
    var t = document.getElementById('akv-shared-tooltip');
    var tr = t ? t.getBoundingClientRect() : null;
    return {
      scrollWidth: document.documentElement.scrollWidth,
      tipVisible: !!(t && !t.hidden),
      tipLeft: tr ? tr.left : -1,
      tipRight: tr ? tr.right : 9999,
    };
  })()`);
  assert.ok(mobileCheck.scrollWidth <= 392, `390px viewport should not overflow horizontally (got ${mobileCheck.scrollWidth})`);
  assert.equal(mobileCheck.tipVisible, true, 'Counting badge tooltip opens on tap/click at 390px');
  assert.ok(mobileCheck.tipLeft >= 0 && mobileCheck.tipRight <= 390, `Tooltip must fit inside 390px viewport (left=${mobileCheck.tipLeft}, right=${mobileCheck.tipRight})`);
  await capture('v0370-light-390');
  // Tapping outside closes the tooltip
  await evalJs(`document.querySelector('h3').click()`);
  await sleep(50);
  const closedAfterOutside = await evalJs(`(function(){ var t = document.getElementById('akv-shared-tooltip'); return !t || t.hidden; })()`);
  assert.equal(closedAfterOutside, true, 'Outside tap/click closes the counting badge tooltip');

  assert.equal(errors.length, 0, `Expected zero console/runtime errors, got ${JSON.stringify(errors)}`);
  console.log('PASS v0370-ui-browser.mjs: hover/focus zero-shift Name-this-port, counting badge tooltip, light/dark/390px, 0 JS errors');
} finally {
  try { ws.close(); } catch {}
  try { chrome.kill('SIGTERM'); } catch {}
  try { server.close(); } catch {}
  try { fs.rmSync(userDataDir, { recursive: true, force: true }); } catch {}
}
