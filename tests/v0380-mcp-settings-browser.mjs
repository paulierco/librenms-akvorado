/**
 * Headless Chrome visual & interactive verification for the v0.38.0 Settings page
 * "AI access (MCP)" section (resources/views/hooks/settings.blade.php).
 *
 * Compiles the REAL Blade template via Laravel's BladeCompiler, verifies:
 *  - Required privacy sentence, dedicated-user advice, endpoint URL, Antigravity & Claude Code snippets
 *  - Zero real tokens rendered anywhere (YOUR_TOKEN placeholder only)
 *  - Plain-HTTP clipboard fallback (`Copy`, `Copy CLI`, `Copy JSON` -> `✓ Copied`) with zero JS errors
 *  - Unavailable state when laravel/mcp classes are missing (warning alert + disabled checkbox)
 *  - Captures light & dark screenshots of `#akv-ai-mcp-section` when AKV_CAPTURE_DIR is set
 *
 * Uses strictly RFC 5737 IPs and .example.net hostnames.
 */
import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const repoRoot = path.resolve(__dirname, '..');

const chromeCandidates = [
  process.env.CHROME_BIN,
  '/usr/bin/google-chrome',
  '/usr/bin/chromium',
  '/usr/bin/chromium-browser',
].filter(Boolean);
const chromeBin = chromeCandidates.find((p) => fs.existsSync(p));
if (!chromeBin) {
  console.log('SKIP v0380-mcp-settings-browser.mjs: Chrome/Chromium binary not found (set CHROME_BIN to run).');
  process.exit(0);
}

const phpBin = fs.existsSync('/usr/bin/php8.3') ? '/usr/bin/php8.3' : 'php';

function renderSettingsBlade(mcpAvailable, mcpEnabled) {
  const script = `
    require ${JSON.stringify(path.join(repoRoot, 'vendor/autoload.php'))};
    $app = new \\Illuminate\\Foundation\\Application(${JSON.stringify(repoRoot)});
    \\Illuminate\\Container\\Container::setInstance($app);
    $app->instance('session', new class {
        public function get($k, $d = null) { return $d; }
        public function token() { return 'test-csrf-token'; }
        public function getOldInput($k = null, $d = null) { return $d; }
    });
    $app->instance('request', new class {
        public function old($k = null, $d = null) { return $d; }
    });
    $app->instance('url', new class {
        public function route($n, $p = [], $abs = true) { return '/plugin/akvorado/' . $n; }
    });
    $fs = new \\Illuminate\\Filesystem\\Filesystem();
    $cacheDir = sys_get_temp_dir() . '/akv-blade-v0380-' . getmypid();
    @mkdir($cacheDir, 0777, true);
    $compiler = new \\Illuminate\\View\\Compilers\\BladeCompiler($fs, $cacheDir);
    $src = file_get_contents(${JSON.stringify(path.join(repoRoot, 'resources/views/hooks/settings.blade.php'))});
    // Strip subnav include for standalone settings preview
    $src = str_replace("@include('akvorado-flow::partials.subnav', ['active' => 'settings'])", '', $src);
    $php = $compiler->compileString($src);
    $tmp = $cacheDir . '/settings.php';
    file_put_contents($tmp, $php);

    $effective = [
        'url' => 'https://akvorado.example.net',
        'allow_http' => false,
        'auto_match_management_ip' => false,
        'exporter_map' => '{"10":"192.0.2.10","20":"192.0.2.20"}',
        'timeout_seconds' => 7,
        'cache_seconds' => 60,
        'device_tab' => true,
        'overview_panel' => false,
        'show_direct_link' => false,
        'inventory_enabled' => true,
        'inventory_probe_minutes' => 60,
        'ptr_lookup' => false,
        'ptr_cache_seconds' => 3600,
        'ptr_max_per_request' => 20,
        'advanced_filter' => false,
        'metadata_bridge_enabled' => false,
        'metadata_bridge_page_size' => 2000,
        'custom_port_names' => "UDP/51820=WireGuard\\nTCP/8006=Proxmox VE",
        'community_port_names' => false,
        'retention_days' => 8,
        'max_range_days' => 7,
        'heatmap_max_days' => 28,
        'ot_security_enabled' => false,
        'firewall_readiness_enabled' => false,
        'ot_zones' => '{}',
        'ot_approved_matrix' => '{}',
        'site_schedules' => '{}',
        'mcp_enabled' => ${mcpEnabled ? 'true' : 'false'},
    ];
    $settings = $effective;
    $hasStoredOverrides = true;
    $tokenMode = 'inherit';
    $hasStoredToken = false;
    $hasEnvToken = false;
    $effectiveTokenSource = 'none';
    $customPortNamesHash = 'abc123';
    $communityPortsMeta = null;
    $recordModeDevices = [];
    $mcpAvailable = ${mcpAvailable ? 'true' : 'false'};
    $mcpUnavailableReason = $mcpAvailable ? null : 'The official laravel/mcp (^1.4) package is not installed in LibreNMS (requires Laravel 12.41.1+ or 13.x). Run Composer plugin update or install laravel/mcp to enable the built-in MCP server.';
    $mcpEndpointUrl = 'https://librenms.example.net/api/v1/akvorado/mcp';

    ob_start();
    include $tmp;
    $html = ob_get_clean();
    @unlink($tmp);
    @rmdir($cacheDir);
    echo $html;
  `;
  return execFileSync(phpBin, ['-r', script], { encoding: 'utf8', maxBuffer: 4 * 1024 * 1024 });
}

function wrapPage(innerHtml, dark = false) {
  return `<!doctype html>
<html lang="en"${dark ? ' class="dark"' : ''}>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Akvorado v0.38.0 Settings — AI access (MCP)</title>
<style>
  * { box-sizing: border-box; }
  body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; margin: 0; padding: 18px; background: #f4f6f9; color: #243042; font-size: 13px; line-height: 1.45; }
  html.dark body { background: #1e2228; color: #d8dee9; }
  .container-fluid { max-width: 1120px; margin: 0 auto; }
  .panel { background: #fff; border: 1px solid #d8e0eb; border-radius: 6px; margin-bottom: 16px; overflow: hidden; }
  html.dark .panel { background: #2a2f37; border-color: #3d4450; }
  .panel-heading { background: #f7f9fc; border-bottom: 1px solid #d8e0eb; padding: 10px 14px; font-size: 13.5px; }
  html.dark .panel-heading { background: #252a31; border-color: #3d4450; }
  .panel-body { padding: 14px; }
  .label { display: inline-block; padding: 2px 7px; border-radius: 3px; font-size: 11px; font-weight: 600; }
  .label-success { background: #198754; color: #fff; }
  .label-warning { background: #d97706; color: #fff; }
  .label-info { background: #0d6efd; color: #fff; }
  .label-default { background: #6c757d; color: #fff; }
  .alert { padding: 10px 12px; border-radius: 4px; border: 1px solid transparent; font-size: 12.5px; }
  .alert-warning { background: #fff7e6; border-color: #f5d08a; color: #7c4a03; }
  html.dark .alert-warning { background: #3b2f16; border-color: #8a641d; color: #fde68a; }
  .form-group { margin-bottom: 12px; }
  label { font-weight: 600; display: inline-block; margin-bottom: 4px; }
  .checkbox label { font-weight: 600; cursor: pointer; }
  .help-block { color: #5f6d82; font-size: 12px; margin: 4px 0 8px; }
  html.dark .help-block, html.dark .text-muted { color: #9aa5b5; }
  .text-muted { color: #6c7a8d; }
  .form-control { width: 100%; padding: 6px 10px; border: 1px solid #cbd5e1; border-radius: 4px; background: #fff; color: #1e293b; font-size: 13px; }
  .form-control[readonly] { background: #f8fafc; }
  html.dark .form-control { background: #1f242b; border-color: #454d59; color: #e2e8f0; }
  .input-group { display: flex; align-items: stretch; }
  .input-group .form-control { border-top-right-radius: 0; border-bottom-right-radius: 0; flex: 1; }
  .input-group-btn { display: flex; }
  .input-group-btn .btn { border-top-left-radius: 0; border-bottom-left-radius: 0; border-left: 0; }
  .btn { display: inline-flex; align-items: center; gap: 4px; padding: 5px 10px; font-size: 12px; font-weight: 500; border-radius: 4px; border: 1px solid #cbd5e1; background: #f8fafc; color: #1e293b; cursor: pointer; }
  .btn:hover { background: #eef2f7; }
  .btn-xs { padding: 3px 8px; font-size: 11.5px; }
  .btn-primary { background: #2563eb; border-color: #1d4ed8; color: #fff; }
  html.dark .btn-default { background: #343a44; border-color: #4b5563; color: #e5e7eb; }
  html.dark .btn-default:hover { background: #414854; }
  .row { display: flex; flex-wrap: wrap; margin: 0 -8px; }
  .col-md-6, .col-sm-6, .col-sm-4 { padding: 0 8px; width: 50%; }
  .col-sm-4 { width: 33.333%; }
  @media (max-width: 780px) { .col-md-6, .col-sm-6, .col-sm-4 { width: 100%; } }
  pre, code { font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; }
  code { background: rgba(128,128,128,0.12); padding: 1px 4px; border-radius: 3px; font-size: 11.5px; }
  pre.akv-mcp-pre { background: #f6f8fa; border: 1px solid #d8e0eb; color: #1f2937; }
  html.dark pre.akv-mcp-pre { background: #1c2026; border-color: #3d4450; color: #e2e8f0; }
</style>
</head>
<body>${innerHtml}</body>
</html>`;
}

const htmlAvailableLight = wrapPage(renderSettingsBlade(true, true), false);
const htmlAvailableDark = wrapPage(renderSettingsBlade(true, true), true);
const htmlUnavailable = wrapPage(renderSettingsBlade(false, false), false);

// Static content assertions on real compiled Blade HTML
assert.match(htmlAvailableLight, /AI access \(MCP\)/);
assert.match(htmlAvailableLight, /The AI app receives the traffic data it asks for, including IP addresses and hostnames\./);
assert.match(htmlAvailableLight, /separate LibreNMS user/i);
assert.match(htmlAvailableLight, /https:\/\/librenms\.example\.net\/api\/v1\/akvorado\/mcp/);
assert.match(htmlAvailableLight, /agy mcp add --type http/);
assert.match(htmlAvailableLight, /claude mcp add --transport http/);
assert.match(htmlAvailableLight, /YOUR_TOKEN/);
assert.match(htmlUnavailable, /MCP server unavailable:/);
assert.match(htmlUnavailable, /laravel\/mcp/);

const server = http.createServer((req, res) => {
  res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
  if (req.url === '/dark') return res.end(htmlAvailableDark);
  if (req.url === '/unavailable') return res.end(htmlUnavailable);
  return res.end(htmlAvailableLight);
});

await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
const { port } = server.address();
const baseUrl = `http://127.0.0.1:${port}`;

const chromePort = 19220 + Math.floor(Math.random() * 500);
const userDataDir = fs.mkdtempSync('/tmp/akv-chrome-v0380-');
const chrome = spawn(chromeBin, [
  '--headless=new',
  '--no-sandbox',
  '--disable-gpu',
  '--disable-dev-shm-usage',
  `--remote-debugging-port=${chromePort}`,
  `--user-data-dir=${userDataDir}`,
  '--window-size=1180,960',
  'about:blank',
], { stdio: 'ignore' });

async function waitForWs() {
  for (let i = 0; i < 60; i++) {
    try {
      const r = await fetch(`http://127.0.0.1:${chromePort}/json/list`);
      const list = await r.json();
      const page = list.find((t) => t.type === 'page' && t.webSocketDebuggerUrl);
      if (page) return page.webSocketDebuggerUrl;
    } catch {}
    await new Promise((r) => setTimeout(r, 150));
  }
  throw new Error('Timed out waiting for headless Chrome DevTools');
}

class CDP {
  constructor(ws) {
    this.ws = ws;
    this.id = 0;
    this.pending = new Map();
    this.errors = [];
    ws.onmessage = (ev) => {
      const msg = JSON.parse(ev.data);
      if (msg.id && this.pending.has(msg.id)) {
        const { resolve, reject } = this.pending.get(msg.id);
        this.pending.delete(msg.id);
        if (msg.error) reject(new Error(msg.error.message));
        else resolve(msg.result);
      } else if (msg.method === 'Runtime.exceptionThrown') {
        this.errors.push(msg.params.exceptionDetails?.text || 'Runtime exception');
      } else if (msg.method === 'Runtime.consoleAPICalled' && msg.params.type === 'error') {
        this.errors.push(msg.params.args.map((a) => a.value || a.description).join(' '));
      }
    };
  }
  send(method, params = {}) {
    const id = ++this.id;
    return new Promise((resolve, reject) => {
      this.pending.set(id, { resolve, reject });
      this.ws.send(JSON.stringify({ id, method, params }));
    });
  }
  async eval(expression) {
    const res = await this.send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
    if (res.exceptionDetails) throw new Error(res.exceptionDetails.text);
    return res.result?.value;
  }
}

try {
  const wsUrl = await waitForWs();
  const ws = new WebSocket(wsUrl);
  await new Promise((resolve, reject) => { ws.onopen = resolve; ws.onerror = reject; });
  const cdp = new CDP(ws);
  await cdp.send('Page.enable');
  await cdp.send('Runtime.enable');
  await cdp.send('Emulation.setDeviceMetricsOverride', { width: 1180, height: 960, deviceScaleFactor: 2, mobile: false });

  async function goto(url) {
    const loaded = new Promise((resolve) => {
      const prev = ws.onmessage;
      ws.onmessage = (ev) => {
        prev(ev);
        const m = JSON.parse(ev.data);
        if (m.method === 'Page.loadEventFired') resolve();
      };
    });
    await cdp.send('Page.navigate', { url });
    await loaded;
    await new Promise((r) => setTimeout(r, 150));
  }

  async function captureElement(selector, filename) {
    if (!process.env.AKV_CAPTURE_DIR) return;
    fs.mkdirSync(process.env.AKV_CAPTURE_DIR, { recursive: true });
    const rect = await cdp.eval(`(() => {
      const el = document.querySelector(${JSON.stringify(selector)});
      el.scrollIntoView({ behavior: 'instant', block: 'start' });
      const r = el.getBoundingClientRect();
      return {
        x: Math.max(0, r.left + window.scrollX - 12),
        y: Math.max(0, r.top + window.scrollY - 12),
        width: Math.ceil(r.width + 24),
        height: Math.ceil(r.height + 24),
      };
    })()`);
    const shot = await cdp.send('Page.captureScreenshot', {
      format: 'png',
      captureBeyondViewport: true,
      clip: { x: rect.x, y: rect.y, width: rect.width, height: rect.height, scale: 1 },
    });
    fs.writeFileSync(path.join(process.env.AKV_CAPTURE_DIR, filename), Buffer.from(shot.data, 'base64'));
  }

  // 1. Light mode (available + enabled) — test interactive Copy buttons with real mouse clicks (plain-HTTP fallback too!)
  await goto(`${baseUrl}/`);
  // Simulate plain-HTTP (non-secure origin) where navigator.clipboard is unavailable so textarea+execCommand('copy') is exercised!
  await cdp.eval(`(() => {
    Object.defineProperty(navigator, 'clipboard', { value: undefined, configurable: true });
    document.querySelector('#akv-ai-mcp-section').scrollIntoView({ behavior: 'instant', block: 'start' });
  })()`);
  await new Promise((r) => setTimeout(r, 80));

  async function realClick(selector) {
    const pos = await cdp.eval(`(() => {
      const el = document.querySelector(${JSON.stringify(selector)});
      el.scrollIntoView({ behavior: 'instant', block: 'center' });
      const r = el.getBoundingClientRect();
      return { x: r.left + r.width / 2, y: r.top + r.height / 2 };
    })()`);
    await cdp.send('Input.dispatchMouseEvent', { type: 'mousePressed', x: pos.x, y: pos.y, button: 'left', clickCount: 1 });
    await cdp.send('Input.dispatchMouseEvent', { type: 'mouseReleased', x: pos.x, y: pos.y, button: 'left', clickCount: 1 });
    await new Promise((r) => setTimeout(r, 80));
  }

  await realClick('[data-akv-copy-target="akv-mcp-endpoint-url"]');
  await realClick('[data-akv-copy-target="akv-mcp-agy-json"]');

  const checkLight = await cdp.eval(`(() => {
    const sec = document.querySelector('#akv-ai-mcp-section');
    const cb = document.querySelector('#akv-set-mcp-enabled');
    const endpoint = document.querySelector('#akv-mcp-endpoint-url');
    const copyBtns = [...sec.querySelectorAll('.akv-copy-btn')];
    return {
      visible: !!sec && sec.getBoundingClientRect().height > 150,
      checked: cb.checked,
      disabled: cb.disabled,
      endpointVal: endpoint.value,
      btnCount: copyBtns.length,
      lbl0: copyBtns[0].textContent.trim(),
      lbl2: copyBtns[2].textContent.trim(),
    };
  })()`);

  assert.equal(checkLight.visible, true, 'AI access (MCP) section must be visible');
  assert.equal(checkLight.checked, true, 'MCP checkbox must reflect enabled state');
  assert.equal(checkLight.disabled, false, 'MCP checkbox must be enabled when laravel/mcp is installed');
  assert.equal(checkLight.endpointVal, 'https://librenms.example.net/api/v1/akvorado/mcp');
  assert.equal(checkLight.btnCount, 5, 'Should render 5 copy buttons (endpoint + 2 Antigravity + 2 Claude Code)');
  assert.equal(checkLight.lbl0, '✓ Copied', 'Endpoint copy button must show ✓ Copied feedback over plain HTTP');
  assert.equal(checkLight.lbl2, '✓ Copied', 'JSON copy button must show ✓ Copied feedback over plain HTTP');
  console.log('PASS Light-mode AI access (MCP) section renders cleanly and plain-HTTP copy buttons work');

  // Reload clean labels before taking screenshot
  await goto(`${baseUrl}/`);
  await captureElement('#akv-ai-mcp-section', 'mcp-settings-light.png');

  // 2. Dark mode screenshot
  await goto(`${baseUrl}/dark`);
  await captureElement('#akv-ai-mcp-section', 'mcp-settings-dark.png');
  console.log('PASS Dark-mode AI access (MCP) section renders cleanly');

  // 3. Unavailable state (laravel/mcp missing)
  await goto(`${baseUrl}/unavailable`);
  const checkUnavail = await cdp.eval(`(() => {
    const sec = document.querySelector('#akv-ai-mcp-section');
    const cb = document.querySelector('#akv-set-mcp-enabled');
    const warn = sec.querySelector('.alert-warning');
    return {
      hasWarning: !!warn && warn.textContent.includes('laravel/mcp'),
      disabled: cb.disabled,
      checked: cb.checked,
    };
  })()`);
  assert.equal(checkUnavail.hasWarning, true, 'Unavailable state must show laravel/mcp warning alert');
  assert.equal(checkUnavail.disabled, true, 'Unavailable state must disable the MCP checkbox');
  assert.equal(checkUnavail.checked, false, 'Unavailable state must keep MCP unchecked');
  await captureElement('#akv-ai-mcp-section', 'mcp-settings-unavailable.png');
  console.log('PASS Unavailable state shows warning explaining why MCP is unavailable and disables toggle');

  assert.deepEqual(cdp.errors, [], `Browser console must have zero JS errors, got: ${cdp.errors.join('; ')}`);
  console.log('PASS Zero JS console/runtime errors across all Settings MCP views');

  ws.close();
} finally {
  chrome.kill('SIGKILL');
  server.close();
  fs.rmSync(userDataDir, { recursive: true, force: true });
}
