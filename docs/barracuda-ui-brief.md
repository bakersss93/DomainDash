# Barracuda section: interactive graphs and better report widgets (UI/UX brief)

Status: proposal. No application code was changed to produce it.
Scope: staff `resources/views/admin/barracuda/show.blade.php`, client `resources/views/barracuda/index.blade.php`, partials `_email`, `_tabs`, `_tab_products`, `_widgets`, `_products`, `_alerts`, services `app/Services/Barracuda/*`, CSS in `resources/css/app.css`.

---------------------------------------------------------------------------------------------------

## 1. What exists today (findings)

| Area | Today | Problem |
|---|---|---|
| Email chart (`_email.blade.php`, `EmailChart::stacked`) | Server-rendered CSS stacked bars (`.dd-emchart*`), only `title=""` tooltip, range via full page reload (`?range=7/14/30`), "View as a table" `<details>` | No real hover, no series toggle, no keyboard access, range change reloads the page, delivered mail is excluded from the chart (only blocked/quarantined/deferred), no outbound chart, no comparison with the previous period |
| Threat ranking (`.dd-rank*`) | Single-colour bars, top 6, not clickable | No share-of-total, no drill-down, no link to the chart |
| KPI tiles (`x-ui.stat`) | 4 tiles on the email tab, 4 on Overview. Values only | No delta vs previous period, no sparkline, no thresholds beyond `warning` |
| Report widgets (`_widgets.blade.php`, `BarracudaWidgets::table`) | Every widget is flattened to a plain table (max 25 rows, 8 columns, all cells `string`). Titles are raw widget names | This is the "generic, not showing a timeline" problem. Numbers, percentages, dates, statuses and time series all render identically as text. No proportion, trend, status colour, or summary. Cards repeat for each report with the same "last 30 days" text |
| Tabs (`BarracudaTabs`) | Link tabs (full reload), partition by regex on widget name: email / backup / other | Fine as navigation; tab choice is by name regex, so the backup tab is only as good as the regex |
| Overview | 4 stat tiles, products table, alerts table (`_alerts` has a severity filter) | No at-a-glance health; alert counts by severity exist (`alert_counts`) but are not charted |
| Data kept from EGD (`EgdStatistics::reduce`) | Per direction: `total`, `actions{allowed,blocked,quarantined,deferred}`, `threats{type=>n}`, `daily{day=>{action=>n}}`, `threat_daily{day=>{threat=>n}}`; top-level `period`, `count` (days). Only `_total` reasons are counted, `threat=none` excluded from threats | Rich enough for a proper interactive time series incl. delivered, outbound, and per-threat stacking. Not kept: per-reason breakdown (the `reason` part of `action:threat:reason`), hourly points, per-domain splits |
| Report widgets (`BarracudaReport.widgets`) | `[{name, data:[...]}]` no fixed schema (OpenAPI gives none). `data` items are scalars or associative arrays | Needs a client-side-safe **shape classifier** (section 6) instead of one table |
| Security | CSP `script-src 'self' 'nonce-…'`, `script-src-attr 'none'`, `connect-src 'self'`, `style-src 'unsafe-inline'`, no `eval` | A chart lib must not use `eval`/`new Function`, inline event attributes, or CDN. SVG `style=""` attributes are allowed (style-src has unsafe-inline), but we should prefer classes/CSS variables |
| JS | `resources/js/app.js` (Vite entry), `dd-csp-bindings.js` (`data-click`, `data-change`, `data-args`…), per-feature modules (`dd-list.js` etc.) | Show.blade.php still has one inline `<script @nonce>` for the billing modal; charts should not add more |

---------------------------------------------------------------------------------------------------

## 2. Research: what comparable platforms do

Sources I could verify (WebSearch/WebFetch): Barracuda Campus EGD docs, Veeam ONE and Acronis docs. Proofpoint Essentials, Mimecast, Stripe/Vercel/Linear patterns below are from general product knowledge and were not re-verified live; treat them as directional.

1. **Barracuda EGD dashboard** ([docs](https://documentation.campus.barracuda.com/wiki/spaces/EGD/pages/2850908)): Inbound/Outbound switch, domain filter, determination breakdown (allowed / blocked / quarantined / deferred), threat types. Pattern to keep: direction toggle + the four determinations as the fixed vocabulary (our `EgdStatistics::ACTIONS`). XDR trend views show threat-level share and threat types (Malware, Policy, Scamming, Spam).
2. **Proofpoint Essentials / Mimecast (directional)**: a top row of KPI tiles (messages, clean, spam, malware, impostor), one stacked time chart with a legend that doubles as a filter, and "top targeted users / top senders" ranked lists that click through to the message log. Pattern: legend = filter; ranked list = drill-down.
3. **Veeam ONE** ([VBR dashboard](https://helpcenter.veeam.com/docs/one/userguide/vbr_dashboard.html)): a single headline ratio ("Successful VMs Backup Ratio"), job status split (success / warning / error), counters with week-over-week arrows (e.g. repository free space). Pattern: one ratio + a three-state split, deltas as arrows.
4. **Acronis Cyber Backup** ([dashboard](https://acronis.com/en-us/support/documentation/AcronisCyberBackup_12.5/dashboard.html)): 20+ widgets as pies, bars, lists, tables; defaults are Protection status, "Not protected" list, 5 most recent active alerts; elements are clickable to the underlying list; export PDF/XLSX. Pattern: donut for protection status, "needs attention" list first, click-through.
5. **Stripe / Vercel / Linear analytics (directional)**: KPI tile = big number + delta chip + sparkline; one primary chart with crosshair tooltip listing every series at that x; range presets and drag-to-zoom; table below with sortable columns and inline bars; skeleton loaders; quiet greys with a single accent. Pattern: crosshair tooltip, delta chips, inline bars in tables.
6. **Backblaze**: no usable public dashboard documentation found; not relied upon.

Takeaways applied below: (a) every number gets context (delta, share, or trend); (b) legends are controls; (c) rankings and donuts are links into the filtered view; (d) one headline health indicator per tab; (e) tables are the fallback, not the default.

---------------------------------------------------------------------------------------------------

## 3. Principles

1. **Context over raw numbers.** Each KPI shows value, delta vs the previous equal-length period, and a sparkline when a series exists.
2. **Progressive enhancement.** Server renders accessible HTML (figure, data table, bars with real widths). JS upgrades it to interactive. With JS off, or CSP blocking, the page is still complete (the existing `<details>` table pattern stays).
3. **No colour-only meaning.** Every series has a colour **and** a pattern/marker and is directly labelled in the legend with its total.
4. **Same-origin, no eval, no inline handlers.** All behaviour comes from `data-dd-chart` hooks bound by one module.
5. **Shape-aware widgets.** Generic report widgets are classified (timeline, ratio, status list, ranking, key-value, table) and rendered with the matching component; the plain table remains the fallback and is always available via "View as table".
6. **Honest empty states.** Distinguish "no data yet", "no events in this period" (good news), "not available for this account", and "failed to load".
7. **Consistency with the rest of DomainDash.** Reuse tokens (`--dd-*`), `ui-card`, `ui-stat`, `ui-badge`, spacing scale; no new visual language.
8. **Same markup for staff and client** (the partials are shared); staff-only extras (billing, sync, raw data download) are gated by the existing `@can`/`$show` flags.

---------------------------------------------------------------------------------------------------

## 4. Library decision

Options considered:

| Option | Size (gzip, approx) | CSP | Pros | Cons |
|---|---|---|---|---|
| **Hand-written dependency-free SVG module (recommended)** | ~6-9 KB min+gzip for line/area/stacked-bar/donut/sparkline/bar-list + tooltip + legend | Safe: pure DOM + SVG, no eval, no style injection beyond attributes | Full control of tokens/dark mode/a11y; zero supply chain; same look as `.dd-emchart`; charts are small (<= 90 points x <= 6 series) so no perf concern | We own the code and tests; no free zoom/pan/brush; need our own axis tick maths (we already have `EmailChart::stacked` ticks logic to port) |
| uPlot | ~22 KB gzip (TanStack comparison, uplot 1.6.32) | Safe (canvas, no eval) but it injects a `<style>` element at runtime. Our `style-src` has `'unsafe-inline'`, so it works | Fast, zoom/brush built in | Canvas: weak a11y and harder dark-mode/token theming, no per-point DOM for keyboard/screen readers, ugly for donuts/bars (needs separate code) |
| Chart.js (tree-shaken) | ~45-60 KB gzip depending on registered parts (TanStack comparison) | Safe (canvas) | Familiar, plugin ecosystem | 5-10x our need; canvas a11y; colours read at construction so dark-mode switching needs manual update |
| ApexCharts | ~164 KB gzip main export (TanStack; other sources vary) | Injects styles and SVG; larger surface | Feature-rich | Largest, not justified |

**Recommendation: build one small dependency-free SVG module** (`resources/js/dd-charts.js`, target <= 10 KB gzip, hard budget 12 KB). Reasons: the data is tiny and daily, the needed chart types (stacked columns, line/area, sparkline, donut, horizontal bars) are simple in SVG, SVG gives per-element focus and ARIA, theming via CSS custom properties makes dark mode free, and it removes any CSP/supply-chain question. **Fallback decision rule:** if Phase 3 requires drag-zoom on hourly data or > ~500 points, adopt uPlot (lazy `import()` chunk, only on the email tab) rather than growing our module. Do not adopt Chart.js/ApexCharts.

Verify sizes with `vite build` + `gzip -c | wc -c` on the emitted chunk before merging (the third-party figures above disagree between sources).

---------------------------------------------------------------------------------------------------

## 5. Design tokens and colour

Existing tokens (light/dark both defined in `app.css`): `--dd-danger`, `--dd-warning`, `--dd-info`, `--dd-success`, `--dd-accent`, `--dd-accent-bright`, `--dd-text`, `--dd-text-soft`, `--dd-border`, `--dd-surface-muted`, `--dd-status-*-bg/fg`.

Today's chart palette (danger red / warning amber / info blue) is poor for red-green and some blue-orange deficiencies and relies on colour alone. Add a dedicated, validated **categorical chart palette** (Okabe-Ito derived, safe for deuteranopia/protanopia/tritanopia) as tokens, with a dark-mode override:

```css
:root {
  --dd-chart-blocked:     #c62828;  /* matches --dd-danger; vermillion family */
  --dd-chart-quarantined: #b45309;  /* matches --dd-warning */
  --dd-chart-deferred:    #2563eb;  /* matches --dd-info */
  --dd-chart-allowed:     #1a7f4b;  /* success; used only where delivered is plotted */
  --dd-chart-4: #7b3fa0;  --dd-chart-5: #0e8a8a;  --dd-chart-6: #8a6d00;  --dd-chart-other: #868c97;
  --dd-chart-grid: var(--dd-border);
  --dd-chart-axis: var(--dd-text-soft);
  --dd-chart-bg-hover: var(--dd-accent-soft);
}
html.dark { /* lighter variants, each >= 3:1 on the dark surface (WCAG 1.4.11) */
  --dd-chart-blocked: #ef6b6b; --dd-chart-quarantined: #e0a030; --dd-chart-deferred: #6ea3f5;
  --dd-chart-allowed: #5cc08a; --dd-chart-4: #b48be0; --dd-chart-5: #4fc3c3; --dd-chart-6: #d4b84a; --dd-chart-other: #8b92a0;
}
```

Rules:
- Semantic mapping is fixed across the whole section: **blocked = red, quarantined = amber, deferred = blue, delivered = green**. Same colours on KPI tiles, legend, donut, tooltip.
- Add a **pattern + marker** channel: blocked solid, quarantined diagonal hatch (SVG `<pattern>` defined once per chart), deferred dotted; line charts use marker shapes (circle, square, triangle). A "High-contrast pattern" is always on for stacked columns because adjacent segments are the main confusion risk; the hatch is subtle at normal zoom.
- Neighbouring stacked segments get a 1px `--dd-surface` stroke so they separate without relying on hue.
- Text on tinted backgrounds always uses `--dd-status-*-fg` (existing, AA-tested), never the series colour.
- Validate the palette once with a colour-blind simulator and a contrast script before merge; document results in the PR.

---------------------------------------------------------------------------------------------------

## 6. Data: what each visual needs

### 6.1 Available now (no sync change)

| Visual | Field |
|---|---|
| Daily stacked/area chart | `egd.inbound.daily[day][action]`, `egd.outbound.daily[...]` (incl. `allowed`) |
| Threat ranking / donut / threat-over-time | `egd.inbound.threats`, `threat_daily[day][threat]` |
| KPI + deltas | derive from `daily`: window `[-N..]` vs previous `[-2N..-N]`. **Only possible when `egd.count >= 2N`.** Today `RANGES = [7,14,30]`; if EGD returns 30 days, deltas exist for 7 and 14 only |
| Sparklines | `daily` sliced to window |
| Alert severity split | `$data['alert_counts']` (severity => n) |
| Product state split | `$data['products']->state` |

### 6.2 Not currently synced (decisions needed)

| Need | Why | Proposal |
|---|---|---|
| Longer EGD history (60-90 days) | Period-over-period delta for 30-day view; 90-day trend | Check whether `EgdClient` can request a longer `period`; if the API caps at 30, store a **rolling local daily archive** (new table `barracuda_egd_daily(egd_account_id, direction, day, allowed, blocked, quarantined, deferred, threats json)`, upsert on each sync). Also gives stable history if Barracuda trims |
| Hourly points for "today / last 24 h" | Range preset "24 h" | Optional; the reducer currently truncates to the day (`substr($time,0,10)`). Keep hourly buckets only for the last 48 h in a new `hourly` key. Defer to Phase 3 |
| `reason` dimension (3rd part of `action:threat:reason`) | "Why blocked" (e.g. spam score, RBL, attachment policy) is more useful than threat type | Keep a top-10 `reasons` map per direction (new key, tiny). Defer |
| Per-domain split | Domain filter like the EGD UI | Not in current stored shape; skip unless owner asks |
| Report widget time series | The "timeline" the owner misses | Widgets have no fixed schema. Add a **widget shape classifier** (PHP, section 8.3) that recognises date-keyed arrays; no new sync needed. Store the raw widget JSON as today |
| Backup job outcomes per day | Success/warning/failed timeline | Only if the ValueReport / other report widgets carry it. First step: log (staff-only debug view) the distinct widget names and shapes for 3-5 real clients to confirm what exists before designing backup visuals in detail |
| Backup protected / unprotected counts, storage used, last backup age | Backup tab KPIs | Same: classifier + name hints (`/protected|licen[cs]ed|storage|last backup/i`). Treat as best effort and degrade to the table |

---------------------------------------------------------------------------------------------------

## 7. Layouts per tab

Common frame: `x-ui.page-header`, existing tab nav (keep links; add `aria-current="page"` already present), then a **range bar** shared by all data tabs:

```
[ Last 7 d ][ 14 d ][ 30 d ]  (custom: drag on chart)      Inbound | Outbound     Updated 2 h ago  [Download CSV]
```
- Range and direction are segmented controls (`role="group"`, buttons with `aria-pressed`), progressive: they stay real `<a href="?range=…&dir=…">` links, JS intercepts and updates client-side (history.replaceState keeps the URL shareable). No-JS still works via reload.
- Deltas always say what they compare to: "vs previous 14 days".

### 7.1 Overview

```
+-------------------------------------------------------------------------------------+
| KPI row (ui-stat-grid, 4 tiles)                                                      |
| [Products 6      ] [Needs attention 1 !] [Critical/high alerts 2] [Stopped mail 3.1%]|
| [ ####..  donut? ] [ link -> Products  ] [ sparkline 30d        ] [ sparkline 14d   ]|
+------------------------------------+------------------------------------------------+
| Health summary (card)              | Alerts by severity (card)                       |
|  (o) donut: 5 Healthy / 1 Unhealthy|  Critical ||||||||  2                           |
|      centre: "5 of 6 healthy"      |  High     |||||     1   <- click filters table  |
|  legend rows are links to filter   |  Medium   ||        1                           |
+------------------------------------+------------------------------------------------+
| Products (table, status chips, state colour + icon, "last seen" column)             |
+-------------------------------------------------------------------------------------+
| Open alerts (existing table; severity bars above act as filter chips)               |
+-------------------------------------------------------------------------------------+
```
- Overview becomes the "what needs my attention" screen: tiles with non-zero severe state sort first and carry an icon (not only colour).
- Product state shown as `status-chip` (icon + text), counts in the donut centre.
- Tile 4 (email stopped %) and a link "View email security" appear only when the Email tab exists and `$show['stats']`.

### 7.2 Email security (centrepiece)

```
+-------------------------------------------------------------------------------------+
| Range bar                                                                            |
+-------------+-------------+-------------+-------------+--------------+---------------+
| Received    | Delivered   | Stopped     | Quarantined | Deferred     | Sent by you   |
| 12,430      | 12,040      | 3.1%        | 214         | 31           | 4,102         |
| +4.2% ^     | +4.0% ^     | -0.4pt v    | +12% ^      | -5% v        | +1.1% ^       |
| ~sparkline~ | ~sparkline~ | ~sparkline~ | ~sparkline~ | ~sparkline~  | ~sparkline~   |
+-------------+-------------+-------------+-------------+--------------+---------------+
| Mail volume                               [Stacked columns | Lines]  [x] Delivered   |
| 400 |      ||                                                    (legend = toggles)    |
|     |  |   ||   |                                                [ ] Blocked 214       |
| 200 |  || |||  ||||    |                                         [ ] Quarantined 120  |
|     | ||| |||| ||||| ||||                                        [ ] Deferred 31      |
|   0 +------------------------------ 1 Dec ........ 14 Dec        tooltip: crosshair   |
|     [ brush: drag to select a sub-range ]                                              |
|  > View as a table                                                                     |
+----------------------------------------------+--------------------------------------+
| Why mail was stopped (threat types)          | Outcome split (donut)                 |
|  Spam         ||||||||||||  1,204  62%  [~]   |   (o) Delivered 96.9%                 |
|  Phishing     |||||         410   21%  [~]   |       Blocked, Quarantined, Deferred  |
|  Malware      ||            90     5%  [~]   |                                       |
|  (~ = 14 d sparkline; row click filters chart)|                                       |
+----------------------------------------------+--------------------------------------+
| Outbound (when dir=Outbound the whole page switches; below: same layout, no threats |
| donut if outbound threats empty -> empty state "Nothing was stopped on outbound mail")|
+-------------------------------------------------------------------------------------+
| Report widgets from the Value report (only when source = egd and widgets exist):     |
| rendered by the widget components of section 7.4                                     |
+-------------------------------------------------------------------------------------+
| Protected domains: chips (first 12) + "and N more" expander                          |
+-------------------------------------------------------------------------------------+
```
Interaction model (all within one `data-dd-chart-group`):
- **Hover/focus on a day** shows a crosshair and one tooltip listing every visible series + total + % stopped for that day.
- **Legend toggles** show/hide a series; y axis rescales; state survives range change (kept in `sessionStorage` key `dd.bc.series`); at least one series must remain on.
- **Click a threat row or donut slice** filters the volume chart to that threat (uses `threat_daily`). A filter chip "Threat: Phishing x" appears above the chart; Esc/x clears. Delivered is hidden while a threat filter is active (threats exist only for blocked/quarantined).
- **Click a day** pins the tooltip and fills a "Day detail" strip under the chart (counts per action and top threats that day). Click again or Esc to unpin.
- **Brush** (pointer drag, or arrow keys with a "Select range" button for keyboard users) narrows the window; "Reset zoom" button appears. Brush range is clamped to the loaded days and recalculates the KPI tiles, ranking and donut.
- Mode switch **Stacked columns / Lines** (default columns for <= 30 days).

### 7.3 Cloud-to-cloud backup

Widgets are schema-less, so the layout is composed from what the classifier finds (section 8.3). Target arrangement:

```
+-------------------------------------------------------------------------------------+
| Backup health banner:  (OK) All 42 mailboxes protected        Last successful: 3 h ago|
|   status chip: Healthy | Needs attention | Not protected    (derived; see rules)      |
+-------------+-------------+-------------+-------------------------------------------+
| Protected   | Storage     | Last backup | Backup outcomes (donut or stacked bar):   |
| 42 / 45     | 1.2 TB      | 3 h ago     |  Success 92%  Warning 5%  Failed 3%       |
| bar 93%     | +3% ^       | (warn >24h) |                                           |
+-------------+-------------+-------------+-------------------------------------------+
| Backups over time (timeline widget -> same chart component, if a date-keyed series)  |
|  else: card "Timeline not available for this report" (see empty-state copy)          |
+-------------------------------------------------------------------------------------+
| Needs attention (table: only failed/not protected items, chips + inline bars)         |
| Everything else  > expandable summarised tables ("Show 25 more rows")                |
+-------------------------------------------------------------------------------------+
```
Banner rules (best effort, hidden if inputs are missing): Healthy = no failed items and last success < 24 h; Needs attention = any failed/warning or last success 24-72 h; Critical = last success > 72 h or protected < total. Thresholds are constants in a new `BackupHealth` PHP helper, tested.

### 7.4 Other reports (and every widget on the Email/Backup tabs)

Replace the flat table with a **widget card** chosen by shape (section 8.3):

```
+--------------------------- widget card (ui-card) ---------------------------------+
| Title (humanised)                         [chip: Last 30 days]   [table|chart] [i]|
|  ... body by shape ...                                                           |
|  footer: "Updated 2 h ago" · "Showing 8 of 25"  [Show all] [Download CSV]        |
+-------------------------------------------------------------------------------+
```
Shape to component mapping:

| Shape (detected) | Component | Example |
|---|---|---|
| One scalar or `{value, total}` | KPI tile (`dd-kpi`) with unit (%, GB, count) | "Protected users 42" |
| `{label: number}` or rows with label + one numeric | Ranked bar list (`dd-rank` upgraded: share %, value, tooltips) | top senders |
| Rows with label + 2-5 numerics that sum to a whole, or names like success/warning/failed | Stacked proportional bar or donut (<= 6 slices; rest grouped as "Other") | job outcomes |
| Rows with a date/ISO key + numerics | Line/area chart with sparkline in header (the missing timeline) | storage per day |
| Rows with a status-like column (`state`, `status`, `result`, `health`) | Status chips (icon + text) in the table; failed first | per-mailbox result |
| Anything else | **Summarised table**: sortable header, numeric right-aligned, inline bars for numeric columns, "Show all" expander, CSV download | fallback |

---------------------------------------------------------------------------------------------------

## 8. Components and CSS class inventory

All new CSS goes in `resources/css/app.css` next to the existing `.dd-emchart*` block (~line 3130), using existing tokens only. BEM, `dd-` prefix, no inline `style=` for colour (use `data-series="blocked"` + class so CSP and theming stay clean; width/height via CSS custom property `style="--w:62%"` is acceptable under current `style-src`).

| Component | Classes | Notes |
|---|---|---|
| Chart frame | `dd-chart`, `dd-chart__head`, `dd-chart__title`, `dd-chart__controls`, `dd-chart__plot`, `dd-chart__svg`, `dd-chart__empty`, `dd-chart__error`, `dd-chart__skeleton` | Replaces `.dd-emchart*` (keep old classes until Phase 2 removal) |
| Axes/grid | `dd-chart__grid`, `dd-chart__tick`, `dd-chart__axis-label` | `stroke: var(--dd-chart-grid)` |
| Series | `dd-chart__series[data-series]`, `dd-chart__bar`, `dd-chart__line`, `dd-chart__area`, `dd-chart__marker`, `dd-chart__crosshair`, `dd-chart__brush` | Colour via `[data-series="blocked"] { fill: var(--dd-chart-blocked) }` |
| Legend (toggles) | `dd-legend`, `dd-legend__item`, `dd-legend__swatch`, `dd-legend__value`, state `is-off` | Real `<button aria-pressed>`; swatch includes the pattern |
| Tooltip | `dd-tip`, `dd-tip__title`, `dd-tip__row`, `dd-tip__swatch`, `dd-tip__total` | One per chart, `role="status"` not used (see a11y); positioned in JS with `transform` |
| Range bar | `dd-rangebar` (supersedes `dd-emrange`), `dd-seg`, `dd-seg__btn[aria-pressed]` | |
| Filter chip | `dd-fchip`, `dd-fchip__x` | "Threat: Phishing x" |
| KPI tile | `dd-kpi`, `dd-kpi__label`, `dd-kpi__value`, `dd-kpi__delta`, `dd-kpi__spark`, modifiers `dd-kpi--warning`/`--danger`/`--good` | Extends `ui-stat`; implement as `x-ui.kpi` Blade component wrapping `ui-stat` classes + extras |
| Delta chip | `dd-delta`, `dd-delta--up`/`--down`/`--flat`, plus `dd-delta--good`/`--bad` | Direction (arrow icon) and meaning (good/bad) are separate: fewer blocked mails is not "bad". Text like "+4.2% vs prev 14 d" |
| Sparkline | `dd-spark`, `dd-spark__line`, `dd-spark__area`, `dd-spark__dot` | 80x24 viewBox, `aria-hidden`, value in tile text |
| Ranked bars | `dd-rank` (kept), add `dd-rank__share`, `dd-rank__spark`, `dd-rank--button` rows | Rows become `<button>` when filterable |
| Donut | `dd-donut`, `dd-donut__ring`, `dd-donut__slice[data-series]`, `dd-donut__centre`, `dd-donut__legend` | Max 6 slices + Other; centre text = headline value |
| Proportional bar | `dd-pbar`, `dd-pbar__seg[data-series]`, `dd-pbar__legend` | Server-rendered HTML/CSS (works without JS) |
| Status chip | `dd-status` + `dd-status--success/warning/danger/info/muted` (icon + text), reuse `--dd-status-*-bg/fg` | Wraps/extends `x-ui.badge`; add icon |
| Health banner | `dd-health`, `dd-health--ok/warn/bad`, `dd-health__icon`, `dd-health__text`, `dd-health__meta` | |
| Widget card | `dd-widget`, `dd-widget__head`, `dd-widget__body`, `dd-widget__foot`, `dd-widget__toggle` | Wraps `ui-card` |
| Summarised table | `dd-stable`, `dd-stable__bar` (inline bar cell), `dd-stable__more`, `th[aria-sort]` | Extends `x-ui.table` |
| Empty state | reuse `x-ui.empty-state`; add variants `dd-empty--good` (nothing to report), `--nodata`, `--unavailable` | Copy in section 10 |
| Skeleton | `dd-skel`, `dd-skel--tile`, `dd-skel--chart` | Respect `prefers-reduced-motion` |

Blade components to add (anonymous, in `resources/views/components/ui/`): `kpi`, `delta`, `sparkline-data` (renders `data-*` only), `status`, `health`, `widget`, `chart` (figure + table fallback + data island). Reuse `x-ui.stat`, `x-ui.card`, `x-ui.table`, `x-ui.empty-state`, `x-ui.badge`.

---------------------------------------------------------------------------------------------------

## 9. Chart specifications

### 9.1 Mail volume (email tab)

| Property | Spec |
|---|---|
| Type | Stacked columns (default) or lines; x = day, y = messages |
| Series | delivered (optional, off by default because it dwarfs the rest: ~97% of mail), blocked, quarantined, deferred. Single y axis: when delivered is switched on, rescale and show a note "delivered mail dominates; other series may look small" |
| x axis | ISO day, label `j M`; show first, last and every Nth label so labels never overlap (N from width); `<time datetime>` equivalents in the table |
| y axis | 4 intervals, tidy ticks (port `EmailChart::stacked` tick maths to JS: same `top` rule), thousands separators via `Intl.NumberFormat` using page locale |
| Colours | `--dd-chart-blocked/quarantined/deferred/allowed` + hatch/dot patterns |
| Tooltip | Title: "Tue 9 Dec". Rows: swatch, series, value, % of day's total. Footer: "Total 412, 3.1% stopped". Appears on pointer move over the column band (full-height hit area, not just the bar), and on keyboard focus |
| Interaction | Legend toggle, brush, click-to-pin, threat filter (section 7.2) |
| A11y | `<figure aria-labelledby>`; SVG `role="img"` with `aria-label` summarising ("Daily mail stopped, 14 days, peak 412 on 9 Dec"); each day band is a focusable `<g role="button" tabindex="-1">` inside a roving-tabindex group: Left/Right moves, Home/End, Enter pins, Esc unpins. Tooltip text is mirrored into a visually-hidden `aria-live="polite"` region **only on keyboard navigation** (not on every pointer move). `<details>` "View as a table" stays and is the canonical accessible representation (also used as the data source) |
| Empty | No days: `dd-empty--nodata` "No email statistics for this period yet". All zero: `dd-empty--good` "Nothing was blocked or quarantined in this period." (chart axis still drawn at zero) |
| Loading | Server renders the figure with `dd-skel--chart` placeholder only if data is fetched async (Phase 3); Phases 1-2 embed data in the page so there is no loading state, only "upgrading" with no layout shift (fixed height 14rem) |
| Error | JS init failure: keep server-rendered fallback (table + legend counts) and log to console; never blank the card. Async fetch failure (Phase 3): `dd-chart__error` with "Could not load. Retry" button (`data-dd-retry`) |
| Print/export | Print stylesheet: hide controls, show table; "Download CSV" generated from the same data island |

### 9.2 KPI sparkline + delta

- 80x24 SVG polyline (no axes), last point dotted, area fill at 12% opacity of the series colour. Colour: `--dd-text-soft` by default (neutral), series colour only for the stopped KPI.
- Delta = (current - previous) / previous; if previous = 0 show "new" (no infinity); if both 0 show "no change". Percent for counts, **percentage-point** (pt) change for rates.
- Delta meaning map (more blocked mail means more attacks, not worse protection) -> use **neutral** colouring for threat counts (arrow only, grey), green/red only for health metrics (backup success rate, protected %).
- Tile as a whole has an accessible text: "Quarantined 214, up 12 percent versus previous 14 days".

### 9.3 Threat ranking and donut

- Ranked bars: top 6 + "Other" row; value, share of stopped mail (%), 14-day sparkline from `threat_daily`; row is a `<button aria-pressed>` toggling the chart filter. Colour: `--dd-accent` for non-selected, `--dd-accent-strong` for selected, so the selection is not colour-only (also a left border + bold).
- Donut (outcome split on email; product health on Overview; backup outcomes): ring of <= 6 slices, 2px gap, centre shows the headline value + label, slice hover/focus highlights and shows the same tooltip component, legend beside it (rows are links/filters). Never a pie; never > 6 slices (group into Other); slices of < 2% get no direct label but remain in the legend.
- Both: tooltip content "Phishing: 410 messages (21% of stopped mail)".

### 9.4 Alerts by severity (Overview)

Horizontal proportional bars (not a donut), ordered Critical, High, Medium, Low, Info; colour from existing severity badge tokens plus icon; click sets the existing severity filter on `_alerts` (it already takes `filterUrl`/`filterQuery`, so it is just links in Phase 1).

### 9.5 Generic timeline widget

Same line/area chart component, one series per numeric column (max 4; extra columns in the table only), y auto-scaled from 0 unless all values are percentages (0-100 fixed). Tooltip rows show raw widget values with units inferred from column name (`%`, `GB`, `MB`, otherwise none).

---------------------------------------------------------------------------------------------------

## 10. Empty, loading, error and copy

| State | Where | Copy (British English, plain) | Visual |
|---|---|---|---|
| No stats source at all | Email tab | "Email statistics are not available for this account. Ask your support team if you expected them." (existing) | `dd-empty--unavailable` |
| Source exists, zero days | Email tab | "No email statistics for this period yet. Figures appear after the next update." | `dd-empty--nodata` |
| All-zero stopped | Charts | "Nothing was blocked or quarantined in this period." | `dd-empty--good`, check icon |
| Widget has no rows | Widget card | "No data for this period." + "Updated {time}" | muted, compact |
| Widget shape unknown | Widget card | Table fallback with note "Shown as a table because this report has no chart format." | |
| Timeline expected but missing | Backup tab | "Barracuda did not return daily figures for this report." | compact info chip, no empty frame |
| Stale data | Any | If `synced_at` > 36 h: chip "Data is {n} hours old" (warning) with last error for staff | `dd-status--warning` |
| Sync failed | Staff header | Existing `x-ui.alert` (keep) | |
| Chart JS failed | Any chart | Server table stays visible; small muted note "Interactive chart unavailable" (console error only) | |
| Async load error | Phase 3 only | "Could not load this chart. Retry" | button |

Humanise widget names: strip prefixes, Title Case, keep original in `title` attribute so staff can map back.

---------------------------------------------------------------------------------------------------

## 11. JS architecture

**One module**: `resources/js/dd-charts.js`, imported once from `resources/js/app.js` (`import './dd-charts.js'` next to the other `dd-*` imports; app.js is already the Vite entry in `vite.config.js`). If the module nears the budget, split into `dd-charts/` with dynamic `import()` for the donut/brush so Overview pays only for sparklines.

Hooks follow `dd-csp-bindings.js` conventions (data attributes, no inline handlers, scan at load + `MutationObserver`):

```html
<figure class="dd-chart" data-dd-chart="stacked" data-dd-group="email"
        data-dd-series='["blocked","quarantined","deferred"]' data-dd-unit="messages">
  <script type="application/json" data-dd-chart-data nonce="...">{...}</script>
  <!-- server-rendered fallback: legend counts + <details> table -->
</figure>
<button class="dd-legend__item" data-dd-toggle="blocked" aria-pressed="true">
<a class="dd-seg__btn" href="?range=14" data-dd-range="14">
<button class="dd-rank__row" data-dd-filter="threat:phishing" aria-pressed="false">
<span class="dd-spark" data-dd-spark="[3,5,2,...]"></span>
```
Notes:
- **Data island**: `<script type="application/json">` is not executed, so CSP does not block it and it needs no nonce; prefer it over `data-*` JSON for anything > ~1 KB. Small things (sparklines) use `data-dd-spark`. Always emit with `@json(..., JSON_HEX_TAG|JSON_HEX_AMP)` (Blade `@json` already escapes safely in attributes; check island usage) to prevent `</script>` breakout. Values are numbers and server-built labels only.
- **Events**: delegated listeners on `document` for `click`, `keydown`, `pointermove`; no `window.fnName` globals; no `data-click` for chart logic (that mechanism is for window functions). Charts register as `{type: init(el, data)}` in a `registry`; `init` returns `{update, destroy}`.
- **Group state** (`data-dd-group`): a small store `{range, dir, series Set, filter, pinnedDay}` per group, emitting a `dd:chart-state` CustomEvent so KPI tiles, ranking and donut re-render from the same data without refetching. Pure functions `windowDays(data, from, to)`, `delta(cur, prev)`, `niceTicks(max)` live in the module and have unit tests (Vitest or plain node `--test`, since there is no JS test setup yet; see risks).
- **Rendering**: build SVG with `document.createElementNS`, set attributes/classes only (never `innerHTML` with data; use `textContent`). Colours come from CSS (`[data-series]`), so no JS reads of theme and dark-mode toggle needs no re-render.
- **Tooltip**: single absolutely-positioned `div.dd-tip` appended to the figure, `pointer-events:none`, clamped to the plot; `aria-hidden` (data is available through the table and keyboard live region).
- **Resize**: `ResizeObserver` on the plot, redraw on width change (debounced via `requestAnimationFrame`). Bars are `preserveAspectRatio="none"`-free: compute in px.
- **Reduced motion**: no transitions when `prefers-reduced-motion: reduce`; otherwise 150 ms opacity/transform only.
- **Persistence**: `sessionStorage` for series toggles; URL (`history.replaceState`) for range, direction and filter so links are shareable and the server-rendered state matches on reload (server reads `range`, `dir`, `threat`; add `threat` to `EmailChart` validation, allow-list only).
- **Server side**: add `EmailChart::payload($egd, $days, $dir)` returning the JSON island (days, per-action series, per-threat daily, previous-period totals, labels); reuse `window()`, `ticks`. The Blade stays the source of the fallback markup. `BarracudaWidgets::classify($widget)` returns `{shape, ...normalised data}`, tested with fixtures of real widget JSON.
- **CSP**: no new directives needed. Verify with the response header in `SecurityHeaders` (`script-src 'self' 'nonce-…'`, `script-src-attr 'none'`, `connect-src 'self'`). If Phase 3 adds a JSON endpoint it is same-origin so `connect-src 'self'` covers it.

---------------------------------------------------------------------------------------------------

## 12. Accessibility checklist (applies to every chart)

- Information not by colour alone: pattern + marker + legend values + table.
- Contrast: series strokes/fills >= 3:1 against surface in light and dark; text >= 4.5:1 (use `--dd-text`, `--dd-text-soft`).
- Keyboard: every interactive element reachable (legend buttons, range buttons, rank rows, chart via arrow keys); visible focus uses existing `--dd-focus` (`.dd-tabs__tab:focus-visible` pattern).
- Pointer targets >= 24x24 CSS px (WCAG 2.2 2.5.8); columns use full-height hit areas.
- Screen readers: figure with caption, summary `aria-label`, table equivalent, no chatty live regions.
- Zoom/reflow: usable at 320 px width; legend wraps; KPI grid collapses to 2 then 1 column; the chart scrolls horizontally only above 60 days.
- Motion: respects `prefers-reduced-motion`; no auto-updating.
- Touch: tap shows pinned tooltip; no hover-only features; brush is optional (the range presets are the primary control).
- Dark mode: only tokens, tested via `html.dark` toggle.

---------------------------------------------------------------------------------------------------

## 13. Phased implementation

| Phase | Deliverable | Size | Exit criteria |
|---|---|---|---|
| 0: Discovery (0.5 d) | Staff-only debug dump of distinct widget `name` + shape for several real accounts (logs/tinker, nothing committed to prod UI); decide whether EGD can return > 30 days | S | Widget shape table in this brief confirmed or amended; decision on `barracuda_egd_daily` archive |
| 1: Foundations (2-3 d) | Chart tokens, `dd-chart`/`dd-legend`/`dd-tip`/`dd-kpi`/`dd-delta`/`dd-status`/`dd-pbar` CSS; `x-ui.kpi`, `x-ui.status`, `x-ui.widget`; `dd-charts.js` with sparkline + stacked columns + tooltip + legend toggle; email tab upgraded (KPI row with deltas/sparklines, interactive volume chart, enhanced rank list). Range stays link-based. | M | Works with JS off; CSP clean; JS <= 8 KB gzip; keyboard + dark mode checked |
| 2: Widgets (3 d) | `BarracudaWidgets::classify` + components (KPI, rank, pbar/donut, timeline, status chips, summarised table) replacing `_widgets.blade.php`; Overview health donut + severity bars; backup banner (`BackupHealth`) | M-L | Every widget on the Other and Backup tabs shows a shape-appropriate view with a "table" toggle; fixtures tested |
| 3: Interactivity+ (2-3 d) | Click-to-filter (threat), brush/zoom, pin day, client-side range/direction switch with URL sync, CSV download, outbound view; optional `barracuda_egd_daily` archive and 60-90 day ranges | M | Group state sync tested; deltas available for 30 d; sync job remains idempotent |
| 4: Polish (1 d) | Skeleton/async variant only if archive makes payloads large; print stylesheet; empty-state copy review; remove old `.dd-emchart*`/`.dd-emrange*` | S | Visual regression screenshots light/dark/mobile; a11y pass (axe + manual keyboard) |

Each phase is shippable on its own and behind no flag (progressive enhancement); Phases 1 and 2 are independent and can run in parallel after tokens land.

Testing: PHP unit tests for `EmailChart::payload`, `BarracudaWidgets::classify`, `BackupHealth`, delta maths (edge cases: zero previous, single day, `count` < 2N, missing `threat_daily`); Blade snapshot of the no-JS fallback; JS unit tests for `niceTicks`, `windowDays`, `delta` (add Vitest as a devDependency or run with `node --test` on pure functions to avoid new deps); manual: Chrome/Firefox/Safari, light/dark, 320 px, keyboard only, NVDA/VoiceOver smoke test.

---------------------------------------------------------------------------------------------------

## 14. Risks and open questions

| Risk | Impact | Mitigation |
|---|---|---|
| Report widgets have no documented schema; classifier guesses wrong | Misleading visuals (worst case: wrong chart for a table) | Conservative detection (require clear signals), always offer "table" toggle, fixtures from real data, fall back to table; Phase 0 discovery |
| EGD history limited to the synced window | Deltas unavailable for the 30-day view | Local daily archive (Phase 3) or hide delta and show "n/a (not enough history)" |
| Reduced stats drop `reason` and hourly data | "Why" and "last 24 h" views limited | Optional reducer extension; out of scope until requested |
| Custom chart code grows | Maintenance cost | Size budget (12 KB gzip), pure-function unit tests, decision rule to adopt uPlot lazily if zoom on large data is needed |
| Colour palette not truly colour-blind safe once patterns are added | Accessibility defect | Simulate (protan/deutan/tritan), patterns on, validate contrast in both themes before merge |
| Inline JSON islands and XSS | Script injection via labels | Numbers + allow-listed keys only, `JSON_HEX_*` flags, `textContent` only in JS, no `innerHTML` |
| CSP regressions | Broken charts under enforce mode | No libraries that inject scripts/eval; check `csp_enforce` on staging; one nonce'd script only if absolutely needed (none planned) |
| Client vs staff data exposure | Staff-only fields leak | Same partials, gated by existing `$show[...]`/`@can`; CSV and raw data downloads staff-only unless owner decides otherwise; do not put account IDs or errors into data islands |
| Performance of many widgets | Slow page with > 20 widgets | Sparklines are tiny; charts init lazily with `IntersectionObserver` below the fold; cap rows at `BarracudaWidgets::MAX_ROWS` for table, higher for charts |
| Double counting / sampling | Wrong totals | Keep `EgdStatistics` rule (only `_total` reason); delta/windows computed from `daily`, never from `threats` mix |
| Inline billing `<script @nonce>` in `show.blade.php` | Inconsistent with the new module approach | Out of scope; optionally move to `resources/js/dd-barracuda-billing.js` in Phase 4 |
| Time zones | A "day" bucket is UTC (`substr($time,0,10)`) so a day may not match the viewer's day | Label "UTC" in axis title/tooltip; or note in help text |

Open questions for the owner:
1. Should clients see **outbound** statistics and "delivered" mail, or only inbound stopped mail as today?
2. Is a 60/90-day history wanted (needs the archive table)?
3. CSV export for clients, or staff only?
4. May we add "Download PDF"/print for a monthly client report (print stylesheet is cheap; PDF is not)?
5. Backup tab: which figures matter most (protected count, last success, failures)? Phase 0 will show what the API actually returns.

---------------------------------------------------------------------------------------------------

## 15. Sources

- [Barracuda EGD documentation](https://documentation.campus.barracuda.com/wiki/spaces/EGD/pages/2850908) and [Statistics response values](https://documentation.campus.barracuda.com/wiki/spaces/EGD/pages/2851474/Inbound+and+Outbound+Statistics+Response+Values)
- [Veeam ONE: VBR dashboard](https://helpcenter.veeam.com/docs/one/userguide/vbr_dashboard.html)
- [Acronis Cyber Backup 12.5 dashboard](https://acronis.com/en-us/support/documentation/AcronisCyberBackup_12.5/dashboard.html)
- [TanStack charts library comparison](https://tanstack.com/charts/latest/docs/comparison) (bundle size figures; not independently re-measured)
- Proofpoint Essentials, Mimecast, Stripe, Vercel and Linear patterns: general product knowledge, not verified live in this review.
