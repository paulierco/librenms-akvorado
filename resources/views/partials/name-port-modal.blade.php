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
    .akv-np-actions { display:flex; justify-content:flex-end; gap:8px; margin-top:12px }
</style>
<div class="akv-np-backdrop" data-akv-name-port-modal hidden role="dialog" aria-modal="true" aria-labelledby="akv-np-title">
    <div class="akv-np-dialog">
        <div class="akv-np-head">
            <h4 id="akv-np-title">Name this port</h4>
            <button type="button" class="akv-np-close" data-akv-name-port-close aria-label="Close">&times;</button>
        </div>
        <form method="post" action="{{ route('akvorado.port-names.store') }}" data-akv-name-port-form>
            @csrf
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

    function getModal() {
        return document.querySelector('[data-akv-name-port-modal]');
    }

    function closeModal() {
        var modal = getModal();
        if (!modal) return;
        modal.hidden = true;
    }

    function openModal(proto, port) {
        var modal = getModal();
        if (!modal) return;
        var form = modal.querySelector('[data-akv-name-port-form]');
        var protoEl = form ? form.querySelector('[name="protocol"]') : null;
        var portEl = form ? form.querySelector('[name="port"]') : null;
        var nameEl = form ? form.querySelector('[name="name"]') : null;
        var msgEl = modal.querySelector('[data-akv-name-port-msg]');
        if (protoEl) {
            var normProto = String(proto || '').toUpperCase();
            protoEl.value = (normProto === 'TCP' || normProto === 'UDP') ? normProto : '';
        }
        if (portEl) portEl.value = String(port || '');
        if (nameEl) nameEl.value = '';
        if (msgEl) { msgEl.textContent = ''; msgEl.className = 'akv-np-msg'; }
        modal.hidden = false;
        if (nameEl) setTimeout(function () { nameEl.focus(); }, 20);
    }

    document.addEventListener('click', function (ev) {
        var trigger = ev.target && ev.target.closest ? ev.target.closest('[data-akv-name-port]') : null;
        if (trigger) {
            ev.preventDefault();
            openModal(trigger.getAttribute('data-proto') || '', trigger.getAttribute('data-port') || '');
            return;
        }
        var closeBtn = ev.target && ev.target.closest ? ev.target.closest('[data-akv-name-port-close]') : null;
        if (closeBtn) {
            ev.preventDefault();
            closeModal();
            return;
        }
        var modal = getModal();
        if (modal && !modal.hidden && ev.target === modal) {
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
        var modal = getModal();
        var msgEl = modal ? modal.querySelector('[data-akv-name-port-msg]') : null;
        var submitBtn = form.querySelector('[data-akv-name-port-submit]');
        var tokenEl = form.querySelector('input[name="_token"]');
        var metaToken = document.querySelector('meta[name="csrf-token"]');
        var csrf = (tokenEl && tokenEl.value) || (metaToken && metaToken.getAttribute('content')) || '';
        var payload = {
            protocol: (form.querySelector('[name="protocol"]') || {}).value || '',
            port: (form.querySelector('[name="port"]') || {}).value || '',
            name: (form.querySelector('[name="name"]') || {}).value || ''
        };
        if (submitBtn) submitBtn.disabled = true;
        if (msgEl) { msgEl.textContent = 'Saving…'; msgEl.className = 'akv-np-msg'; }
        fetch(form.action, {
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
                    throw new Error(body.message || ('Save failed (HTTP ' + resp.status + ')'));
                }
                if (msgEl) {
                    msgEl.textContent = body.message || 'Saved. Reloading…';
                    msgEl.className = 'akv-np-msg is-ok';
                }
                setTimeout(function () { window.location.reload(); }, 350);
            });
        }).catch(function (err) {
            if (msgEl) {
                msgEl.textContent = (err && err.message) ? err.message : 'Unable to save port name.';
                msgEl.className = 'akv-np-msg is-err';
            }
            if (submitBtn) submitBtn.disabled = false;
        });
    });
})();
</script>
