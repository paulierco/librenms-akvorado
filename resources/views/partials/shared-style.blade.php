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
</style>
