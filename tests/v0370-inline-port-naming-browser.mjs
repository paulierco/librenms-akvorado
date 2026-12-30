/**
 * Real headless Chrome browser test for inline per-badge "Name this port" pencil icons
 * across all four tables:
 *   1. Top talkers (Service port)
 *   2. "Who talks to whom" (Service — By source and By destination)
 *   3. Top conversations (Service port)
 *   4. Conversation explorer (Destination port)
 *
 * Tests administrator vs normal user, multi-port rows, hover & keyboard focus on a single
 * badge (only one pencil visible, 0px layout shift), badge click filtering vs icon click
 * opening modal with prefilled protocol & port, touch device always-visible non-overlapping
 * pencils + tap behavior, and returning to the exact tab/who_by/filters/time range after save.
 */
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const repoRoot = path.resolve(__dirname, '..');

function extractTag(relPath, tag) {
  const src = fs.readFileSync(path.join(repoRoot, relPath), 'utf8');
  const re = new RegExp(`<${tag}\\b[^>]*>([\\s\\S]*?)<\\/${tag}>`, 'gi');
  return [...src.matchAll(re)].map((m) => m[1]).join('\n');
}

const panelCss = extractTag('resources/views/hooks/panel.blade.php', 'style');
const modalBlade = fs
  .readFileSync(path.join(repoRoot, 'resources/views/partials/name-port-modal.blade.php'), 'utf8')
  .replace(/\{\{--[\s\S]*?--\}\}/g, '')
  .replace(/\{\{\s*route\('akvorado\.port-names\.store'\)\s*\}\}/g, '/plugin/akvorado/port-names')
  .replace(/\{\{\s*route\('akvorado\.port-names\.update'\)\s*\}\}/g, '/plugin/akvorado/port-names/update')
  .replace(/\{\{\s*route\('akvorado\.port-names\.delete'\)\s*\}\}/g, '/plugin/akvorado/port-names/delete')
  .replace(/@csrf/g, '<input type="hidden" name="_token" value="test-csrf-token">');
const tooltipPartial = fs
  .readFileSync(path.join(repoRoot, 'resources/views/partials/tooltip.blade.php'), 'utf8')
  .replace(/\{\{--[\s\S]*?--\}\}/g, '');
const chartScript = extractTag('resources/views/hooks/chart-script.blade.php', 'script');

const chromeCandidates = [
  process.env.CHROME_BIN,
  '/usr/bin/google-chrome',
  '/usr/bin/chromium',
  '/usr/bin/chromium-browser',
].filter(Boolean);
const chromeBin = chromeCandidates.find((p) => fs.existsSync(p));
if (!chromeBin) {
  console.log('SKIP v0370-inline-port-naming-browser.mjs: Chrome/Chromium binary not found.');
  process.exit(0);
}

const PENCIL_SVG =
  '<svg viewBox="0 0 16 16" width="11" height="11" aria-hidden="true" focusable="false"><path fill="currentColor" d="M12.146 1.854a1.2 1.2 0 0 1 1.7 0l.3.3a1.2 1.2 0 0 1 0 1.7L6.3 11.7l-2.9.8a.4.4 0 0 1-.5-.5l.8-2.9 8.446-7.246zm.85.85a.2.2 0 0 0-.28 0L4.7 10.72l-.45 1.58 1.58-.45 8.016-8.016a.2.2 0 0 0 0-.28l-.85-.85z"/></svg>';

function pencilHtml(id, proto, port, opts = {}) {
  const isCustom = !!opts.isCustom;
  const both = !!opts.bothProtos;
  const mode = isCustom ? 'edit' : 'create';
  const entryProto = both ? '' : proto;
  const tip = isCustom ? 'Rename this port' : 'Name this port';
  const extra = isCustom
    ? ` data-current-name="${opts.currentName || ''}"${both ? ' data-both-protos="1"' : ''}`
    : '';
  return `<button id="${id}" type="button" class="akv-port-pencil" data-akv-name-port data-mode="${mode}" data-proto="${entryProto}" data-display-proto="${proto}" data-port="${port}"${extra} data-akv-tip="${tip}" aria-label="${tip} (${proto}/${port})">${PENCIL_SVG}</button>`;
}

function svcBadgeHtml(prefix, proto, port, svcName, isAdmin, isCustom = false, bothProtos = false) {
  const label = `${proto}/${port}`;
  const svcSpan = svcName ? ` <span class="akv-svc-name">${svcName}</span>` : '';
  const pencil = isAdmin
    ? pencilHtml(`${prefix}-pencil`, proto, port, { isCustom, currentName: svcName, bothProtos })
    : '';
  return `<span id="${prefix}-wrap" class="akv-svc-item"><a id="${prefix}-badge" class="akv-svc-badge" data-akv-filter-link href="?dst_port=${port}&proto=${proto === 'TCP' ? 6 : 17}#filtered-${prefix}" data-akv-tip="Filter to ${label}">${label}${svcSpan}</a>${pencil}</span>`;
}

function buildPage(reqUrl) {
  const u = new URL(reqUrl, 'http://127.0.0.1');
  const dark = u.searchParams.get('dark') === '1';
  const isAdmin = u.searchParams.get('role') !== 'user';
  const section = ['traffic', 'talkers', 'flows', 'health', 'sankey'].includes(u.searchParams.get('section') || '')
    ? u.searchParams.get('section')
    : 'talkers';
  const whoBy = u.searchParams.get('who_by') === 'destination' ? 'destination' : 'source';

  return `<!doctype html>
<html lang="en"${dark ? ' class="dark"' : ''}>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Akvorado v0.37.0 Inline Port Naming Test</title>
<style>
  * { box-sizing: border-box; }
  body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; margin: 0; padding: 14px; background: #f4f6f9; color: #1f2d42; font-size: 13px; }
  html.dark body { background: #22262b; color: #d5dae0; }
  .table-responsive { width: 100%; overflow-x: auto; }
  .form-control { width: 100%; padding: 6px 8px; border: 1px solid #cbd5e1; border-radius: 5px; font-size: 13px; }
  .btn { padding: 5px 10px; border-radius: 5px; border: 1px solid #cbd5e1; background: #fff; cursor: pointer; font-size: 12px; }
  .btn-primary { background: #2563eb; border-color: #2563eb; color: #fff; }
  ${panelCss}
</style>
${tooltipPartial}
</head>
<body>
<div class="akv-viz" data-akv-initialized="false" data-akv-initial-section="${section}" data-akv-base-url="${u.pathname}${u.search}">
  <div class="akv-nav" role="tablist">
    <button type="button" role="tab" aria-selected="${section === 'traffic'}" data-akv-tab="traffic">Traffic &amp; charts</button>
    <button type="button" role="tab" aria-selected="${section === 'talkers'}" data-akv-tab="talkers">Top talkers</button>
    <button type="button" role="tab" aria-selected="${section === 'flows'}" data-akv-tab="flows">Conversations</button>
  </div>

  <div class="akv-grid">
    <!-- 1. Top talkers -->
    <div class="akv-card akv-full akv-pad akv-section" data-akv-section="talkers" ${section !== 'talkers' ? 'hidden' : ''}>
      <h4>Top by Source IP</h4>
      <div class="table-responsive">
        <table id="tbl-top-talkers" class="akv-table akv-rank-table">
          <thead><tr><th>Source IP</th><th>Switch port</th><th>Service port</th><th class="akv-meter-col">Share</th><th>Avg L3 bitrate</th></tr></thead>
          <tbody>
            <tr>
              <td>198.51.100.10</td>
              <td><span class="akv-port-badge">1/1/1</span></td>
              <td>
                <span class="akv-port-cell">
                  ${svcBadgeHtml('tt-1', 'TCP', '54976', '', isAdmin, false)}
                  ${svcBadgeHtml('tt-2', 'TCP', '445', 'SMB', isAdmin, false)}
                  ${svcBadgeHtml('tt-custom', 'UDP', '51835', 'CorpVPN', isAdmin, true, false)}
                  ${svcBadgeHtml('tt-both', 'TCP', '8443', 'UniFi', isAdmin, true, true)}
                  <span id="tt-more" class="akv-port-more" tabindex="0" role="button" data-akv-tip="1 additional port">+1</span>
                </span>
              </td>
              <td class="akv-meter-col"><div class="akv-meter"><span style="width:90%"></span></div></td>
              <td id="tt-rate">193.23 Mbps</td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- 2. Who talks to whom -->
    <div class="akv-card akv-full akv-pad akv-section" data-akv-section="talkers" ${section !== 'talkers' ? 'hidden' : ''}>
      <div class="akv-who-head">
        <div><h4>Who talks to whom</h4></div>
        <div class="akv-who-switch" role="tablist" data-akv-who-switch>
          <button type="button" role="tab" id="akv-who-tab-source" aria-selected="${whoBy === 'source'}" tabindex="${whoBy === 'source' ? '0' : '-1'}" data-akv-who-by="source">By source</button>
          <button type="button" role="tab" id="akv-who-tab-destination" aria-selected="${whoBy === 'destination'}" tabindex="${whoBy === 'destination' ? '0' : '-1'}" data-akv-who-by="destination">By destination</button>
        </div>
      </div>
      <div id="akv-who-panel-source" data-akv-who-panel="source" ${whoBy !== 'source' ? 'hidden' : ''}>
        <div class="table-responsive">
          <table id="tbl-who-src" class="akv-table akv-who-table">
            <thead><tr><th>Source and its destinations</th><th>Switch port</th><th>Service</th><th>Avg L3 bitrate</th></tr></thead>
            <tbody>
              <tr class="akv-who-group"><td>198.51.100.10</td><td>1/1/1</td><td>—</td><td>193.23 Mbps</td></tr>
              <tr class="akv-who-peer">
                <td>→ 203.0.113.20</td>
                <td>2/1/1</td>
                <td>
                  <span class="akv-port-cell">
                    ${svcBadgeHtml('who-1', 'UDP', '51820', 'WireGuard', isAdmin, false)}
                    ${svcBadgeHtml('who-2', 'TCP', '873', 'rsync', isAdmin, false)}
                    ${svcBadgeHtml('who-custom', 'UDP', '51835', 'CorpVPN', isAdmin, true)}
                  </span>
                </td>
                <td id="who-rate">155.00 Mbps</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
      <div id="akv-who-panel-destination" data-akv-who-panel="destination" ${whoBy !== 'destination' ? 'hidden' : ''}>
        <div class="table-responsive">
          <table id="tbl-who-dst" class="akv-table akv-who-table">
            <thead><tr><th>Destination and its sources</th><th>Switch port</th><th>Service</th><th>Avg L3 bitrate</th></tr></thead>
            <tbody>
              <tr class="akv-who-group"><td>203.0.113.20</td><td>2/1/1</td><td>—</td><td>155.00 Mbps</td></tr>
              <tr class="akv-who-peer">
                <td>← 198.51.100.10</td>
                <td>1/1/1</td>
                <td>
                  <span class="akv-port-cell">
                    ${svcBadgeHtml('whodst-1', 'UDP', '51820', 'WireGuard', isAdmin, false)}
                    ${svcBadgeHtml('whodst-2', 'TCP', '873', 'rsync', isAdmin, false)}
                  </span>
                </td>
                <td>155.00 Mbps</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- 3. Top conversations -->
    <div class="akv-card akv-full akv-pad akv-section" data-akv-section="flows" ${section !== 'flows' ? 'hidden' : ''}>
      <h4>Top conversations</h4>
      <div class="table-responsive">
        <table id="tbl-top-conv" class="akv-table">
          <thead><tr><th>Source</th><th>Destination</th><th>Switch port</th><th>Service port</th><th>Avg L3 bitrate</th></tr></thead>
          <tbody>
            <tr>
              <td>198.51.100.10</td>
              <td>203.0.113.20</td>
              <td>1/1/1 → 2/1/1</td>
              <td>
                <span class="akv-port-cell">
                  ${svcBadgeHtml('tc-1', 'TCP', '445', 'SMB', isAdmin, false)}
                  ${svcBadgeHtml('tc-2', 'TCP', '54976', '', isAdmin, false)}
                  ${svcBadgeHtml('tc-custom', 'UDP', '51835', 'CorpVPN', isAdmin, true)}
                </span>
              </td>
              <td id="tc-rate">195.14 Mbps</td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- 4. Conversation explorer -->
    <div class="akv-card akv-full akv-pad akv-section" data-akv-section="flows" ${section !== 'flows' ? 'hidden' : ''}>
      <h4>Conversation explorer — protocol and destination port</h4>
      <div class="table-responsive">
        <table id="tbl-conv-exp" class="akv-table">
          <thead><tr><th>Source IP</th><th>Destination IP</th><th>Switch port</th><th>Protocol</th><th>Destination port</th><th>Avg L3 bitrate</th></tr></thead>
          <tbody>
            <tr>
              <td>198.51.100.10</td><td>203.0.113.20</td><td>1/1/1 → 2/1/1</td><td>UDP</td>
              <td>
                <span id="ce-1-wrap" class="akv-svc-item">
                  <a id="ce-1-badge" data-akv-filter-link href="?dst_port=51820#filtered-ce-1">51820</a>
                  <span class="akv-svc-tag">WireGuard</span>
                  <a class="akv-exclude-btn" data-akv-filter-link href="?exclude_port=51820" aria-label="Exclude port 51820">−</a>
                  ${isAdmin ? pencilHtml('ce-1-pencil', 'UDP', '51820') : ''}
                </span>
              </td>
              <td id="ce-rate">103.96 Mbps</td>
            </tr>
            <tr>
              <td>198.51.100.10</td><td>203.0.113.20</td><td>1/1/1 → 2/1/1</td><td>UDP</td>
              <td>
                <span id="ce-custom-wrap" class="akv-svc-item">
                  <a id="ce-custom-badge" data-akv-filter-link href="?dst_port=51835">51835</a>
                  <span class="akv-svc-tag">CorpVPN</span>
                  <a class="akv-exclude-btn" data-akv-filter-link href="?exclude_port=51835" aria-label="Exclude port 51835">−</a>
                  ${isAdmin ? pencilHtml('ce-custom-pencil', 'UDP', '51835', { isCustom: true, currentName: 'CorpVPN' }) : ''}
                </span>
              </td>
              <td>95.00 Mbps</td>
            </tr>
            <tr>
              <td>198.51.100.12</td><td>203.0.113.22</td><td>1/1/2</td><td>Unclassified</td>
              <td><span id="ce-unclass-wrap" class="akv-svc-item"><a data-akv-filter-link href="?dst_port=0">Unclassified</a></span></td>
              <td>25.00 Mbps</td>
            </tr>
            <tr>
              <td>198.51.100.12</td><td>203.0.113.22</td><td>1/1/2</td><td>TCP</td>
              <td><span id="ce-other-wrap" class="akv-svc-item"><span>Other</span></span></td>
              <td>15.00 Mbps</td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
  <script type="application/json" class="akv-chart-payload">{"main":{},"ports":{},"rankings":{},"donut":[]}</script>
  <script>${chartScript}</script>
  ${isAdmin ? modalBlade : ''}
</div>
</body>
</html>`;
}

const savedPayloads = [];
const updatedPayloads = [];
const deletedPayloads = [];
const server = http.createServer((req, res) => {
  if (req.method === 'POST' && (req.url === '/plugin/akvorado/port-names' || req.url === '/plugin/akvorado/port-names/update' || req.url === '/plugin/akvorado/port-names/delete')) {
    let body = '';
    req.on('data', (chunk) => { body += String(chunk); });
    req.on('end', () => {
      try {
        const parsed = JSON.parse(body);
        if (req.url === '/plugin/akvorado/port-names/update') updatedPayloads.push(parsed);
        else if (req.url === '/plugin/akvorado/port-names/delete') deletedPayloads.push(parsed);
        else savedPayloads.push(parsed);
      } catch {}
      res.writeHead(200, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify({ ok: true, message: 'OK.' }));
    });
    return;
  }
  res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
  res.end(buildPage(req.url || '/'));
});
await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
const port = server.address().port;
const baseUrl = `http://127.0.0.1:${port}`;

const cdpPort = 19730 + Math.floor(Math.random() * 80);
const userDataDir = `/tmp/akv-v0370-inline-${cdpPort}`;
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
if (captureDir) fs.mkdirSync(captureDir, { recursive: true });

async function capture(name) {
  if (!captureDir) return;
  const metrics = await cdp('Page.getLayoutMetrics');
  const h = Math.ceil(metrics.contentSize?.height || 700);
  const w = Math.ceil(metrics.cssVisualViewport?.clientWidth || 1280);
  const shot = await cdp('Page.captureScreenshot', {
    format: 'png',
    clip: { x: 0, y: 0, width: w, height: h, scale: 1 },
    captureBeyondViewport: true,
  });
  fs.writeFileSync(path.join(captureDir, `${name}.png`), Buffer.from(shot.data, 'base64'));
}

async function centerOf(id) {
  return evalJs(`(function(){
    var el = document.getElementById(${JSON.stringify(id)});
    el.scrollIntoView({ block: 'center' });
    var r = el.getBoundingClientRect();
    return { x: r.x + r.width / 2, y: r.y + r.height / 2 };
  })()`);
}

async function assertHoverAndKeyboard(label, firstId, siblingId, rateId, expectedProto, expectedPort) {
  // Move pointer away to measure rest state
  await cdp('Input.dispatchMouseEvent', { type: 'mouseMoved', x: 2, y: 2 });
  await sleep(160);

  const rest = await evalJs(`(function(){
    var p1 = document.getElementById(${JSON.stringify(firstId + '-pencil')});
    var p2 = ${siblingId ? `document.getElementById(${JSON.stringify(siblingId + '-pencil')})` : 'null'};
    var b1 = document.getElementById(${JSON.stringify(firstId + '-badge')}).getBoundingClientRect();
    var b2 = ${siblingId ? `document.getElementById(${JSON.stringify(siblingId + '-badge')}).getBoundingClientRect()` : 'null'};
    var rate = document.getElementById(${JSON.stringify(rateId)}).getBoundingClientRect();
    return {
      p1Op: getComputedStyle(p1).opacity,
      p1Pe: getComputedStyle(p1).pointerEvents,
      p2Op: p2 ? getComputedStyle(p2).opacity : null,
      b1x: b1.x, b1y: b1.y, b2x: b2 ? b2.x : null, rx: rate.x,
    };
  })()`);
  assert.equal(rest.p1Op, '0', `${label}: pencil must be opacity 0 at rest`);
  assert.equal(rest.p1Pe, 'none', `${label}: pencil must have pointer-events none at rest`);
  if (siblingId) assert.equal(rest.p2Op, '0', `${label}: sibling pencil must be opacity 0 at rest`);

  // Hover ONLY badge #1
  const pt1 = await centerOf(`${firstId}-badge`);
  await cdp('Input.dispatchMouseEvent', { type: 'mouseMoved', x: pt1.x, y: pt1.y });
  await sleep(160);

  const hov = await evalJs(`(function(){
    var p1 = document.getElementById(${JSON.stringify(firstId + '-pencil')});
    var p2 = ${siblingId ? `document.getElementById(${JSON.stringify(siblingId + '-pencil')})` : 'null'};
    var b1 = document.getElementById(${JSON.stringify(firstId + '-badge')}).getBoundingClientRect();
    var b2 = ${siblingId ? `document.getElementById(${JSON.stringify(siblingId + '-badge')}).getBoundingClientRect()` : 'null'};
    var rate = document.getElementById(${JSON.stringify(rateId)}).getBoundingClientRect();
    return {
      p1Op: getComputedStyle(p1).opacity,
      p1Pe: getComputedStyle(p1).pointerEvents,
      p2Op: p2 ? getComputedStyle(p2).opacity : null,
      b1x: b1.x, b1y: b1.y, b2x: b2 ? b2.x : null, rx: rate.x,
    };
  })()`);
  assert.equal(hov.p1Op, '1', `${label}: hovering badge reveals its pencil`);
  assert.equal(hov.p1Pe, 'auto', `${label}: hovering badge makes pencil clickable`);
  if (siblingId) assert.equal(hov.p2Op, '0', `${label}: sibling badge pencil in same row MUST stay hidden (only one pencil shown)`);
  assert.ok(Math.abs(hov.b1x - rest.b1x) < 0.1 && Math.abs(hov.b1y - rest.b1y) < 0.1, `${label}: zero layout shift on badge #1 on hover`);
  if (siblingId) assert.ok(Math.abs(hov.b2x - rest.b2x) < 0.1, `${label}: zero layout shift on badge #2 on hover`);
  assert.ok(Math.abs(hov.rx - rest.rx) < 0.1, `${label}: zero layout shift on bitrate column on hover`);

  // Click pencil icon -> opens modal with exact protocol & port, does NOT follow filter href
  const penPt = await centerOf(`${firstId}-pencil`);
  await cdp('Input.dispatchMouseEvent', { type: 'mouseMoved', x: penPt.x, y: penPt.y });
  await sleep(60);
  await cdp('Input.dispatchMouseEvent', { type: 'mousePressed', x: penPt.x, y: penPt.y, button: 'left', clickCount: 1 });
  await cdp('Input.dispatchMouseEvent', { type: 'mouseReleased', x: penPt.x, y: penPt.y, button: 'left', clickCount: 1 });
  await sleep(80);
  const modalOnClick = await evalJs(`(function(){
    var m = document.querySelector('[data-akv-name-port-modal]');
    return {
      open: !!(m && !m.hidden),
      proto: m ? m.querySelector('[name="protocol"]').value : '',
      port: m ? m.querySelector('[name="port"]').value : '',
      hash: location.hash,
    };
  })()`);
  assert.equal(modalOnClick.open, true, `${label}: clicking pencil opens Name-this-port modal`);
  assert.equal(modalOnClick.proto, expectedProto, `${label}: modal prefilled protocol=${expectedProto}`);
  assert.equal(modalOnClick.port, expectedPort, `${label}: modal prefilled port=${expectedPort}`);
  assert.equal(modalOnClick.hash, '', `${label}: clicking pencil must NOT navigate filter link`);

  // Close with Escape
  await cdp('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Escape', code: 'Escape' });
  await sleep(60);
  const closed = await evalJs(`document.querySelector('[data-akv-name-port-modal]').hidden`);
  assert.equal(closed, true, `${label}: Escape closes modal`);

  // Move pointer away -> test KEYBOARD focus on badge #1 -> reveals ONLY badge #1's pencil with 0px shift -> Tab/focus pencil -> Enter opens modal
  await cdp('Input.dispatchMouseEvent', { type: 'mouseMoved', x: 2, y: 2 });
  await sleep(160);
  await evalJs(`document.getElementById(${JSON.stringify(firstId + '-badge')}).focus()`);
  await sleep(160);
  const kbFocus = await evalJs(`(function(){
    var p1 = document.getElementById(${JSON.stringify(firstId + '-pencil')});
    var p2 = ${siblingId ? `document.getElementById(${JSON.stringify(siblingId + '-pencil')})` : 'null'};
    var b1 = document.getElementById(${JSON.stringify(firstId + '-badge')}).getBoundingClientRect();
    return { p1Op: getComputedStyle(p1).opacity, p2Op: p2 ? getComputedStyle(p2).opacity : null, b1x: b1.x };
  })()`);
  assert.equal(kbFocus.p1Op, '1', `${label}: keyboard focus on badge reveals its pencil`);
  if (siblingId) assert.equal(kbFocus.p2Op, '0', `${label}: keyboard focus on badge #1 keeps badge #2 pencil hidden`);
  assert.ok(Math.abs(kbFocus.b1x - rest.b1x) < 0.1, `${label}: zero layout shift on keyboard focus`);

  // Focus pencil and activate with real Enter key press (CDP requires text:'\r' for native button click)
  await evalJs(`document.getElementById(${JSON.stringify(firstId + '-pencil')}).focus()`);
  await sleep(60);
  const activeId = await evalJs(`document.activeElement ? document.activeElement.id : ''`);
  assert.equal(activeId, `${firstId}-pencil`, `${label}: pencil button is keyboard-focusable`);
  await cdp('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13, text: '\r' });
  await cdp('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13 });
  await sleep(80);
  const kbModal = await evalJs(`(function(){
    var m = document.querySelector('[data-akv-name-port-modal]');
    return { open: !!(m && !m.hidden), proto: m.querySelector('[name="protocol"]').value, port: m.querySelector('[name="port"]').value };
  })()`);
  assert.equal(kbModal.open, true, `${label}: keyboard Enter on pencil opens modal`);
  assert.equal(kbModal.proto, expectedProto);
  assert.equal(kbModal.port, expectedPort);
  await cdp('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Escape', code: 'Escape' });
  await sleep(60);
}

try {
  await cdp('Page.enable');
  await cdp('Runtime.enable');
  await cdp('Emulation.setDeviceMetricsOverride', { width: 1280, height: 960, deviceScaleFactor: 1, mobile: false });
  await cdp('Page.bringToFront');

  // === 1. ADMIN DESKTOP: Top talkers + Who talks to whom ===
  await cdp('Page.navigate', { url: `${baseUrl}/?period=360&src=198.51.100.10&port=55&section=talkers` });
  await sleep(300);

  // Check custom badge HAS a rename pencil with tooltip "Rename this port" (v0.37.1)
  const customPencilInfo = await evalJs(`(function(){
    var p = document.getElementById('tt-custom-pencil');
    return p ? { mode: p.getAttribute('data-mode'), tip: p.getAttribute('data-akv-tip'), name: p.getAttribute('data-current-name') } : null;
  })()`);
  assert.equal(customPencilInfo?.mode, 'edit', 'Custom-named port badge must have an edit pencil icon');
  assert.equal(customPencilInfo?.tip, 'Rename this port', 'Custom-named port pencil tooltip must say "Rename this port"');
  assert.equal(customPencilInfo?.name, 'CorpVPN');

  // Click pencil on protocol-less custom port (8443=UniFi) -> "Rename port", prefilled, locked proto/port, both-protocols notice, Remove button
  await evalJs(`document.getElementById('tt-both-pencil').click()`);
  await sleep(80);
  const bothModal = await evalJs(`(function(){
    var m = document.querySelector('[data-akv-name-port-modal]');
    var proto = m.querySelector('[name="protocol"]');
    var port = m.querySelector('[name="port"]');
    var name = m.querySelector('[name="name"]');
    var note = m.querySelector('[data-akv-name-port-both-note]');
    var rem = m.querySelector('[data-akv-name-port-remove]');
    return {
      open: !m.hidden,
      title: m.querySelector('[data-akv-name-port-title]').textContent.trim(),
      protoVal: proto.value,
      protoDisabled: proto.disabled,
      portVal: port.value,
      portReadOnly: port.readOnly,
      nameVal: name.value,
      noteHidden: note.hidden,
      noteText: note.textContent.trim(),
      removeHidden: rem.hidden,
      removeText: rem.textContent.trim(),
    };
  })()`);
  assert.equal(bothModal.open, true);
  assert.equal(bothModal.title, 'Rename port');
  assert.equal(bothModal.protoVal, '');
  assert.equal(bothModal.protoDisabled, true, 'Protocol cannot be changed in Rename port dialog');
  assert.equal(bothModal.portVal, '8443');
  assert.equal(bothModal.portReadOnly, true, 'Port cannot be changed in Rename port dialog');
  assert.equal(bothModal.nameVal, 'UniFi');
  assert.equal(bothModal.noteHidden, false, 'Protocol-less entry shows both TCP & UDP note');
  assert.equal(bothModal.noteText, 'This name is used for both TCP and UDP');
  assert.equal(bothModal.removeHidden, false, 'Rename dialog shows Remove custom name button');
  assert.equal(bothModal.removeText, 'Remove custom name');
  await cdp('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Escape', code: 'Escape' });
  await sleep(60);

  // Rename custom UDP/51835 (CorpVPN -> WireGuard-HQ) and verify payload + return URL
  await evalJs(`document.getElementById('tt-custom-pencil').click()`);
  await sleep(80);
  const renameModalState = await evalJs(`(function(){
    var m = document.querySelector('[data-akv-name-port-modal]');
    return {
      title: m.querySelector('[data-akv-name-port-title]').textContent.trim(),
      name: m.querySelector('[name="name"]').value,
      proto: m.querySelector('[name="protocol"]').value,
      protoDisabled: m.querySelector('[name="protocol"]').disabled,
      bothHidden: m.querySelector('[data-akv-name-port-both-note]').hidden,
    };
  })()`);
  assert.equal(renameModalState.title, 'Rename port');
  assert.equal(renameModalState.name, 'CorpVPN');
  assert.equal(renameModalState.proto, 'UDP');
  assert.equal(renameModalState.protoDisabled, true);
  assert.equal(renameModalState.bothHidden, true);
  await evalJs(`(function(){
    var f = document.querySelector('[data-akv-name-port-form]');
    f.querySelector('[name="name"]').value = 'WireGuard-HQ';
    f.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  })()`);
  await sleep(550);
  assert.equal(updatedPayloads[0]?.protocol, 'UDP');
  assert.equal(updatedPayloads[0]?.port, '51835');
  assert.equal(updatedPayloads[0]?.old_name, 'CorpVPN');
  assert.equal(updatedPayloads[0]?.name, 'WireGuard-HQ');

  // Remove custom UDP/51835 via "Remove custom name" button and verify payload + return URL
  await evalJs(`document.getElementById('tt-custom-pencil').click()`);
  await sleep(80);
  await evalJs(`document.querySelector('[data-akv-name-port-remove]').click()`);
  await sleep(550);
  assert.equal(deletedPayloads[0]?.protocol, 'UDP');
  assert.equal(deletedPayloads[0]?.port, '51835');
  assert.equal(deletedPayloads[0]?.old_name, 'CorpVPN');
  const afterRemoveUrl = await evalJs(`location.href`);
  assert.match(afterRemoveUrl, /period=360/, 'Remove preserves time range');
  assert.match(afterRemoveUrl, /src=198\.51\.100\.10/, 'Remove preserves filter src');
  assert.match(afterRemoveUrl, /section=talkers/, 'Remove preserves active tab');

  await assertHoverAndKeyboard('Top talkers', 'tt-1', 'tt-2', 'tt-rate', 'TCP', '54976');
  // Capture desktop light screenshot while hovering tt-1 badge
  const ttPt = await centerOf('tt-1-badge');
  await cdp('Input.dispatchMouseEvent', { type: 'mouseMoved', x: ttPt.x, y: ttPt.y });
  await sleep(160);
  await capture('v0370-inline-light-talkers');

  await assertHoverAndKeyboard('Who talks to whom', 'who-1', 'who-2', 'who-rate', 'UDP', '51820');

  // Clicking the badge itself MUST follow its filter link and NOT open the modal
  const badgeHref = await evalJs(`document.getElementById('tt-1-badge').getAttribute('href')`);
  assert.match(badgeHref, /dst_port=54976/, 'Badge href filters dst_port');
  await evalJs(`(function(){
    window.__badgeFiltered = null;
    document.getElementById('tt-1-badge').addEventListener('click', function(ev){
      ev.preventDefault();
      window.__badgeFiltered = this.getAttribute('href');
    }, { once: true });
  })()`);
  const bPt = await centerOf('tt-1-badge');
  await cdp('Input.dispatchMouseEvent', { type: 'mousePressed', x: bPt.x, y: bPt.y, button: 'left', clickCount: 1 });
  await cdp('Input.dispatchMouseEvent', { type: 'mouseReleased', x: bPt.x, y: bPt.y, button: 'left', clickCount: 1 });
  await sleep(80);
  const badgeClickRes = await evalJs(`({ filtered: window.__badgeFiltered, modalHidden: document.querySelector('[data-akv-name-port-modal]').hidden })`);
  assert.match(String(badgeClickRes.filtered), /dst_port=54976/, 'Clicking badge triggers filter link');
  assert.equal(badgeClickRes.modalHidden, true, 'Clicking badge must NOT open Name-this-port modal');

  // === 2. ADMIN DESKTOP: Switch to Conversations tab (Top conversations + Conversation explorer) ===
  await evalJs(`document.querySelector('[data-akv-tab="flows"]').click()`);
  await sleep(200);
  const ceNoBadPencils = await evalJs(`!document.querySelector('#ce-unclass-wrap .akv-port-pencil, #ce-other-wrap .akv-port-pencil') && !!document.querySelector('#ce-custom-wrap .akv-port-pencil')`);
  assert.equal(ceNoBadPencils, true, 'Conversation explorer shows rename pencil on custom port and hides pencil for Unclassified and Other');

  await assertHoverAndKeyboard('Top conversations', 'tc-1', 'tc-2', 'tc-rate', 'TCP', '445');
  await assertHoverAndKeyboard('Conversation explorer', 'ce-1', null, 'ce-rate', 'UDP', '51820');

  // === 3. SAVE AND RETURN TO SAME TAB, FILTERS, AND TIME RANGE ===
  // 3a. From Conversations tab with rolling period + filters
  await evalJs(`document.getElementById('ce-1-pencil').click()`);
  await sleep(80);
  await evalJs(`(function(){
    var f = document.querySelector('[data-akv-name-port-form]');
    f.querySelector('[name="name"]').value = 'OfficeVPN';
    f.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  })()`);
  await sleep(600);
  const afterSaveFlows = await evalJs(`({ href: location.href, activeTab: document.querySelector('[data-akv-tab][aria-selected="true"]').dataset.akvTab })`);
  assert.match(afterSaveFlows.href, /period=360/, 'After save preserves time range period=360');
  assert.match(afterSaveFlows.href, /src=198\.51\.100\.10/, 'After save preserves filter src');
  assert.match(afterSaveFlows.href, /port=55/, 'After save preserves filter port');
  assert.match(afterSaveFlows.href, /section=flows/, 'After save preserves Conversations tab');
  assert.equal(afterSaveFlows.activeTab, 'flows', 'Conversations tab stays active after reload');
  assert.equal(savedPayloads[0]?.protocol, 'UDP');
  assert.equal(savedPayloads[0]?.port, '51820');
  assert.equal(savedPayloads[0]?.name, 'OfficeVPN');

  // 3b. From Top talkers + By destination with FIXED time range (start & end)
  await cdp('Page.navigate', { url: `${baseUrl}/?start=1700000000&end=1700003600&host=198.51.100.10&section=traffic` });
  await sleep(250);
  await evalJs(`document.querySelector('[data-akv-tab="talkers"]').click()`);
  await sleep(80);
  await evalJs(`document.getElementById('akv-who-tab-destination').click()`);
  await sleep(80);
  await evalJs(`document.getElementById('whodst-1-pencil').click()`);
  await sleep(80);
  await evalJs(`(function(){
    var f = document.querySelector('[data-akv-name-port-form]');
    f.querySelector('[name="name"]').value = 'SiteTunnel';
    f.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  })()`);
  await sleep(600);
  const afterSaveWho = await evalJs(`({
    href: location.href,
    activeTab: document.querySelector('[data-akv-tab][aria-selected="true"]').dataset.akvTab,
    whoDst: document.getElementById('akv-who-tab-destination').getAttribute('aria-selected'),
  })`);
  assert.match(afterSaveWho.href, /start=1700000000/, 'After save preserves fixed start timestamp');
  assert.match(afterSaveWho.href, /end=1700003600/, 'After save preserves fixed end timestamp');
  assert.match(afterSaveWho.href, /host=198\.51\.100\.10/, 'After save preserves host filter');
  assert.match(afterSaveWho.href, /section=talkers/, 'After save preserves Top talkers tab');
  assert.match(afterSaveWho.href, /who_by=destination/, 'After save preserves By destination view');
  assert.equal(afterSaveWho.activeTab, 'talkers');
  assert.equal(afterSaveWho.whoDst, 'true');

  // === 4. DARK MODE SCREENSHOT (Conversation explorer hover) ===
  await cdp('Page.navigate', { url: `${baseUrl}/?section=flows&dark=1` });
  await sleep(250);
  const cePt = await centerOf('ce-1-badge');
  await cdp('Input.dispatchMouseEvent', { type: 'mouseMoved', x: cePt.x, y: cePt.y });
  await sleep(160);
  await capture('v0370-inline-dark-flows');

  // === 5. TOUCH DEVICE (hover: none, pointer: coarse, 390px) ===
  await cdp('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 2, mobile: true });
  await cdp('Emulation.setTouchEmulationEnabled', { enabled: true, maxTouchPoints: 5 });
  await cdp('Emulation.setEmulatedMedia', {
    features: [
      { name: 'hover', value: 'none' },
      { name: 'pointer', value: 'coarse' },
    ],
  });
  await cdp('Page.navigate', { url: `${baseUrl}/?section=talkers` });
  await sleep(300);

  const touchState = await evalJs(`(function(){
    var p1 = document.getElementById('tt-1-pencil');
    var p2 = document.getElementById('tt-2-pencil');
    var b2 = document.getElementById('tt-2-badge');
    var wp1 = document.getElementById('who-1-pencil');
    var rP1 = p1.getBoundingClientRect();
    var rB2 = b2.getBoundingClientRect();
    return {
      p1Op: getComputedStyle(p1).opacity,
      p1Pos: getComputedStyle(p1).position,
      p2Op: getComputedStyle(p2).opacity,
      wp1Op: getComputedStyle(wp1).opacity,
      nonOverlapping: (rP1.right <= rB2.left + 1) || (rB2.top >= rP1.bottom - 1),
    };
  })()`);
  assert.equal(touchState.p1Op, '1', 'Touch device: pencil #1 always visible');
  assert.equal(touchState.p1Pos, 'static', 'Touch device: pencil sits inline (no overlap)');
  assert.equal(touchState.p2Op, '1', 'Touch device: pencil #2 always visible');
  assert.equal(touchState.wp1Op, '1', 'Touch device: Who talks to whom pencil always visible');
  assert.equal(touchState.nonOverlapping, true, 'Touch device: pencil must not overlap neighboring badge');
  await capture('v0370-inline-touch-390');

  // Tap pencil on touch -> opens modal with prefilled TCP/54976
  await evalJs(`document.getElementById('tt-1-pencil').click()`);
  await sleep(80);
  const touchModal = await evalJs(`(function(){
    var m = document.querySelector('[data-akv-name-port-modal]');
    return { open: !!(m && !m.hidden), proto: m.querySelector('[name="protocol"]').value, port: m.querySelector('[name="port"]').value };
  })()`);
  assert.equal(touchModal.open, true, 'Touch tap on pencil opens modal');
  assert.equal(touchModal.proto, 'TCP');
  assert.equal(touchModal.port, '54976');

  // === 6. NORMAL USER (non-admin): ZERO pencils & ZERO modal across all 4 tables ===
  await cdp('Emulation.setEmulatedMedia', { features: [] });
  await cdp('Emulation.setTouchEmulationEnabled', { enabled: false });
  await cdp('Emulation.setDeviceMetricsOverride', { width: 1280, height: 960, deviceScaleFactor: 1, mobile: false });
  await cdp('Page.navigate', { url: `${baseUrl}/?role=user&section=talkers` });
  await sleep(250);
  const userCount = await evalJs(`document.querySelectorAll('.akv-port-pencil, [data-akv-name-port], [data-akv-name-port-modal]').length`);
  assert.equal(userCount, 0, 'Normal user must see zero pencil icons and zero Name-this-port modal elements');

  assert.equal(errors.length, 0, `Expected zero JS console/runtime errors, got ${JSON.stringify(errors)}`);
  console.log('PASS v0370-inline-port-naming-browser.mjs: all 4 tables verified for admin & normal user, multi-port hover/keyboard/touch, 0px shift, return URL preserved, 0 JS errors');
} finally {
  try { ws.close(); } catch {}
  try { chrome.kill('SIGTERM'); } catch {}
  try { server.close(); } catch {}
  try { fs.rmSync(userDataDir, { recursive: true, force: true }); } catch {}
}
