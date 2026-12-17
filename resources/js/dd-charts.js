/*
 * Interactive charts for the Barracuda pages (progressive enhancement of server-rendered markup).
 *
 * The server always renders a legend, a table and the figures; this module only adds behaviour. Data comes from a
 * <script type="application/json"> island (not executable, so it needs no CSP nonce). SVG is built with
 * createElementNS/textContent only: nothing from the data is ever parsed as HTML.
 *
 * Keyboard: the plot is one tab stop; Left/Right/Home/End move between days, Enter/Space pins a day, Esc clears.
 * Hooks:  figure[data-dd-chart="<island id>"]   legend items li[data-dd-series]   threat rows li[data-dd-threat]
 */
const NS = 'http://www.w3.org/2000/svg';
const H = 220, PAD = { l: 44, r: 8, t: 8, b: 24 };

const el = (tag, attrs = {}, text) => {
    const n = document.createElementNS(NS, tag);
    for (const [k, v] of Object.entries(attrs)) n.setAttribute(k, v);
    if (text !== undefined) n.textContent = text;
    return n;
};
const num = (n) => Number(n).toLocaleString();

export function niceMax(max) {
    const top = Math.max(4, max);
    const mag = 10 ** Math.max(0, Math.floor(Math.log10(top)) - 1);
    return Math.ceil(top / (4 * mag)) * 4 * mag;
}

function mount(fig) {
    const island = document.getElementById(fig.dataset.ddChart);
    const plot = fig.querySelector('.dd-emchart__plot');
    if (!island || !plot) return;
    let data;
    try { data = JSON.parse(island.textContent); } catch { return; }
    const days = data.days || [];
    if (!days.length) return;

    const colours = { threat: 'var(--dd-text-soft)', ...data.colours };
    const state = { hidden: new Set(), threat: null, pinned: null, focus: 0, hadFocus: false };

    const tip = document.createElement('div');
    tip.className = 'dd-tip';
    tip.hidden = true;
    const wrap = document.createElement('div');
    wrap.className = 'dd-emchart__svgwrap';
    plot.replaceChildren(wrap);
    plot.removeAttribute('role');
    plot.removeAttribute('aria-label');
    plot.classList.add('is-interactive');

    // Polite status line: says what the chart now shows after a filter or toggle (not on every hover).
    const status = document.createElement('p');
    status.className = 'ui-sr-only';
    status.setAttribute('role', 'status');
    fig.append(status);

    const chip = document.createElement('button');
    chip.type = 'button';
    chip.className = 'dd-emchart__filter';
    chip.hidden = true;
    fig.querySelector('.dd-emchart__title')?.after(chip);

    const series = () => (state.threat ? ['threat'] : data.series.filter((s) => !state.hidden.has(s)));
    const val = (d, s) => (s === 'threat' ? (data.threats[state.threat]?.[d.day] ?? 0) : d[s]);
    const total = (d) => series().reduce((a, s) => a + val(d, s), 0);
    const nameOf = (s) => (s === 'threat' ? state.threat : (data.names[s] || s));
    const label = () => `${data.title || 'Daily mail'}${state.threat ? `, filtered to ${state.threat}` : ''}, ${days.length} days. Use the arrow keys to move between days. Expand View as a table for exact figures.`;
    const dayLabel = (d) => `${d.label}: ${series().map((s) => `${nameOf(s)} ${num(val(d, s))}`).join(', ')}`;

    function draw() {
        const restoreFocus = wrap.contains(document.activeElement) && document.activeElement !== document.body;
        const W = Math.max(300, Math.min(640, wrap.clientWidth || 640));
        const cur = series();
        const max = niceMax(Math.max(0, ...days.map(total)));
        const iw = W - PAD.l - PAD.r, ih = H - PAD.t - PAD.b;
        const bw = iw / days.length;
        const svg = el('svg', { viewBox: `0 0 ${W} ${H}`, class: 'dd-emchart__svg', role: 'group', 'aria-label': label() });
        for (let i = 0; i <= 4; i++) {
            const y = PAD.t + ih - (ih * i) / 4;
            svg.append(el('line', { x1: PAD.l, x2: W - PAD.r, y1: y, y2: y, class: 'dd-emchart__grid' }));
            svg.append(el('text', { x: PAD.l - 6, y: y + 4, 'text-anchor': 'end', class: 'dd-emchart__tick' }, num((max * i) / 4)));
        }
        const every = Math.max(1, Math.ceil(days.length / (W < 420 ? 5 : 8)));
        days.forEach((d, i) => {
            // Roving tabindex: one tab stop for the whole plot.
            const g = el('g', { class: 'dd-emchart__day' + (state.pinned === i ? ' is-pinned' : ''), tabindex: i === state.focus ? 0 : -1, role: 'img', 'aria-label': dayLabel(d), 'data-i': i });
            g.append(el('rect', { x: PAD.l + i * bw, y: PAD.t, width: bw, height: ih, class: 'dd-emchart__hit' }));
            let y = PAD.t + ih;
            for (const s of cur) {
                const h = (val(d, s) / max) * ih;
                if (h <= 0) continue;
                y -= h;
                g.append(el('rect', { x: PAD.l + i * bw + bw * 0.12, y, width: bw * 0.76, height: h, fill: colours[s] || 'var(--dd-accent)', rx: 1.5 }));
            }
            if (i % every === 0 || (i === days.length - 1 && (days.length - 1) % every >= every / 2)) {
                svg.append(el('text', { x: PAD.l + i * bw + bw / 2, y: H - 6, 'text-anchor': 'middle', class: 'dd-emchart__tick' }, d.label));
            }
            svg.append(g);
        });
        wrap.replaceChildren(svg, tip);
        svg.querySelectorAll('.dd-emchart__day').forEach((g) => {
            const i = Number(g.dataset.i);
            g.addEventListener('pointerenter', () => show(i, g));
            g.addEventListener('pointerleave', () => { if (state.pinned === null) hide(); });
            g.addEventListener('focus', () => { state.focus = i; state.hadFocus = true; show(i, g); });
            g.addEventListener('blur', () => { state.hadFocus = false; if (state.pinned === null) hide(); });
            g.addEventListener('click', () => pin(i));
            g.addEventListener('keydown', (e) => {
                const move = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: days.length - 1 }[e.key];
                if (move !== undefined) { e.preventDefault(); focusDay(Math.max(0, Math.min(days.length - 1, move))); }
                else if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pin(i); }
            });
        });
        if (restoreFocus) focusDay(state.focus);
        if (state.pinned !== null) show(state.pinned, svg.querySelector(`[data-i="${state.pinned}"]`));
    }

    function focusDay(i) {
        state.focus = i;
        const svg = wrap.querySelector('svg');
        svg?.querySelectorAll('.dd-emchart__day').forEach((g) => g.setAttribute('tabindex', Number(g.dataset.i) === i ? '0' : '-1'));
        svg?.querySelector(`[data-i="${i}"]`)?.focus();
    }
    function pin(i) { state.pinned = state.pinned === i ? null : i; state.focus = i; draw(); if (state.pinned === null) hide(); }

    function show(i, g) {
        const d = days[i];
        tip.replaceChildren();
        const h = document.createElement('strong');
        h.textContent = d.label;
        tip.append(h);
        for (const s of series()) {
            const row = document.createElement('div');
            row.className = 'dd-tip__row';
            const sw = document.createElement('span');
            sw.className = 'dd-emchart__swatch';
            sw.style.background = colours[s] || 'var(--dd-accent)';
            const name = document.createElement('span');
            name.textContent = nameOf(s);
            const n = document.createElement('b');
            n.textContent = num(val(d, s));
            row.append(sw, name, n);
            tip.append(row);
        }
        if (!state.threat && d.allowed !== undefined && !data.series.includes('allowed')) {
            const r = document.createElement('div');
            r.className = 'dd-tip__row dd-tip__muted';
            r.textContent = `Delivered ${num(d.allowed)}`;
            tip.append(r);
        }
        tip.hidden = false;
        const box = wrap.getBoundingClientRect();
        const gb = g.getBoundingClientRect();
        const half = (tip.offsetWidth || 150) / 2;
        tip.style.left = `${Math.min(Math.max(gb.left - box.left + gb.width / 2, half), box.width - half)}px`;
    }
    function hide() { tip.hidden = true; }

    // Legend: real buttons with aria-pressed. The last visible series cannot be hidden; with a threat filter the legend is inactive.
    const legend = [...fig.querySelectorAll('[data-dd-series]')].map((li) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'dd-emchart__legbtn';
        btn.append(...li.childNodes);
        li.append(btn);
        btn.setAttribute('aria-pressed', 'true');
        btn.addEventListener('click', () => {
            const s = li.dataset.ddSeries;
            if (state.threat) return;
            if (state.hidden.has(s)) state.hidden.delete(s);
            else if (data.series.length - state.hidden.size > 1) state.hidden.add(s);
            else { status.textContent = 'At least one series must stay visible.'; return; }
            state.pinned = null;
            syncLegend();
            status.textContent = `${nameOf(s)} ${state.hidden.has(s) ? 'hidden' : 'shown'}.`;
            draw();
        });
        return { li, btn };
    });
    function syncLegend() {
        legend.forEach(({ li, btn }) => {
            const off = state.hidden.has(li.dataset.ddSeries);
            btn.setAttribute('aria-pressed', String(!off));
            btn.setAttribute('aria-disabled', String(!!state.threat));
            li.classList.toggle('is-off', off || !!state.threat);
        });
    }

    // Threat rows filter the chart to that threat; click again, the chip or Esc to clear.
    const rows = [...document.querySelectorAll('[data-dd-threat]')].filter((r) => r.dataset.ddFor === fig.dataset.ddChart);
    const setThreat = (t) => {
        state.threat = t; state.pinned = null;
        rows.forEach((r) => { r.classList.toggle('is-active', r.dataset.ddThreat === t); r.setAttribute('aria-pressed', String(r.dataset.ddThreat === t)); });
        chip.hidden = !t;
        chip.textContent = t ? `Filtered to ${t} ×` : '';
        chip.setAttribute('aria-label', t ? `Clear filter: ${t}` : '');
        status.textContent = t ? `Chart filtered to ${t}.` : 'Filter cleared.';
        syncLegend();
        draw();
        if (t) fig.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    };
    rows.forEach((r) => {
        r.setAttribute('role', 'button'); r.tabIndex = 0; r.setAttribute('aria-pressed', 'false');
        const go = () => setThreat(state.threat === r.dataset.ddThreat || !data.threats[r.dataset.ddThreat] ? null : r.dataset.ddThreat);
        r.addEventListener('click', go);
        r.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); go(); } });
    });
    chip.addEventListener('click', () => setThreat(null));
    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape' || !fig.isConnected) return;
        if (state.threat) setThreat(null);
        else if (state.pinned !== null) { state.pinned = null; hide(); draw(); }
    });

    let lastW = 0;
    if (typeof ResizeObserver !== 'undefined') {
        new ResizeObserver(() => { const w = wrap.clientWidth; if (w && Math.abs(w - lastW) > 24) { lastW = w; draw(); } }).observe(wrap);
    }
    syncLegend();
    draw();
}

function init(root = document) { root.querySelectorAll('figure[data-dd-chart]:not([data-dd-ready])').forEach((f) => { f.dataset.ddReady = '1'; mount(f); }); }
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => init()); else init();
