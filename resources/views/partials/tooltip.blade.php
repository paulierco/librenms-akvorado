{{-- Shared fast tooltip (one per page, viewport-safe, light/dark/390px, hover/keyboard/touch/Escape, textContent only). --}}
<style data-akv-tooltip-style>
    .akv-tooltip {
        position: fixed;
        z-index: 1080;
        top: 0;
        left: 0;
        max-width: min(320px, calc(100vw - 16px));
        padding: 6px 9px;
        border-radius: 6px;
        background: #1e293b;
        color: #f8fafc;
        border: 1px solid #334155;
        box-shadow: 0 8px 24px rgba(15, 23, 42, .28);
        font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
        font-size: 11.5px;
        font-weight: 500;
        line-height: 1.45;
        text-align: left;
        white-space: pre-line;
        overflow-wrap: anywhere;
        word-break: break-word;
        pointer-events: auto;
    }
    .akv-tooltip[hidden] {
        display: none !important;
    }
    html.dark .akv-tooltip, body.dark .akv-tooltip, [data-bs-theme="dark"] .akv-tooltip {
        background: #0f172a;
        color: #f1f5f9;
        border-color: #475569;
        box-shadow: 0 10px 28px rgba(0, 0, 0, .55);
    }
    .akv-port-more[tabindex="0"]:focus-visible,
    .akv-help-tip[tabindex="0"]:focus-visible,
    [data-akv-tip]:focus-visible {
        outline: 2px solid var(--akv-accent, #286fbc);
        outline-offset: 1px;
    }
</style>
<script>
(function () {
    'use strict';
    if (window.__akvTooltipWired) return;
    window.__akvTooltipWired = true;

    var HOVER_DELAY_MS = 60;
    var CLOSE_GRACE_MS = 120;
    var VIEWPORT_MARGIN = 8;
    var GAP = 7;

    var tipEl = null;
    var activeTrigger = null;
    var openedByTap = false;
    var openTimer = null;
    var closeTimer = null;
    var pointerOnTip = false;
    var lastTouchAt = 0;

    function ensureTooltip() {
        if (tipEl && tipEl.isConnected) return tipEl;
        var existing = document.getElementById('akv-shared-tooltip');
        if (existing) {
            tipEl = existing;
            return tipEl;
        }
        tipEl = document.createElement('div');
        tipEl.id = 'akv-shared-tooltip';
        tipEl.className = 'akv-tooltip';
        tipEl.setAttribute('role', 'tooltip');
        tipEl.hidden = true;
        document.body.appendChild(tipEl);

        tipEl.addEventListener('pointerenter', function (ev) {
            if (ev && ev.pointerType === 'touch') return;
            pointerOnTip = true;
            clearTimers();
        });
        tipEl.addEventListener('pointerleave', function (ev) {
            if (ev && ev.pointerType === 'touch') return;
            pointerOnTip = false;
            var rel = ev && ev.relatedTarget;
            if (activeTrigger && rel && (rel === activeTrigger || (activeTrigger.contains && activeTrigger.contains(rel)))) {
                return;
            }
            scheduleClose();
        });
        tipEl.addEventListener('mouseenter', function () {
            if (Date.now() - lastTouchAt < 700) return;
            pointerOnTip = true;
            clearTimers();
        });
        tipEl.addEventListener('mouseleave', function (ev) {
            if (Date.now() - lastTouchAt < 700) return;
            pointerOnTip = false;
            var rel = ev && ev.relatedTarget;
            if (activeTrigger && rel && (rel === activeTrigger || (activeTrigger.contains && activeTrigger.contains(rel)))) {
                return;
            }
            scheduleClose();
        });
        return tipEl;
    }

    function clearTimers() {
        if (openTimer !== null) { clearTimeout(openTimer); openTimer = null; }
        if (closeTimer !== null) { clearTimeout(closeTimer); closeTimer = null; }
    }

    function tipTextFor(el) {
        if (!el || !el.getAttribute) return '';
        var txt = el.getAttribute('data-akv-tip');
        return typeof txt === 'string' ? txt.trim() : '';
    }

    function findTrigger(node) {
        if (!node || !node.closest) return null;
        var el = node.closest('[data-akv-tip]');
        return (el && tipTextFor(el) !== '') ? el : null;
    }

    function isInsideLink(el) {
        return !!(el && el.closest && el.closest('a[href]'));
    }

    function isTapToggleTrigger(el) {
        if (!el || isInsideLink(el)) return false;
        return !!(
            (el.classList && (el.classList.contains('akv-port-more') || el.classList.contains('akv-help-tip')))
            || el.getAttribute('data-akv-tip-tap') === '1'
        );
    }

    function restoreAria(el) {
        if (!el) return;
        if (el.__akvHadDesc) {
            el.setAttribute('aria-describedby', el.__akvOrigDesc || '');
        } else {
            el.removeAttribute('aria-describedby');
        }
        delete el.__akvHadDesc;
        delete el.__akvOrigDesc;
    }

    function linkAria(el, id) {
        if (!el || !el.setAttribute) return;
        if (!Object.prototype.hasOwnProperty.call(el, '__akvHadDesc')) {
            el.__akvHadDesc = el.hasAttribute('aria-describedby');
            el.__akvOrigDesc = el.getAttribute('aria-describedby') || '';
        }
        var cur = el.__akvOrigDesc ? el.__akvOrigDesc.split(/\s+/).filter(Boolean) : [];
        if (cur.indexOf(id) === -1) cur.push(id);
        el.setAttribute('aria-describedby', cur.join(' '));
    }

    function positionTooltip(trigger) {
        if (!tipEl || !trigger || !trigger.getBoundingClientRect) return;
        var tr = trigger.getBoundingClientRect();
        var vw = window.innerWidth || document.documentElement.clientWidth || 390;
        var vh = window.innerHeight || document.documentElement.clientHeight || 600;
        tipEl.style.left = '0px';
        tipEl.style.top = '0px';
        var tw = tipEl.offsetWidth || 160;
        var th = tipEl.offsetHeight || 28;

        var top = tr.top - th - GAP;
        if (top < VIEWPORT_MARGIN) {
            top = tr.bottom + GAP;
        }
        if (top + th > vh - VIEWPORT_MARGIN) {
            top = Math.max(VIEWPORT_MARGIN, vh - th - VIEWPORT_MARGIN);
        }

        var left = tr.left + (tr.width / 2) - (tw / 2);
        var maxLeft = Math.max(VIEWPORT_MARGIN, vw - tw - VIEWPORT_MARGIN);
        if (left < VIEWPORT_MARGIN) left = VIEWPORT_MARGIN;
        if (left > maxLeft) left = maxLeft;

        tipEl.style.left = Math.round(left) + 'px';
        tipEl.style.top = Math.round(top) + 'px';
    }

    function openFor(trigger, byTap) {
        var text = tipTextFor(trigger);
        if (!text) {
            close();
            return;
        }
        clearTimers();
        var el = ensureTooltip();
        if (activeTrigger && activeTrigger !== trigger) {
            restoreAria(activeTrigger);
        }
        activeTrigger = trigger;
        openedByTap = !!byTap;
        el.textContent = text;
        el.hidden = false;
        linkAria(trigger, el.id);
        positionTooltip(trigger);
    }

    function close() {
        clearTimers();
        pointerOnTip = false;
        openedByTap = false;
        if (activeTrigger) {
            restoreAria(activeTrigger);
            activeTrigger = null;
        }
        if (tipEl) {
            tipEl.hidden = true;
            tipEl.textContent = '';
        }
    }

    function scheduleClose() {
        if (closeTimer !== null) clearTimeout(closeTimer);
        closeTimer = setTimeout(function () {
            closeTimer = null;
            if (!pointerOnTip) close();
        }, CLOSE_GRACE_MS);
    }

    function handleHoverIn(trigger) {
        if (!trigger) return;
        clearTimers();
        if (activeTrigger === trigger && tipEl && !tipEl.hidden) {
            positionTooltip(trigger);
            return;
        }
        openTimer = setTimeout(function () {
            openTimer = null;
            openFor(trigger, false);
        }, HOVER_DELAY_MS);
    }

    function handleHoverOut(trigger, related) {
        if (!trigger) return;
        if (related && (related === trigger || (trigger.contains && trigger.contains(related)))) {
            return;
        }
        if (tipEl && related && (related === tipEl || (tipEl.contains && tipEl.contains(related)))) {
            return;
        }
        if (openTimer !== null) {
            clearTimeout(openTimer);
            openTimer = null;
        }
        if (activeTrigger === trigger && !openedByTap) {
            scheduleClose();
        }
    }

    document.addEventListener('touchstart', function (ev) {
        lastTouchAt = Date.now();
        var target = ev.target;
        if (tipEl && !tipEl.hidden) {
            var insideTip = (target === tipEl || (tipEl.contains && tipEl.contains(target)));
            var trig = findTrigger(target);
            if (!insideTip && trig !== activeTrigger && !(trig && isTapToggleTrigger(trig))) {
                close();
            }
        }
    }, { passive: true });

    if (typeof window.PointerEvent === 'function') {
        document.addEventListener('pointerover', function (ev) {
            if (ev.pointerType === 'touch' || Date.now() - lastTouchAt < 700) return;
            var trig = findTrigger(ev.target);
            if (trig) handleHoverIn(trig);
        });
        document.addEventListener('pointerout', function (ev) {
            if (ev.pointerType === 'touch') return;
            var trig = findTrigger(ev.target);
            if (trig) handleHoverOut(trig, ev.relatedTarget);
        });
    } else {
        document.addEventListener('mouseover', function (ev) {
            if (Date.now() - lastTouchAt < 700) return;
            var trig = findTrigger(ev.target);
            if (trig) handleHoverIn(trig);
        });
        document.addEventListener('mouseout', function (ev) {
            if (Date.now() - lastTouchAt < 700) return;
            var trig = findTrigger(ev.target);
            if (trig) handleHoverOut(trig, ev.relatedTarget);
        });
    }

    document.addEventListener('focusin', function (ev) {
        var trig = findTrigger(ev.target);
        if (!trig) return;
        // On touch tap of a link, let navigation happen without flashing a tooltip.
        if (Date.now() - lastTouchAt < 700 && isInsideLink(trig)) return;
        openFor(trig, false);
    });

    document.addEventListener('focusout', function (ev) {
        var trig = findTrigger(ev.target);
        if (!trig || activeTrigger !== trig) return;
        if (pointerOnTip || openedByTap) return;
        var rel = ev.relatedTarget;
        if (tipEl && rel && (rel === tipEl || (tipEl.contains && tipEl.contains(rel)))) return;
        close();
    });

    document.addEventListener('click', function (ev) {
        var target = ev.target;
        if (tipEl && (target === tipEl || (tipEl.contains && tipEl.contains(target)))) {
            return;
        }
        var trig = findTrigger(target);
        if (trig && isTapToggleTrigger(trig)) {
            ev.preventDefault();
            if (activeTrigger === trig && tipEl && !tipEl.hidden && openedByTap) {
                close();
            } else {
                openFor(trig, true);
            }
            return;
        }
        // Tapping/clicking a link must always follow the link without interception.
        if (trig && isInsideLink(trig)) {
            return;
        }
        if (tipEl && !tipEl.hidden) {
            close();
        }
    });

    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && tipEl && !tipEl.hidden) {
            close();
            return;
        }
        if ((ev.key === 'Enter' || ev.key === ' ') && ev.target) {
            var trig = findTrigger(ev.target);
            if (trig && isTapToggleTrigger(trig)) {
                ev.preventDefault();
                if (activeTrigger === trig && tipEl && !tipEl.hidden) {
                    close();
                } else {
                    openFor(trig, true);
                }
            }
        }
    });

    function syncPosition() {
        if (!tipEl || tipEl.hidden || !activeTrigger) return;
        if (!activeTrigger.isConnected) {
            close();
            return;
        }
        var r = activeTrigger.getBoundingClientRect();
        var vw = window.innerWidth || document.documentElement.clientWidth || 390;
        var vh = window.innerHeight || document.documentElement.clientHeight || 600;
        if (r.bottom <= 0 || r.top >= vh || r.right <= 0 || r.left >= vw) {
            close();
            return;
        }
        positionTooltip(activeTrigger);
    }

    window.addEventListener('scroll', syncPosition, true);
    window.addEventListener('resize', syncPosition);
})();
</script>
