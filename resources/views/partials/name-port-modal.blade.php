{{-- Admin-only compact modal for naming a port directly into custom_port_names (POST + CSRF + locked append). --}}
<style>
    .akv-name-port-btn { display:inline-flex; align-items:center; gap:3px; padding:1px 6px; margin-left:6px; border-radius:4px; border:1px solid rgba(37,99,235,.32); background:transparent; color:var(--akv-link-ink, #2563eb); font-size:10px; font-weight:600; line-height:1.5; cursor:pointer; white-space:nowrap; vertical-align:middle; opacity:0; transition:opacity .12s ease, background .12s ease, border-color .12s ease }
    tr:hover .akv-name-port-btn, tr:focus-within .akv-name-port-btn,
    .akv-row:hover .akv-name-port-btn, .akv-row:focus-within .akv-name-port-btn,
    .akv-global-row:hover .akv-name-port-btn, .akv-global-row:focus-within .akv-name-port-btn,
    .akv-name-port-btn:focus, .akv-name-port-btn:focus-visible { opacity:1 }
    .akv-name-port-btn:hover, .akv-name-port-btn:focus-visible { background:rgba(37,99,235,.1); border-color:rgba(37,99,235,.65); outline:2px solid rgba(40,111,188,.45); outline-offset:1px }
    .dark .akv-name-port-btn { color:#93c5fd; border-color:rgba(147,197,253,.35) }
    .dark .akv-name-port-btn:hover, .dark .akv-name-port-btn:focus-visible { background:rgba(147,197,253,.14); border-color:rgba(147,197,253,.7) }
    @media (hover: none) and (pointer: coarse) {
        .akv-name-port-btn { opacity:1 }
    }
    .akv-svc-item { position:relative; display:inline-flex; align-items:center; max-width:100% }
    .akv-svc-item:hover, .akv-svc-item:focus-within { z-index:7 }
    .akv-port-pencil { position:absolute; left:calc(100% + 2px); top:50%; transform:translateY(-50%); z-index:6; display:inline-flex; align-items:center; justify-content:center; width:19px; height:19px; padding:0; border-radius:4px; border:1px solid rgba(37,99,235,.42); background:var(--akv-card-bg, #fff); color:var(--akv-link-ink, #2563eb); box-shadow:0 2px 6px rgba(15,23,42,.16); cursor:pointer; opacity:0; pointer-events:none; transition:opacity .1s ease, background .1s ease, border-color .1s ease }
    .akv-port-pencil::before { content:''; position:absolute; left:-5px; top:-3px; bottom:-3px; width:6px }
    .akv-svc-item:hover > .akv-port-pencil,
    .akv-svc-item:focus-within > .akv-port-pencil,
    .akv-port-pencil:focus,
    .akv-port-pencil:focus-visible { opacity:1; pointer-events:auto }
    .akv-port-pencil:hover, .akv-port-pencil:focus-visible { background:var(--akv-chip-bg, #ecf3ff); border-color:rgba(37,99,235,.78); outline:2px solid rgba(40,111,188,.45); outline-offset:1px }
    .dark .akv-port-pencil { background:#2e3338; color:#93c5fd; border-color:rgba(147,197,253,.45); box-shadow:0 2px 6px rgba(0,0,0,.45) }
    .dark .akv-port-pencil:hover, .dark .akv-port-pencil:focus-visible { background:#3b4450; border-color:rgba(147,197,253,.8) }
    @media (hover: none) and (pointer: coarse) {
        .akv-port-pencil { position:static; transform:none; opacity:1; pointer-events:auto; margin-left:3px; width:22px; height:22px; box-shadow:none }
        .akv-port-pencil::before { display:none }
    }
    .akv-np-backdrop { position:fixed; inset:0; z-index:1060; background:rgba(15,23,42,.52); display:flex; align-items:center; justify-content:center; padding:16px }
    .akv-np-backdrop[hidden] { display:none !important }
    .akv-np-dialog { width:100%; max-width:390px; background:#fff; color:#1f2937; border:1px solid #d5dde9; border-radius:8px; box-shadow:0 16px 40px rgba(15,23,42,.24); padding:16px 18px }
    .dark .akv-np-dialog { background:#2b3038; color:#e5e7eb; border-color:#4b5563 }
    .akv-np-head { display:flex; align-items:center; justify-content:space-between; gap:8px; margin-bottom:10px }
    .akv-np-head h4 { margin:0; font-size:14px; font-weight:700 }
    .akv-np-close { appearance:none; background:none; border:0; font-size:18px; line-height:1; color:inherit; opacity:.7; cursor:pointer; padding:2px 6px }
    .akv-np-close:hover { opacity:1 }
    .akv-np-row { display:grid; grid-template-columns:1fr 1fr; gap:8px; margin-bottom:10px }
    .akv-np-dialog label { display:block; font-size:11px; font-weight:600; margin-bottom:3px }
    .akv-np-msg { font-size:12px; margin:8px 0 0; min-height:16px }
    .akv-np-msg.is-err { color:#dc2626 }
    .dark .akv-np-msg.is-err { color:#f87171 }
    .akv-np-msg.is-ok { color:#15803d }
    .dark .akv-np-msg.is-ok { color:#4ade80 }
    .akv-np-both-note { font-size:12px; margin:0 0 10px; padding:6px 9px; border-radius:5px; background:rgba(37,99,235,.09); border:1px solid rgba(37,99,235,.28); color:#1e40af }
    .dark .akv-np-both-note { background:rgba(96,165,250,.14); border-color:rgba(147,197,253,.35); color:#bfdbfe }
    .akv-np-both-note[hidden] { display:none !important }
    .akv-np-actions { display:flex; align-items:center; justify-content:flex-end; gap:8px; margin-top:12px }
    .akv-np-remove-btn { margin-right:auto }
    .akv-np-remove-btn[hidden] { display:none !important }
</style>
<div class="akv-np-backdrop" data-akv-name-port-modal hidden role="dialog" aria-modal="true" aria-labelledby="akv-np-title">
    <div class="akv-np-dialog">
        <div class="akv-np-head">
            <h4 id="akv-np-title" data-akv-name-port-title>Name this port</h4>
            <button type="button" class="akv-np-close" data-akv-name-port-close aria-label="Close">&times;</button>
        </div>
        <form method="post"
              action="{{ route('akvorado.port-names.store') }}"
              data-store-url="{{ route('akvorado.port-names.store') }}"
              data-update-url="{{ route('akvorado.port-names.update') }}"
              data-delete-url="{{ route('akvorado.port-names.delete') }}"
              data-akv-name-port-form>
            @csrf
            <input type="hidden" name="return_url" value="" data-akv-name-port-return>
            <input type="hidden" name="old_name" value="" data-akv-name-port-old-name>
            <input type="hidden" name="entry_protocol" value="" data-akv-name-port-entry-proto>
            <input type="hidden" name="display_protocol" value="" data-akv-name-port-display-proto>
            <div class="akv-np-both-note" data-akv-name-port-both-note hidden>This name is used for both TCP and UDP</div>
            <div class="akv-np-row">
                <div>
                    <label for="akv-np-proto">Protocol</label>
                    <select id="akv-np-proto" name="protocol" class="form-control">
                        <option value="TCP">TCP</option>
                        <option value="UDP">UDP</option>
                        <option value="">Both TCP &amp; UDP</option>
                    </select>
                </div>
                <div>
                    <label for="akv-np-port">Port</label>
                    <input id="akv-np-port" name="port" type="number" min="1" max="65535" required class="form-control" readonly>
                </div>
            </div>
            <div class="form-group" style="margin-bottom:4px">
                <label for="akv-np-name">Service name (1–40 characters)</label>
                <input id="akv-np-name" name="name" type="text" maxlength="40" required autocomplete="off" placeholder="e.g. WireGuard, UniFi, ERP" class="form-control">
                <p class="help-block" style="margin:4px 0 0">Saved to plugin Settings (custom port names). Display label only; filters keep using the port number.</p>
            </div>
            <div class="akv-np-msg" data-akv-name-port-msg role="status" aria-live="polite"></div>
            <div class="akv-np-actions">
                <button type="button" class="btn btn-danger btn-sm akv-np-remove-btn" data-akv-name-port-remove hidden>Remove custom name</button>
                <button type="button" class="btn btn-default btn-sm" data-akv-name-port-close>Cancel</button>
                <button type="submit" class="btn btn-primary btn-sm" data-akv-name-port-submit>Save name</button>
            </div>
        </form>
    </div>
</div>
<script>
(function () {
    'use strict';
    if (window.__akvNamePortWired) return;
    window.__akvNamePortWired = true;

    var lastTrigger = null;
    var activeMode = 'create';

    function getModal() {
        return document.querySelector('[data-akv-name-port-modal]');
    }

    function buildReturnUrl() {
        try {
            var url = new URL(window.location.href);
            var activeTab = document.querySelector('.akv-viz [data-akv-tab][aria-selected="true"]');
            if (activeTab && activeTab.dataset && activeTab.dataset.akvTab) {
                var sec = activeTab.dataset.akvTab;
                if (sec === 'traffic') url.searchParams.delete('section');
                else url.searchParams.set('section', sec);
            }
            var activeWho = document.querySelector('.akv-viz [data-akv-who-by][aria-selected="true"]');
            if (activeWho && activeWho.dataset && activeWho.dataset.akvWhoBy) {
                if (activeWho.dataset.akvWhoBy === 'destination') url.searchParams.set('who_by', 'destination');
                else url.searchParams.delete('who_by');
            }
            return url.toString();
        } catch (e) {
            return window.location ? window.location.href : '';
        }
    }

    function closeModal() {
        var modal = getModal();
        if (!modal) return;
        modal.hidden = true;
        if (lastTrigger && typeof lastTrigger.focus === 'function' && lastTrigger.isConnected) {
            try { lastTrigger.focus(); } catch (e) {}
        }
        lastTrigger = null;
    }

    function setBusy(modal, busy) {
        if (!modal) return;
        var submitBtn = modal.querySelector('[data-akv-name-port-submit]');
        var removeBtn = modal.querySelector('[data-akv-name-port-remove]');
        if (submitBtn) submitBtn.disabled = busy;
        if (removeBtn) removeBtn.disabled = busy;
    }

    function openModal(opts, triggerEl) {
        var modal = getModal();
        if (!modal) return;
        lastTrigger = triggerEl || null;
        var form = modal.querySelector('[data-akv-name-port-form]');
        var titleEl = modal.querySelector('[data-akv-name-port-title]');
        var bothNoteEl = modal.querySelector('[data-akv-name-port-both-note]');
        var removeBtn = modal.querySelector('[data-akv-name-port-remove]');
        var protoEl = form ? form.querySelector('[name="protocol"]') : null;
        var portEl = form ? form.querySelector('[name="port"]') : null;
        var nameEl = form ? form.querySelector('[name="name"]') : null;
        var oldNameEl = form ? form.querySelector('[data-akv-name-port-old-name]') : null;
        var entryProtoEl = form ? form.querySelector('[data-akv-name-port-entry-proto]') : null;
        var displayProtoEl = form ? form.querySelector('[data-akv-name-port-display-proto]') : null;
        var returnEl = form ? form.querySelector('[data-akv-name-port-return]') : null;
        var msgEl = modal.querySelector('[data-akv-name-port-msg]');

        var isEdit = opts.mode === 'edit';
        var isBoth = isEdit && !!opts.bothProtos;
        activeMode = isEdit ? 'edit' : 'create';

        var normProto = String(opts.proto || '').toUpperCase();
        var cleanProto = (normProto === 'TCP' || normProto === 'UDP') ? normProto : '';
        var normDisp = String(opts.displayProto || opts.proto || '').toUpperCase();
        var cleanDisp = (normDisp === 'TCP' || normDisp === 'UDP') ? normDisp : '';

        if (titleEl) titleEl.textContent = isEdit ? 'Rename port' : 'Name this port';
        if (bothNoteEl) bothNoteEl.hidden = !isBoth;
        if (removeBtn) removeBtn.hidden = !isEdit;
        if (form) {
            form.action = isEdit
                ? (form.getAttribute('data-update-url') || form.action)
                : (form.getAttribute('data-store-url') || form.action);
        }
        if (protoEl) {
            protoEl.value = isBoth ? '' : cleanProto;
            protoEl.disabled = isEdit;
        }
        if (portEl) {
            portEl.value = String(opts.port || '');
            portEl.readOnly = true;
        }
        if (nameEl) nameEl.value = isEdit ? String(opts.currentName || '') : '';
        if (oldNameEl) oldNameEl.value = isEdit ? String(opts.currentName || '') : '';
        if (entryProtoEl) entryProtoEl.value = isBoth ? '' : cleanProto;
        if (displayProtoEl) displayProtoEl.value = cleanDisp;
        if (returnEl) {
            try {
                var u = new URL(buildReturnUrl(), window.location.href);
                returnEl.value = u.pathname + u.search + u.hash;
            } catch (e) {
                returnEl.value = '';
            }
        }
        setBusy(modal, false);
        if (msgEl) { msgEl.textContent = ''; msgEl.className = 'akv-np-msg'; }
        modal.hidden = false;
        if (nameEl) {
            setTimeout(function () {
                nameEl.focus();
                if (isEdit && typeof nameEl.select === 'function') nameEl.select();
            }, 20);
        }
    }

    function sendPortRequest(form, url, payload, progressText) {
        var modal = getModal();
        var msgEl = modal ? modal.querySelector('[data-akv-name-port-msg]') : null;
        var tokenEl = form.querySelector('input[name="_token"]');
        var metaToken = document.querySelector('meta[name="csrf-token"]');
        var csrf = (tokenEl && tokenEl.value) || (metaToken && metaToken.getAttribute('content')) || '';
        setBusy(modal, true);
        if (msgEl) { msgEl.textContent = progressText; msgEl.className = 'akv-np-msg'; }

        fetch(url, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrf,
                'X-Requested-With': 'XMLHttpRequest'
            },
            credentials: 'same-origin',
            body: JSON.stringify(payload)
        }).then(function (resp) {
            return resp.json().catch(function () { return {}; }).then(function (body) {
                if (!resp.ok || body.ok === false) {
                    throw new Error(body.message || ('Request failed (HTTP ' + resp.status + ')'));
                }
                if (msgEl) {
                    msgEl.textContent = body.message || 'Saved. Reloading…';
                    msgEl.className = 'akv-np-msg is-ok';
                }
                var targetUrl = buildReturnUrl();
                setTimeout(function () {
                    if (targetUrl && targetUrl !== window.location.href && typeof window.location.assign === 'function') {
                        window.location.assign(targetUrl);
                    } else {
                        window.location.reload();
                    }
                }, 350);
            });
        }).catch(function (err) {
            if (msgEl) {
                msgEl.textContent = (err && err.message) ? err.message : 'Unable to update port name.';
                msgEl.className = 'akv-np-msg is-err';
            }
            setBusy(modal, false);
        });
    }

    document.addEventListener('click', function (ev) {
        var trigger = ev.target && ev.target.closest ? ev.target.closest('[data-akv-name-port]') : null;
        if (trigger) {
            ev.preventDefault();
            openModal({
                mode: trigger.getAttribute('data-mode') || 'create',
                proto: trigger.getAttribute('data-proto') || '',
                displayProto: trigger.getAttribute('data-display-proto') || trigger.getAttribute('data-proto') || '',
                port: trigger.getAttribute('data-port') || '',
                currentName: trigger.getAttribute('data-current-name') || '',
                bothProtos: trigger.getAttribute('data-both-protos') === '1'
            }, trigger);
            return;
        }
        var removeBtn = ev.target && ev.target.closest ? ev.target.closest('[data-akv-name-port-remove]') : null;
        if (removeBtn) {
            ev.preventDefault();
            var modal = getModal();
            var form = modal ? modal.querySelector('[data-akv-name-port-form]') : null;
            if (!form || typeof fetch !== 'function') return;
            var delUrl = form.getAttribute('data-delete-url');
            if (!delUrl) return;
            var payload = {
                protocol: (form.querySelector('[data-akv-name-port-entry-proto]') || {}).value || '',
                entry_protocol: (form.querySelector('[data-akv-name-port-entry-proto]') || {}).value || '',
                display_protocol: (form.querySelector('[data-akv-name-port-display-proto]') || {}).value || '',
                port: (form.querySelector('[name="port"]') || {}).value || '',
                old_name: (form.querySelector('[data-akv-name-port-old-name]') || {}).value || '',
                return_url: (form.querySelector('[data-akv-name-port-return]') || {}).value || ''
            };
            sendPortRequest(form, delUrl, payload, 'Removing…');
            return;
        }
        var closeBtn = ev.target && ev.target.closest ? ev.target.closest('[data-akv-name-port-close]') : null;
        if (closeBtn) {
            ev.preventDefault();
            closeModal();
            return;
        }
        var modalEl = getModal();
        if (modalEl && !modalEl.hidden && ev.target === modalEl) {
            closeModal();
        }
    });

    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape') {
            var modal = getModal();
            if (modal && !modal.hidden) closeModal();
        }
    });

    document.addEventListener('submit', function (ev) {
        var form = ev.target && ev.target.matches && ev.target.matches('[data-akv-name-port-form]') ? ev.target : null;
        if (!form || typeof fetch !== 'function') return;
        ev.preventDefault();
        var isEdit = activeMode === 'edit';
        var url = isEdit
            ? (form.getAttribute('data-update-url') || form.action)
            : (form.getAttribute('data-store-url') || form.action);
        var payload = isEdit
            ? {
                protocol: (form.querySelector('[data-akv-name-port-entry-proto]') || {}).value || '',
                entry_protocol: (form.querySelector('[data-akv-name-port-entry-proto]') || {}).value || '',
                display_protocol: (form.querySelector('[data-akv-name-port-display-proto]') || {}).value || '',
                port: (form.querySelector('[name="port"]') || {}).value || '',
                name: (form.querySelector('[name="name"]') || {}).value || '',
                old_name: (form.querySelector('[data-akv-name-port-old-name]') || {}).value || '',
                return_url: (form.querySelector('[data-akv-name-port-return]') || {}).value || ''
            }
            : {
                protocol: (form.querySelector('[name="protocol"]') || {}).value || '',
                port: (form.querySelector('[name="port"]') || {}).value || '',
                name: (form.querySelector('[name="name"]') || {}).value || '',
                return_url: (form.querySelector('[data-akv-name-port-return]') || {}).value || ''
            };
        sendPortRequest(form, url, payload, 'Saving…');
    });
})();
</script>
