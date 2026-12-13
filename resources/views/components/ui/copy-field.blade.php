@props(['id', 'label', 'value', 'hint' => null, 'mono' => true])

{{--
  <x-ui.copy-field id="x" label="Redirect URI" :value="$uri" hint="..." />
  A long value to paste somewhere else: muted label, the value as plain selectable text and a small inline Copy button
  (clipboard API, with a fallback). Script and styles are emitted once per page. Permission names use
  <x-ui.permission-list> instead.
--}}
<div class="ui-field dd-cf">
    <span class="dd-cf__label" id="{{ $id }}-label">{{ $label }}</span>
    <div class="dd-cf__row">
        <code class="dd-cf__value" id="{{ $id }}" role="textbox" aria-readonly="true" aria-labelledby="{{ $id }}-label" @if ($hint) aria-describedby="{{ $id }}-help" @endif>{{ $value }}</code>
        <button type="button" class="dd-cf__btn" data-copy-for="{{ $id }}" aria-label="Copy {{ $label }}">Copy</button>
    </div>
    @if ($hint)
        <p class="ui-help" id="{{ $id }}-help" style="margin:.25rem 0 0;">{{ $hint }}</p>
    @endif
</div>

@once
    <style>
        .dd-cf__label { display: block; font-size: var(--dd-text-xs); font-weight: 600; color: var(--dd-text-soft); margin-bottom: .125rem; }
        .dd-cf__row { display: flex; gap: .625rem; align-items: baseline; }
        .dd-cf__value { flex: 1 1 auto; min-width: 0; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: var(--dd-text-sm); line-height: 1.6; color: var(--dd-text); background: none; padding: 0; overflow-wrap: anywhere; user-select: all; }
        .dd-cf__btn { flex: 0 0 auto; background: none; border: 0; padding: .125rem .25rem; font: inherit; font-size: var(--dd-text-xs); font-weight: 600; color: var(--dd-accent-text); text-decoration: underline; text-underline-offset: 2px; cursor: pointer; border-radius: 4px; }
        .dd-cf__btn:focus-visible { outline: 2px solid var(--dd-accent-text); outline-offset: 2px; }
    </style>
    <p class="sr-only" role="status" aria-live="polite" id="dd-copy-status"></p>
    <script @nonce>
        (function () {
            function selectNode(node) {
                var r = document.createRange(); r.selectNodeContents(node);
                var s = window.getSelection(); s.removeAllRanges(); s.addRange(r);
                try { return document.execCommand('copy'); } catch (e) { return false; }
            }
            document.addEventListener('click', function (e) {
                var btn = e.target.closest ? e.target.closest('[data-copy-for]') : null;
                if (!btn) { return; }
                var node = document.getElementById(btn.getAttribute('data-copy-for'));
                if (!node) { return; }
                var text = node.textContent.trim();
                var label = btn.getAttribute('data-label') || btn.textContent;
                btn.setAttribute('data-label', label);
                var status = document.getElementById('dd-copy-status');
                var done = function (ok) {
                    btn.textContent = ok ? 'Copied' : 'Press Ctrl+C';
                    if (status) { status.textContent = ok ? 'Copied to the clipboard.' : 'Copy failed: the value is selected, press Ctrl+C.'; }
                    setTimeout(function () { btn.textContent = label; }, 2000);
                };
                if (navigator.clipboard && window.isSecureContext) {
                    navigator.clipboard.writeText(text).then(function () { done(true); }, function () { done(selectNode(node)); });
                } else {
                    done(selectNode(node));
                }
            });
        })();
    </script>
@endonce
