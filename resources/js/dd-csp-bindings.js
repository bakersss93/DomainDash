/*
 * Replacement for inline on*="" handlers so the Content-Security-Policy can drop 'unsafe-inline' for scripts.
 *
 *   data-click="fn" | "fn1;fn2"   call window.fn on click (no arguments for chains)
 *   data-change / data-input      same, for change / input
 *   data-args='["a", 1, "$el", "$event"]'   JSON arguments; "$el" is the element, "$event" the event
 *   data-confirm="Are you sure?"  confirm() before a click or a form submit; Cancel stops it
 *   data-autosubmit               submit the surrounding form when the control changes
 *   data-stop                     stopPropagation on click
 *   data-dismiss="selector"       remove the closest ancestor matching selector on click
 *
 * Handlers are bound directly (like inline attributes were), at load and for markup inserted later.
 */
function args(el, event) {
    if (!el.dataset.args) return [];
    let list;
    try { list = JSON.parse(el.dataset.args); } catch { return []; }
    return (Array.isArray(list) ? list : []).map((a) => (a === '$el' ? el : a === '$event' ? event : a));
}

function call(el, event, names) {
    const list = String(names).split(';').map((n) => n.trim()).filter(Boolean);
    list.forEach((name) => {
        const fn = window[name];
        if (typeof fn === 'function') fn(...(list.length === 1 ? args(el, event) : []));
    });
}

function bind(el) {
    if (el.__ddBound || el.nodeType !== 1) return;
    el.__ddBound = true;

    if (el.dataset.stop !== undefined) el.addEventListener('click', (e) => e.stopPropagation());
    if (el.dataset.dismiss) el.addEventListener('click', () => el.closest(el.dataset.dismiss)?.remove());
    if (el.dataset.autosubmit !== undefined) el.addEventListener('change', () => el.form?.submit());
    if (el.dataset.click) el.addEventListener('click', (e) => call(el, e, el.dataset.click));
    if (el.dataset.change) el.addEventListener('change', (e) => call(el, e, el.dataset.change));
    if (el.dataset.input) el.addEventListener('input', (e) => call(el, e, el.dataset.input));
    // Forms that run their own AJAX submit (and confirm) keep doing so.
    if (el.dataset.confirm && el.dataset.partnerAjax === undefined && el.dataset.barracudaAjax === undefined) {
        el.addEventListener(el.tagName === 'FORM' ? 'submit' : 'click', (e) => {
            if (!window.confirm(el.dataset.confirm)) { e.preventDefault(); e.stopImmediatePropagation(); }
        }, true);
    }
}

const SELECTOR = '[data-click],[data-change],[data-input],[data-confirm],[data-autosubmit],[data-stop],[data-dismiss]';

function scan(root) {
    if (root.nodeType !== 1 && root.nodeType !== 9) return;
    if (root.nodeType === 1 && root.matches(SELECTOR)) bind(root);
    root.querySelectorAll(SELECTOR).forEach(bind);
}

function start() {
    scan(document);
    new MutationObserver((records) => records.forEach((r) => r.addedNodes.forEach(scan))).observe(document.documentElement, { childList: true, subtree: true });
}

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();

// Small helpers for call sites that used to be written inline.
window.ddGo = (url) => { window.location.href = url; };
window.ddPrint = () => window.print();
window.ddAddClass = (id, cls) => document.getElementById(id)?.classList.add(cls);
