<style data-akv-shared-style>
    html:has(.akv-page) { scrollbar-gutter: stable; }
    .akv-page {
        width: 100%;
        max-width: 100%;
        margin: 10px 0 24px;
        padding-left: 15px;
        padding-right: 15px;
        box-sizing: border-box;
    }
    .akv-page > .panel { margin-top: 0; }
    .akv-page, [data-akv-device-tab] {
        --akv-border: rgba(128, 128, 128, .24);
        --akv-muted: #6c757d;
        --akv-stripe: rgba(128, 128, 128, .045);
        --akv-hover: rgba(40, 111, 188, .08);
        --akv-surface: #ffffff;
        --akv-ink: #1f2937;
        --akv-accent: #286fbc;
    }
    html.dark .akv-page, body.dark .akv-page, [data-bs-theme="dark"] .akv-page,
    html.dark [data-akv-device-tab], body.dark [data-akv-device-tab], [data-bs-theme="dark"] [data-akv-device-tab] {
        --akv-border: rgba(255, 255, 255, .14);
        --akv-muted: #9ca3af;
        --akv-stripe: rgba(255, 255, 255, .035);
        --akv-hover: rgba(88, 166, 255, .12);
        --akv-surface: #1c2128;
        --akv-ink: #e6edf3;
        --akv-accent: #58a6ff;
    }
    .akv-subnav {
        display: flex; flex-wrap: wrap; align-items: center; gap: 3px;
        margin: 0 0 12px; padding: 6px 10px;
        border: 1px solid var(--akv-border); border-radius: 6px;
        background: var(--akv-stripe);
    }
    .akv-subnav-link {
        display: inline-flex; align-items: center; gap: 5px;
        padding: 4px 8px; border-radius: 4px; font-size: 12px; font-weight: 500;
        color: inherit; text-decoration: none !important; white-space: nowrap;
        border: 1px solid transparent;
    }
    .akv-subnav-link:hover { background: var(--akv-hover); border-color: var(--akv-border); }
    .akv-subnav-link.is-active { background: var(--akv-accent); color: #fff !important; border-color: var(--akv-accent); }
    .akv-subnav-exp {
        font-size: 9px; text-transform: uppercase; letter-spacing: .03em;
        padding: 1px 4px; border-radius: 3px;
        background: rgba(217, 119, 6, .18); color: #b45309; font-weight: 700;
    }
    .akv-subnav-link.is-active .akv-subnav-exp { background: rgba(255, 255, 255, .24); color: #fff; }
    .akv-tool-bar {
        display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end;
        gap: 6px; margin: -3px 0 12px;
    }
    .akv-nav-group { position: relative; display: inline-block; }
    .akv-nav-group > summary {
        list-style: none; cursor: pointer; user-select: none;
        display: inline-flex; align-items: center; gap: 5px;
    }
    .akv-nav-group > summary::-webkit-details-marker { display: none; }
    .akv-nav-menu {
        position: absolute; right: 0; top: calc(100% + 4px); z-index: 50;
        min-width: 215px; padding: 6px; border-radius: 6px;
        background: var(--akv-surface); border: 1px solid var(--akv-border);
        box-shadow: 0 8px 24px rgba(0, 0, 0, .2);
        display: flex; flex-direction: column; gap: 2px; text-align: left;
    }
    .akv-nav-menu a, .akv-nav-menu button {
        display: flex; align-items: center; gap: 7px; width: 100%;
        padding: 5px 8px; border-radius: 4px; border: 0; background: transparent;
        color: var(--akv-ink); font-size: 12px; text-align: left; text-decoration: none !important; cursor: pointer;
    }
    .akv-nav-menu a:hover, .akv-nav-menu button:hover { background: var(--akv-hover); }
    .akv-nav-sep { height: 1px; background: var(--akv-border); margin: 4px 2px; }
    .akv-nav-label {
        padding: 3px 8px 2px; font-size: 10px; font-weight: 700;
        text-transform: uppercase; letter-spacing: .04em; color: var(--akv-muted);
        user-select: none;
    }
    .akv-help-tip {
        display: inline-flex; align-items: center; justify-content: center;
        width: 16px; height: 16px; border-radius: 50%; margin-left: 4px;
        border: 1px solid var(--akv-border); font-size: 10px; color: var(--akv-muted);
        cursor: help; vertical-align: middle;
    }
    .akv-badge-exp {
        display: inline-block; margin-left: 6px; padding: 2px 6px; border-radius: 4px;
        font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em;
        background: rgba(217, 119, 6, .16); border: 1px solid rgba(217, 119, 6, .45); color: #b45309;
    }
    html.dark .akv-badge-exp, body.dark .akv-badge-exp { color: #fbbf24; }
    .akv-caveat-bar {
        margin: 10px 0; padding: 8px 12px; border-radius: 6px; font-size: 12px;
        border: 1px solid rgba(217, 119, 6, .4); background: rgba(217, 119, 6, .08);
    }
    .akv-mixed-mode-bar {
        display: flex; align-items: center; flex-wrap: wrap; gap: 6px;
        margin: 8px 0 10px; padding: 7px 11px; border-radius: 6px; font-size: 12px;
        border: 1px solid rgba(40, 111, 188, .32); background: rgba(40, 111, 188, .07);
    }
    html.dark .akv-mixed-mode-bar, body.dark .akv-mixed-mode-bar {
        border-color: rgba(88, 166, 255, .34); background: rgba(88, 166, 255, .10);
    }
    .akv-count-badge {
        display: inline-flex; align-items: center; gap: 4px;
        padding: 2px 8px; border-radius: 12px; font-size: 11px; font-weight: 600;
        background: rgba(40, 111, 188, .12); color: var(--akv-accent, #205a92);
        border: 1px solid rgba(40, 111, 188, .28); cursor: help; white-space: nowrap;
        vertical-align: middle;
    }
    .akv-count-badge:focus-visible { outline: 2px solid var(--akv-accent, #286fbc); outline-offset: 1px; }
    html.dark .akv-count-badge, body.dark .akv-count-badge {
        background: rgba(88, 166, 255, .16); color: #93c5fd; border-color: rgba(147, 197, 253, .34);
    }
    .akv-unconfigured-bar {
        display: flex; align-items: center; gap: 6px; flex-wrap: wrap;
        margin: 10px 0 4px; padding: 7px 10px; border-radius: 5px;
        font-size: 12px; color: var(--akv-muted);
        border: 1px dashed var(--akv-border); background: var(--akv-stripe);
    }
    .akv-unconfigured-bar a { font-weight: 600; color: var(--akv-accent); text-decoration: none; }
    .akv-unconfigured-bar a:hover, .akv-unconfigured-bar a:focus-visible { text-decoration: underline; }
    /* Shared two-line host cell (Item 8) and zero-shift hover/focus exclude buttons (Item 7). */
    .akv-host-cell {
        display: inline-flex; align-items: center; gap: 6px;
        max-width: 100%; min-width: 0; vertical-align: middle;
    }
    .akv-host-lines {
        display: flex; flex-direction: column; min-width: 0; flex: 1 1 auto; line-height: 1.3;
    }
    .akv-host-name-row, .akv-host-ip-row { display: block; min-width: 0; max-width: 100%; }
    .akv-host-name {
        display: block; max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
        font-weight: 600; color: var(--akv-ink); text-decoration: none;
    }
    a.akv-host-name { color: var(--akv-accent); }
    a.akv-host-name:hover, a.akv-host-name:focus-visible { text-decoration: underline; }
    .akv-host-name.is-ptr { font-weight: 500; color: var(--akv-muted); font-size: 11px; }
    .akv-host-name.is-ambiguous { color: #b45309; cursor: help; }
    html.dark .akv-host-name.is-ambiguous, body.dark .akv-host-name.is-ambiguous { color: #fbbf24; }
    .akv-host-ip {
        display: block; max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
        font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
        font-size: 11px; color: var(--akv-muted); text-decoration: none;
    }
    .akv-host-cell.has-name a.akv-host-ip,
    html.dark .akv-page .akv-host-cell.has-name a.akv-host-ip,
    body.dark .akv-page .akv-host-cell.has-name a.akv-host-ip { color: var(--akv-muted); }
    .akv-host-cell.has-name a.akv-host-ip:hover,
    .akv-host-cell.has-name a.akv-host-ip:focus-visible { color: var(--akv-accent); text-decoration: underline; }
    .akv-host-cell.ip-only .akv-host-ip { font-size: 12px; color: var(--akv-ink); }
    .akv-host-cell.ip-only a.akv-host-ip { color: var(--akv-accent); }
    a.akv-host-ip:hover, a.akv-host-ip:focus-visible { text-decoration: underline; }
    .akv-host-other { font-family: inherit; color: var(--akv-muted) !important; font-style: normal; }
    .akv-exclude-btn, .akv-global-exclude {
        display: inline-flex; align-items: center; justify-content: center;
        flex: 0 0 auto; min-width: 18px; height: 18px; padding: 0 4px;
        border-radius: 3px; border: 1px solid var(--akv-border);
        color: var(--akv-muted); font-size: 11px; font-weight: 700; line-height: 1;
        text-decoration: none !important; opacity: 0;
        transition: opacity .12s ease, color .12s ease, border-color .12s ease;
    }
    tr:hover .akv-exclude-btn, tr:focus-within .akv-exclude-btn,
    tr:hover .akv-global-exclude, tr:focus-within .akv-global-exclude,
    .akv-global-row:hover .akv-exclude-btn, .akv-global-row:focus-within .akv-exclude-btn,
    .akv-global-row:hover .akv-global-exclude, .akv-global-row:focus-within .akv-global-exclude,
    .akv-host-cell:hover .akv-exclude-btn, .akv-host-cell:focus-within .akv-exclude-btn,
    .akv-exclude-btn:focus, .akv-exclude-btn:focus-visible,
    .akv-global-exclude:focus, .akv-global-exclude:focus-visible {
        opacity: 1;
    }
    .akv-exclude-btn:hover, .akv-exclude-btn:focus-visible,
    .akv-global-exclude:hover, .akv-global-exclude:focus-visible {
        color: #c9302c; border-color: #c9302c;
        outline: 2px solid rgba(40, 111, 188, .45); outline-offset: 1px;
    }
    @media (hover: none) and (pointer: coarse) {
        .akv-exclude-btn, .akv-global-exclude { opacity: 1; }
    }

    /* v0.43.0 shared UI tokens & components (scoped so Classic HTML stays untouched). */
    .akv-page, [data-akv-layout^="option_"] {
        --akv-ui-bg: #ffffff;
        --akv-ui-bg-soft: #f6f8fb;
        --akv-ui-border: rgba(17, 24, 39, .14);
        --akv-ui-ink: #111827;
        --akv-ui-muted: #4b5563;
        --akv-ui-link: #1d4ed8;
        --akv-ui-out: #047857;
        --akv-ui-in: #1d4ed8;
        --akv-ui-warn: #92400e;
        --akv-ui-warn-bg: #fef3c7;
        --akv-ui-danger: #991b1b;
        --akv-ui-danger-bg: #fee2e2;
        --akv-ui-ok: #065f46;
        --akv-ui-ok-bg: #d1fae5;
        --akv-ui-focus: #2563eb;
        --akv-ui-radius: 8px;
        --akv-card-bg: #ffffff;
        --akv-surface: #ffffff;
        --akv-ink: #111827;
        --akv-muted: #4b5563;
        --akv-border: rgba(17, 24, 39, .14);
        --akv-legend-ink: #4b5563;
        --akv-info-ink: #374151;
        --akv-rule: #edf0f5;
        --akv-snmp-line: #374151;
    }
    html.dark .akv-page, body.dark .akv-page, [data-bs-theme="dark"] .akv-page,
    html.dark [data-akv-layout^="option_"], body.dark [data-akv-layout^="option_"], [data-bs-theme="dark"] [data-akv-layout^="option_"] {
        --akv-ui-bg: #1c2128;
        --akv-ui-bg-soft: #22272e;
        --akv-ui-border: rgba(255, 255, 255, .14);
        --akv-ui-ink: #f3f4f6;
        --akv-ui-muted: #9ca3af;
        --akv-ui-link: #93c5fd;
        --akv-ui-out: #34d399;
        --akv-ui-in: #60a5fa;
        --akv-ui-warn: #fbbf24;
        --akv-ui-warn-bg: rgba(245, 158, 11, .16);
        --akv-ui-danger: #fca5a5;
        --akv-ui-danger-bg: rgba(239, 68, 68, .18);
        --akv-ui-ok: #6ee7b7;
        --akv-ui-ok-bg: rgba(16, 185, 129, .18);
        --akv-ui-focus: #60a5fa;
        --akv-card-bg: #1c2128;
        --akv-surface: #1c2128;
        --akv-ink: #f3f4f6;
        --akv-muted: #9ca3af;
        --akv-border: rgba(255, 255, 255, .14);
        --akv-legend-ink: #d1d5db;
        --akv-info-ink: #d1d5db;
        --akv-rule: #3e444c;
        --akv-snmp-line: #cbd5e1;
    }
    .akv-ui-card {
        background: var(--akv-ui-bg);
        border: 1px solid var(--akv-ui-border);
        border-radius: var(--akv-ui-radius);
        padding: 16px;
        color: var(--akv-ui-ink);
    }
    .akv-ui-mono {
        font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
        color: var(--akv-ui-muted);
        background: transparent;
        padding: 0;
        font-size: 12px;
    }
    .akv-ui-btn {
        display: inline-flex; align-items: center; justify-content: center; gap: 6px;
        min-height: 34px; padding: 6px 12px; border-radius: 6px;
        border: 1px solid var(--akv-ui-border); background: var(--akv-ui-bg);
        color: var(--akv-ui-ink); font-size: 13px; font-weight: 500;
        text-decoration: none !important; cursor: pointer;
    }
    .akv-ui-btn:hover { background: var(--akv-ui-bg-soft); }
    .akv-ui-btn:focus-visible, [data-akv-layout^="option_"] a:focus-visible, [data-akv-layout^="option_"] button:focus-visible, [data-akv-layout^="option_"] summary:focus-visible {
        outline: 2px solid var(--akv-ui-focus); outline-offset: 2px;
    }
    .akv-ui-btn--primary { background: #1d4ed8; color: #fff !important; border-color: #1d4ed8; }
    .akv-ui-btn--primary:hover { background: #1e40af; }
    .akv-ui-state {
        border: 1px solid var(--akv-ui-border); border-radius: var(--akv-ui-radius);
        padding: 16px; background: var(--akv-ui-bg-soft); font-size: 13px;
        display: flex; flex-direction: column; gap: 6px; align-items: flex-start;
    }
    .akv-ui-state--error { border-color: var(--akv-ui-danger); background: var(--akv-ui-danger-bg); color: var(--akv-ui-danger); }
    .akv-ui-state-title { font-weight: 700; font-size: 14px; }
    .akv-ui-state-msg { color: var(--akv-ui-muted); font-size: 13px; }
    .akv-ui-state--error .akv-ui-state-msg { color: inherit; }
    .akv-ui-kpi-label { font-size: 12px; color: var(--akv-ui-muted); font-weight: 500; }
    .akv-ui-kpi-val { font-size: 22px; font-weight: 700; font-variant-numeric: tabular-nums; line-height: 1.2; }
    .akv-ui-kpi-sub { font-size: 12px; color: var(--akv-ui-muted); }
    .akv-ui-kpis { display: flex; flex-wrap: wrap; gap: 18px; align-items: flex-end; }
    .akv-ui-answer { font-size: 20px; font-weight: 700; margin: 0 0 4px; color: var(--akv-ui-ink); line-height: 1.3; }
    .akv-ui-answer-sub { font-size: 13px; color: var(--akv-ui-muted); margin: 0; }
    .akv-ui-row-bar { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; }
    .akv-ui-tabs { display: flex; flex-wrap: wrap; gap: 4px; border-bottom: 1px solid var(--akv-ui-border); margin: 12px 0 16px; }
    .akv-ui-tab {
        display: inline-flex; align-items: center; min-height: 40px; padding: 6px 12px;
        border: 0; border-bottom: 2px solid transparent; background: transparent;
        color: var(--akv-ui-muted); font-size: 13px; font-weight: 600; cursor: pointer;
        text-decoration: none !important;
    }
    .akv-ui-tab:hover { color: var(--akv-ui-ink); }
    .akv-ui-tab[aria-selected="true"], .akv-ui-tab.is-active { color: var(--akv-ui-ink); border-bottom-color: var(--akv-ui-focus); }
    .akv-ui-grid-a { display: grid; grid-template-columns: minmax(0, 1.8fr) minmax(260px, 1fr); gap: 16px; align-items: stretch; }
    .akv-ui-col-main, .akv-ui-col-side { display: contents; }
    .akv-ui-col-main > .akv-ui-card { grid-column: 1; grid-row: 1; }
    .akv-ui-col-main > .akv-ui-grid-2 { grid-column: 1; grid-row: 2; }
    .akv-ui-col-side > .akv-ui-card:first-child { grid-column: 2; grid-row: 1; }
    .akv-ui-col-side > .akv-ui-card:last-child { grid-column: 2; grid-row: 2; }
    .akv-ui-grid-2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; min-width: 0; }
    .akv-ui-grid-3 { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; margin-top: 16px; }
    .akv-ui-grid-b { display: grid; grid-template-columns: 260px minmax(0, 1fr); gap: 16px; align-items: start; }
    .akv-ui-tools-drawer { border: 1px solid var(--akv-ui-border); border-radius: var(--akv-ui-radius); padding: 8px 12px; margin-bottom: 12px; background: var(--akv-ui-bg-soft); }
    .akv-ui-tools-drawer > summary { cursor: pointer; font-weight: 600; font-size: 13px; color: var(--akv-ui-ink); user-select: none; list-style: none; display: inline-flex; align-items: center; gap: 6px; }
    .akv-ui-tools-drawer > summary::-webkit-details-marker { display: none; }
    .akv-ui-tools-drawer > summary::before { content: '▸'; font-size: 11px; color: var(--akv-ui-muted); }
    .akv-ui-tools-drawer[open] > summary::before { content: '▾'; }
    .akv-ui-tools-drawer[open] > summary { margin-bottom: 10px; }
    /* Option A non-Summary sections: hide duplicate Classic header/tabs/copy button with CSS
       (never remove from DOM — chart-script and incident sharing read them). Option B keeps them. */
    .akv-viz[data-akv-layout="option_a"] > .akv-nav { display: none !important; }
    .akv-viz[data-akv-layout="option_a"] > .akv-head > div:first-child > h3,
    .akv-viz[data-akv-layout="option_a"] > .akv-head > div:first-child > .akv-subtitle,
    .akv-viz[data-akv-layout="option_a"] [data-akv-incident-copy] { display: none !important; }
    .akv-viz[data-akv-layout="option_a"][data-akv-initial-section="sankey"] > .akv-head > div:first-child > div { display: none !important; }
    .akv-viz[data-akv-layout="option_a"] > .akv-head { margin-bottom: 8px; }
    .akv-viz[data-akv-layout="option_a"] > .akv-head > div:first-child { display: flex; align-items: center; gap: 8px; }
    .akv-viz[data-akv-layout="option_a"] > .akv-head > div:first-child > div { margin-top: 0 !important; }
    table.akv-ui-table { width: 100%; border-collapse: collapse; font-size: 13px; background: transparent; }
    .akv-ui-table tr, .akv-ui-table th, .akv-ui-table td { background: transparent; }
    .akv-ui-table th { text-align: left; font-size: 12px; font-weight: 600; color: var(--akv-ui-muted); padding: 8px 6px; border-bottom: 1px solid var(--akv-ui-border); }
    .akv-ui-table td { padding: 8px 6px; border-bottom: 1px solid var(--akv-ui-border); vertical-align: top; }
    .akv-ui-table tr:last-child td { border-bottom: 0; }
    .akv-ui-num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .akv-ui-table th.akv-ui-num { text-align: right; }
    .akv-ui-preview-bar {
        display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px;
        padding: 8px 12px; margin-bottom: 10px; border-radius: 6px;
        background: var(--akv-ui-warn-bg); color: var(--akv-ui-warn); font-size: 13px; font-weight: 600;
    }
    .akv-ui-svc-bar { display: flex; height: 14px; border-radius: 4px; overflow: hidden; margin-bottom: 10px; background: var(--akv-ui-bg-soft); }
    .akv-ui-settings-shell { display: grid; grid-template-columns: 220px minmax(0, 1fr); gap: 20px; align-items: start; }
    .akv-ui-settings-nav { display: flex; flex-direction: column; gap: 4px; position: sticky; top: 16px; }
    .akv-ui-settings-link {
        display: flex; align-items: center; padding: 8px 12px; border-radius: 6px;
        font-size: 13px; font-weight: 500; color: var(--akv-ui-ink); text-decoration: none !important;
        border: 1px solid transparent; cursor: pointer; background: transparent; text-align: left;
    }
    .akv-ui-settings-link:hover { background: var(--akv-ui-bg-soft); }
    .akv-ui-settings-link.is-active { background: rgba(37, 99, 235, .12); color: var(--akv-ui-link); font-weight: 600; }
    .akv-ui-env-tip { font-size: 12px; color: var(--akv-ui-muted); margin-left: 6px; }
    .akv-ui-env-tip summary { display: inline; list-style: none; cursor: pointer; font-weight: 700; padding: 0 5px; border: 1px solid var(--akv-ui-border); border-radius: 99px; }
    .akv-ui-env-tip summary::-webkit-details-marker { display: none; }
    [data-akv-layout^="option_"] .akv-chart-wrap { position: relative; height: 252px; min-height: 252px; margin-top: 8px; }
    [data-akv-layout^="option_"] .akv-chart-wrap canvas { display: block; width: 100%; height: 100%; }
    [data-akv-layout^="option_"] .akv-chart-wrap canvas[data-akv-zoomable="1"] { cursor: crosshair; touch-action: pan-y; }
    [data-akv-layout^="option_"] .akv-legend { display: flex; gap: 8px 14px; flex-wrap: wrap; margin-top: 8px; min-height: 23px; }
    [data-akv-layout^="option_"] button.akv-legend-item { appearance: none; background: none; border: 0; padding: 1px 0; color: var(--akv-ui-muted); font-size: 12px; cursor: pointer; }
    [data-akv-layout^="option_"] button.akv-legend-item[aria-pressed="false"] { opacity: .4; text-decoration: line-through; }
    [data-akv-layout^="option_"] .akv-dot { display: inline-block; width: 9px; height: 9px; border-radius: 2px; margin-right: 5px; vertical-align: middle; }
    [data-akv-layout^="option_"] .akv-tooltip { position: absolute; z-index: 5; pointer-events: none; background: #1c293a; color: #fff; padding: 8px 10px; border-radius: 6px; font-size: 12px; line-height: 1.5; white-space: pre-line; display: none; box-shadow: 0 4px 16px rgba(0, 0, 0, .2); max-width: 260px; }
    @media (max-width: 1200px) {
        .akv-ui-grid-2 { grid-template-columns: minmax(0, 1fr); }
    }
    @media (max-width: 960px) {
        .akv-ui-grid-a, .akv-ui-grid-2, .akv-ui-grid-3, .akv-ui-grid-b, .akv-ui-settings-shell { grid-template-columns: minmax(0, 1fr); }
        .akv-ui-col-main, .akv-ui-col-side { display: flex; flex-direction: column; gap: 16px; min-width: 0; }
        .akv-ui-col-main > .akv-ui-card, .akv-ui-col-main > .akv-ui-grid-2, .akv-ui-col-side > .akv-ui-card:first-child, .akv-ui-col-side > .akv-ui-card:last-child { grid-column: auto; grid-row: auto; }
        .akv-ui-settings-nav { position: static; flex-direction: row; flex-wrap: wrap; }
    }
    @media (max-width: 600px) {
        .akv-ui-btn, .akv-ui-tab, .akv-ui-settings-link { min-height: 44px; }
        .akv-ui-answer { font-size: 18px; }
        .akv-ui-kpi-val { font-size: 18px; }
    }
</style>
@include('akvorado-flow::partials.tooltip')
