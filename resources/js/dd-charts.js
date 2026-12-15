/*
 * Interactive charts for the Barracuda pages (progressive enhancement of server-rendered markup).
 *
 * The server always renders a legend, a table and the figures; this module only adds behaviour. Data comes from a
 * <script type="application/json"> island (not executable, so it needs no CSP nonce). SVG is built with
 * createElementNS/textContent only: nothing from the data is ever parsed as HTML.
 *
 * Hooks:  figure[data-dd-chart="<island id>"]   legend items li[data-dd-series]   threat rows li[data-dd-threat]
 */
const NS = 'http://www.w3.org/2000/svg';
const W = 640, H = 220, PAD = { l: 44, r: 8, t: 8, b: 24 };

const el = (tag, attrs = {}, text) => {
    const n = document.createElementNS(NS, tag);
    for (const [k, v] of Object.entries(attrs)) n.setAttribute(k, v);
    if (text !== undefined) n.textContent = text;
    return n;
};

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

    const colours = { threat: 'var(--dd-warning)', ...data.colours };
    const state = { hidden: new Set(), threat: null, pinned: null };

    const tip = document.createElement('div');
    tip.className = 'dd-tip';
    tip.hidden = true;
    tip.setAttribute('role', 'status');
    const wrap = document.createElement('div');
    wrap.className = 'dd-emchart__svgwrap';
    plot.replaceChildren(wrap);
    plot.removeAttribute('role');
    plot.classList.add('is-interactive');
    wrap.appendChild(tip);

    const chip = document.createElement('button');
    chip.type = 'button';
    chip.className = 'dd-emchart__filter';
    chip.hidden = true;
    fig.querySelector('.dd-emchart__title')?.after(chip);

    const series = () => (state.threat ? ['threat'] : data.series.filter((s) => !state.hidden.has(s)));
    const val = (d, s) => (s === 'threat' ? (data.threats[state.threat]?.[d.day] ?? 0) : d[s]);
    const total = (d) => series().reduce((a, s) => a + val(d, s), 0);

    function draw() {
        const cur = series();
        const max = niceMax(Math.max(0, ...days.map(total)));
        const iw = W - PAD.l - PAD.r, ih = H - PAD.t - PAD.b;
        const bw = iw / days.length;
        const svg = el('svg', { viewBox: `0 0 ${W} ${H}`, class: 'dd-emchart__svg', role: 'img', 'aria-label': `Daily mail stopped, ${days.length} days. Use the table below for exact figures.` });
        for (let i = 0; i <= 4; i++) {
            const y = PAD.t + ih - (ih * i) / 4;
            svg.append(el('line', { x1: PAD.l, x2: W - PAD.r, y1: y, y2: y, class: 'dd-emchart__grid' }));
            svg.append(el('text', { x: PAD.l - 6, y: y + 4, 'text-anchor': 'end', class: 'dd-emchart__tick' }, ((max * i) / 4).toLocaleString()));
        }
        days.forEach((d, i) => {
            const g = el('g', { class: 'dd-emchart__day' + (state.pinned === i ? ' is-pinned' : ''), tabindex: 0, 'data-i': i });
            g.append(el('rect', { x: PAD.l + i * bw, y: PAD.t, width: bw, height: ih, class: 'dd-emchart__hit' }));
            let y = PAD.t + ih;
            for (const s of cur) {
                const h = (val(d, s) / max) * ih;
                if (h <= 0) continue;
                y -= h;
                g.append(el('rect', { x: PAD.l + i * bw + bw * 0.12, y, width: bw * 0.76, height: h, fill: colours[s] || 'var(--dd-accent)', rx: 1.5 }));
            }
            const every = Math.max(1, Math.ceil(days.length / 8));
            if (i % every === 0 || (i === days.length - 1 && (days.length - 1) % every >= every / 2)) {
                svg.append(el('text', { x: PAD.l + i * bw + bw / 2, y: H - 6, 'text-anchor': 'middle', class: 'dd-emchart__tick' }, d.label));
            }
            svg.append(g);
        });
        wrap.replaceChildren(svg, tip);
        const on = (g, e) => {
            const i = Number(g.dataset.i);
            if (e === 'show') show(i, g); else hide();
        };
        svg.querySelectorAll('.dd-emchart__day').forEach((g) => {
            g.addEventListener('pointerenter', () => on(g, 'show'));
            g.addEventListener('pointerleave', () => { if (state.pinned === null) hide(); });
            g.addEventListener('focus', () => on(g, 'show'));
            g.addEventListener('blur', () => { if (state.pinned === null) hide(); });
            g.addEventListener('click', () => { state.pinned = state.pinned === Number(g.dataset.i) ? null : Number(g.dataset.i); draw(); if (state.pinned !== null) show(state.pinned, svg.querySelector(`[data-i="${state.pinned}"]`)); });
        });
    }

    function show(i, g) {
        const d = days[i];
        tip.replaceChildren();
        const h = document.createElement('strong');
        h.textContent = d.label;
        tip.append(h);
        const rows = state.threat ? ['threat'] : data.series;
        for (const s of rows) {
            const row = document.createElement('div');
            row.className = 'dd-tip__row';
            const sw = document.createElement('span');
            sw.className = 'dd-emchart__swatch';
            sw.style.background = colours[s] || 'var(--dd-accent)';
            const label = document.createElement('span');
            label.textContent = s === 'threat' ? state.threat : (data.names[s] || s);
            const n = document.createElement('b');
            n.textContent = val(d, s).toLocaleString();
            row.append(sw, label, n);
            tip.append(row);
        }
        if (d.allowed !== undefined && !data.series.includes('allowed')) {
            const r = document.createElement('div');
            r.className = 'dd-tip__row dd-tip__muted';
            r.textContent = `Delivered ${d.allowed.toLocaleString()}`;
            tip.append(r);
        }
        tip.hidden = false;
        const box = wrap.getBoundingClientRect();
        const gb = g.getBoundingClientRect();
        const left = gb.left - box.left + gb.width / 2;
        tip.style.left = `${Math.min(Math.max(left, 70), box.width - 70)}px`;
    }
    function hide() { tip.hidden = true; }

    // Legend items become toggle buttons (at least one series must stay on).
    fig.querySelectorAll('[data-dd-series]').forEach((li) => {
        li.setAttribute('role', 'button');
        li.tabIndex = 0;
        li.setAttribute('aria-pressed', 'true');
        const flip = () => {
            const s = li.dataset.ddSeries;
            if (state.threat) return;
            if (state.hidden.has(s)) state.hidden.delete(s);
            else if (data.series.length - state.hidden.size > 1) state.hidden.add(s);
            li.setAttribute('aria-pressed', String(!state.hidden.has(s)));
            li.classList.toggle('is-off', state.hidden.has(s));
            state.pinned = null; draw();
        };
        li.addEventListener('click', flip);
        li.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); flip(); } });
    });

    // Threat rows filter the chart to that threat; click again, the chip or Esc to clear.
    const rows = [...document.querySelectorAll('[data-dd-threat]')].filter((r) => r.dataset.ddFor === fig.dataset.ddChart);
    const setThreat = (t) => {
        state.threat = t; state.pinned = null;
        rows.forEach((r) => r.classList.toggle('is-active', r.dataset.ddThreat === t));
        chip.hidden = !t;
        chip.textContent = t ? `Showing: ${t} ×` : '';
        draw();
    };
    rows.forEach((r) => {
        r.setAttribute('role', 'button'); r.tabIndex = 0;
        const go = () => setThreat(state.threat === r.dataset.ddThreat || !data.threats[r.dataset.ddThreat] ? null : r.dataset.ddThreat);
        r.addEventListener('click', go);
        r.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); go(); } });
    });
    chip.addEventListener('click', () => setThreat(null));
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && fig.isConnected) { if (state.threat) setThreat(null); else { state.pinned = null; hide(); draw(); } } });

    draw();
}

function init(root = document) { root.querySelectorAll('figure[data-dd-chart]:not([data-dd-ready])').forEach((f) => { f.dataset.ddReady = '1'; mount(f); }); }
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => init()); else init();
