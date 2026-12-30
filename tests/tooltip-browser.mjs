/**
 * Real headless Chrome browser test for Item 8 (shared fast tooltip).
 *
 * Verifies:
 *  1. Hover delay (appears within 100 ms, stays open when moving pointer onto the tooltip itself)
 *  2. Keyboard focus (opens immediately on focus, "+N" is focusable, aria-describedby wired)
 *  3. Escape closes the tooltip
 *  4. Touch (tapping "+N" or "?" opens it, tapping elsewhere closes it, tapping a link follows the link)
 *  5. Right edge of a horizontally scrolling table at 390px width (never clipped by table or screen edge)
 *  6. Name containing HTML rendered strictly via textContent (zero child nodes, zero XSS)
 *  7. One tooltip element per page, zero native title attributes on [data-akv-tip] elements, light & dark themes
 */
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const repoRoot = path.resolve(__dirname, '..');
const tooltipBlade = fs.readFileSync(path.join(repoRoot, 'resources/views/partials/tooltip.blade.php'), 'utf8');
// Strip Blade comment line so the pure HTML/CSS/JS partial mounts cleanly.
const tooltipPartial = tooltipBlade.replace(/\{\{--[\s\S]*?--\}\}/g, '');

const chromeCandidates = [
  process.env.CHROME_BIN,
  '/usr/bin/google-chrome',
  '/usr/bin/chromium',
  '/usr/bin/chromium-browser',
].filter(Boolean);
const chromeBin = chromeCandidates.find((p) => fs.existsSync(p));
if (!chromeBin) {
  console.log('SKIP tooltip-browser.mjs: Chrome/Chromium binary not found (set CHROME_BIN to run).');
  process.exit(0);
}

function buildHtml(dark = false) {
  const htmlClass = dark ? ' class="dark"' : '';
  return `<!doctype html>
<html lang="en"${htmlClass}>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Tooltip Test</title>
<style>
  * { box-sizing: border-box; }
  body { font-family: sans-serif; margin: 0; padding: 16px; background: #fff; color: #1f2937; font-size: 13px; }
  html.dark body { background: #1f2328; color: #e5e7eb; }
  .scroll-wrap { width: 100%; overflow-x: auto; border: 1px solid #cbd5e1; margin-top: 24px; }
  .wide-table { width: 820px; border-collapse: collapse; }
  .wide-table td { padding: 8px; border-bottom: 1px solid #e2e8f0; }
  .akv-port-badge { display: inline-block; padding: 2px 6px; border: 1px solid #94a3b8; border-radius: 4px; text-decoration: none; color: #2563eb; }
  .akv-port-more { display: inline-block; padding: 1px 6px; border-radius: 4px; background: #e2e8f0; color: #334155; cursor: help; }
  .akv-help-tip { display: inline-flex; align-items: center; justify-content: center; width: 18px; height: 18px; border-radius: 50%; border: 1px solid #94a3b8; cursor: help; }
  .akv-host-name { display: inline-block; max-width: 110px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
</style>
${tooltipPartial}
${tooltipPartial}
</head>
<body>
  <div id="empty-spot" style="height:28px;margin-bottom:12px;">Click/tap outside area</div>
  <div style="display:flex;gap:14px;align-items:center;flex-wrap:wrap;margin-top:40px;">
    <span id="help-q" class="akv-help-tip" tabindex="0" role="button" data-akv-tip="Completed buckets only; the still-filling current bucket is excluded." aria-label="Completed buckets only">?</span>
    <span id="plus-n" class="akv-port-more" tabindex="0" role="button" data-akv-tip="In: 2/1/21, 1/1/24&#10;Out: 1/1/23, 0/4" aria-label="2 additional switch ports. In: 2/1/21, 1/1/24; Out: 1/1/23, 0/4">+2</span>
    <a id="port-link" class="akv-port-badge" href="#followed-port" data-akv-tip="In: 2/1/21 — Uplink Trunk" aria-description="In: 2/1/21 — Uplink Trunk">2/1/21</a>
    <span id="xss-badge" class="akv-port-badge" tabindex="0" data-akv-tip="&lt;img src=x onerror=&quot;window.__akvXss=1&quot;&gt;&lt;b&gt;SQL &amp; Admin&lt;/b&gt;" aria-description="HTML test">TCP/9443</span>
    <a id="trunc-host" class="akv-host-name" href="#host-link" data-akv-tip="very-long-hostname-core-east-01.example.net" aria-description="very-long-hostname-core-east-01.example.net">very-long-hostname-core-east-01.example.net</a>
  </div>
  <div id="scroll-box" class="scroll-wrap">
    <table class="wide-table">
      <tr>
        <td style="width:680px">Wide leading columns inside a horizontally scrolling table</td>
        <td style="text-align:right;white-space:nowrap">
          <span id="edge-plus" class="akv-port-more" tabindex="0" role="button" data-akv-tip="In: 2/1/21, 1/1/24&#10;Out: 1/1/23, 0/4" aria-label="Edge badge">+2</span>
        </td>
      </tr>
    </table>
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

const cdpPort = 19820 + Math.floor(Math.random() * 150);
const userDataDir = `/tmp/akv-tip-test-${cdpPort}`;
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

async function centerOf(selector) {
  return evalJs(`(function(){
    var r = document.querySelector(${JSON.stringify(selector)}).getBoundingClientRect();
    return { x: r.left + r.width / 2, y: r.top + r.height / 2, left: r.left, right: r.right, top: r.top, bottom: r.bottom };
  })()`);
}

async function tipState() {
  return evalJs(`(function(){
    var els = document.querySelectorAll('#akv-shared-tooltip');
    var el = els[0];
    if (!el) return { count: 0, visible: false, text: '', children: 0, rect: null };
    var r = el.getBoundingClientRect();
    var cs = getComputedStyle(el);
    return {
      count: els.length,
      inBody: el.parentElement === document.body,
      visible: !el.hidden && r.width > 0 && r.height > 0,
      text: el.textContent,
      children: el.children.length,
      bg: cs.backgroundColor,
      color: cs.color,
      rect: { left: r.left, right: r.right, top: r.top, bottom: r.bottom, width: r.width, height: r.height }
    };
  })()`);
}

await cdp('Page.enable');
await cdp('Runtime.enable');

try {
  // Load light mode at 1200x800
  await cdp('Emulation.setDeviceMetricsOverride', { width: 1200, height: 800, deviceScaleFactor: 1, mobile: false });
  await cdp('Page.navigate', { url: `${baseUrl}/` });
  await new Promise((r) => setTimeout(r, 250));

  // Verify zero native title attributes on any [data-akv-tip] element
  const doubleTitles = await evalJs(`document.querySelectorAll('[data-akv-tip][title]').length`);
  assert.equal(doubleTitles, 0, 'No [data-akv-tip] element may also carry a native title attribute');

  // 1. HOVER DELAY (<= 100ms) + POINTER MOVES ONTO TOOLTIP WITHOUT CLOSING
  const plusPos = await centerOf('#plus-n');
  await cdp('Input.dispatchMouseEvent', { type: 'mouseMoved', x: plusPos.x, y: plusPos.y });
  await new Promise((r) => setTimeout(r, 95));
  let st = await tipState();
  assert.equal(st.count, 1, 'Exactly one shared tooltip element per page even when partial is included twice');
  assert.equal(st.inBody, true, 'Shared tooltip is attached directly to document.body');
  assert.equal(st.visible, true, 'Tooltip appears within 100 ms on hover');
  assert.equal(st.text, 'In: 2/1/21, 1/1/24\nOut: 1/1/23, 0/4', 'Port tooltip uses one line per direction (In:/Out:)');

  // Move pointer directly onto the tooltip and verify it stays open past close grace period!
  const tipCenterX = st.rect.left + st.rect.width / 2;
  const tipCenterY = st.rect.top + st.rect.height / 2;
  await cdp('Input.dispatchMouseEvent', { type: 'mouseMoved', x: tipCenterX, y: tipCenterY });
  await new Promise((r) => setTimeout(r, 240));
  st = await tipState();
  assert.equal(st.visible, true, 'Moving pointer onto the tooltip keeps it open');

  // Move pointer away to empty spot -> closes cleanly
  const emptyPos = await centerOf('#empty-spot');
  await cdp('Input.dispatchMouseEvent', { type: 'mouseMoved', x: emptyPos.x, y: emptyPos.y });
  await new Promise((r) => setTimeout(r, 200));
  st = await tipState();
  assert.equal(st.visible, false, 'Moving pointer away closes the tooltip');
  console.log('PASS hover opens within 100 ms, shows In:/Out: lines, and stays open when pointer enters tooltip');

  // 2. KEYBOARD FOCUS (immediate) + "+N" FOCUSABLE + ARIA-DESCRIBEDBY + ESCAPE CLOSES
  const focusRes = await evalJs(`(function(){
    var el = document.getElementById('plus-n');
    el.focus();
    var tip = document.getElementById('akv-shared-tooltip');
    return {
      focused: document.activeElement === el,
      visibleImmediate: !!(tip && !tip.hidden),
      ariaDescribedBy: el.getAttribute('aria-describedby') || ''
    };
  })()`);
  assert.equal(focusRes.focused, true, '"+N" badge is keyboard focusable');
  assert.equal(focusRes.visibleImmediate, true, 'Tooltip opens immediately on keyboard focus');
  assert.ok(focusRes.ariaDescribedBy.includes('akv-shared-tooltip'), 'aria-describedby links active trigger to tooltip');

  await cdp('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Escape', code: 'Escape', windowsVirtualKeyCode: 27 });
  await cdp('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Escape', code: 'Escape', windowsVirtualKeyCode: 27 });
  await new Promise((r) => setTimeout(r, 30));
  st = await tipState();
  assert.equal(st.visible, false, 'Escape closes the tooltip');
  const clearedDesc = await evalJs(`document.getElementById('plus-n').getAttribute('aria-describedby')`);
  assert.equal(clearedDesc, null, 'aria-describedby cleaned up on close');
  console.log('PASS keyboard focus opens immediately on +N with aria-describedby and Escape closes it');

  // 3. NAME CONTAINING HTML -> PURE textContent, ZERO PARSED CHILD NODES, ZERO XSS
  await evalJs(`document.getElementById('xss-badge').focus()`);
  st = await tipState();
  const xssFired = await evalJs(`window.__akvXss === 1`);
  assert.equal(st.visible, true, 'Tooltip opens for HTML-containing badge');
  assert.equal(st.children, 0, 'Tooltip renders text via textContent only (zero HTML child nodes)');
  assert.equal(st.text, '<img src=x onerror="window.__akvXss=1"><b>SQL & Admin</b>');
  assert.equal(xssFired, false, 'Zero script execution from HTML characters in tooltip text');
  await cdp('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Escape', code: 'Escape', windowsVirtualKeyCode: 27 });
  await cdp('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Escape', code: 'Escape', windowsVirtualKeyCode: 27 });
  console.log('PASS HTML characters in tooltip text render strictly via textContent with zero XSS');

  // 4. TOUCH (390px) — TAP "+N" / "?" OPENS, TAP ELSEWHERE CLOSES, TAP LINK FOLLOWS LINK
  await cdp('Emulation.setDeviceMetricsOverride', { width: 390, height: 700, deviceScaleFactor: 1, mobile: true });
  await cdp('Emulation.setTouchEmulationEnabled', { enabled: true, maxTouchPoints: 1 });
  await new Promise((r) => setTimeout(r, 80));

  async function tapAt(x, y) {
    await cdp('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: Math.round(x), y: Math.round(y), id: 1 }] });
    await cdp('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
    await new Promise((r) => setTimeout(r, 80));
  }

  const plusMob = await centerOf('#plus-n');
  await tapAt(plusMob.x, plusMob.y);
  st = await tipState();
  assert.equal(st.visible, true, 'Tapping +N opens tooltip on touch');

  const emptyMob = await centerOf('#empty-spot');
  await tapAt(emptyMob.x, emptyMob.y);
  st = await tipState();
  assert.equal(st.visible, false, 'Tapping elsewhere closes tooltip on touch');

  const qMob = await centerOf('#help-q');
  await tapAt(qMob.x, qMob.y);
  st = await tipState();
  assert.equal(st.visible, true, 'Tapping ? opens tooltip on touch');
  assert.ok(st.text.includes('Completed buckets only'));
  await tapAt(emptyMob.x, emptyMob.y);
  st = await tipState();
  assert.equal(st.visible, false, 'Tapping elsewhere closes ? tooltip');

  // Tapping a link with a tooltip MUST still follow the link!
  const linkMob = await centerOf('#port-link');
  await tapAt(linkMob.x, linkMob.y);
  const hashAfterTap = await evalJs(`window.location.hash`);
  assert.equal(hashAfterTap, '#followed-port', 'Tapping a link with data-akv-tip still follows the link');
  console.log('PASS touch taps open +N/? tooltips, tap elsewhere closes, and link taps follow links');

  // 5. RIGHT EDGE OF A HORIZONTALLY SCROLLING TABLE AT 390px WIDTH (NO CLIPPING)
  await evalJs(`(function(){
    var sb = document.getElementById('scroll-box');
    sb.scrollLeft = sb.scrollWidth;
  })()`);
  await new Promise((r) => setTimeout(r, 50));
  const edgePos = await centerOf('#edge-plus');
  assert.ok(edgePos.x > 300 && edgePos.x <= 390, `Edge badge should be near right edge of 390px viewport (got x=${edgePos.x})`);
  await tapAt(edgePos.x, edgePos.y);
  st = await tipState();
  assert.equal(st.visible, true, 'Tooltip opens on badge at right edge of scrolling table');
  assert.ok(st.rect.left >= 7, `Tooltip left (${st.rect.left}) must stay inside left viewport margin`);
  assert.ok(st.rect.right <= 390 - 7, `Tooltip right (${st.rect.right}) must not be cut off by 390px right screen edge`);
  assert.ok(st.rect.top >= 7 && st.rect.bottom <= 700 - 7, `Tooltip vertical bounds (${st.rect.top}..${st.rect.bottom}) must stay inside viewport`);
  console.log(`PASS right-edge scrolling table badge tooltip stays cleanly inside 390px viewport (${Math.round(st.rect.left)}..${Math.round(st.rect.right)}px)`);

  // 6. DARK MODE VERIFICATION
  await cdp('Emulation.setTouchEmulationEnabled', { enabled: false });
  await cdp('Emulation.setDeviceMetricsOverride', { width: 1200, height: 800, deviceScaleFactor: 1, mobile: false });
  await cdp('Page.navigate', { url: `${baseUrl}/?dark=1` });
  await new Promise((r) => setTimeout(r, 200));
  await evalJs(`document.getElementById('trunc-host').focus()`);
  st = await tipState();
  assert.equal(st.visible, true, 'Tooltip works in dark mode on truncated host name');
  assert.equal(st.text, 'very-long-hostname-core-east-01.example.net');
  assert.equal(st.bg, 'rgb(15, 23, 42)', 'Dark mode tooltip uses dark theme styling');
  console.log('PASS dark mode tooltip renders on truncated host name');

  assert.equal(errors.length, 0, 'Zero console/runtime errors during all tooltip checks: ' + JSON.stringify(errors));
  console.log('ALL ITEM 8 BROWSER TOOLTIP TESTS PASSED');
} finally {
  ws.close();
  const exited = new Promise((resolve) => chrome.once('exit', resolve));
  chrome.kill();
  await Promise.race([exited, new Promise((r) => setTimeout(r, 1000))]);
  server.close();
  try {
    fs.rmSync(userDataDir, { recursive: true, force: true });
  } catch {}
}
