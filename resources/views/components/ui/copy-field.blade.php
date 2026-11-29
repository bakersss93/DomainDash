@props(['id', 'label', 'value', 'hint' => null, 'mono' => true])

{{--
  <x-ui.copy-field id="x" label="Redirect URI" :value="$uri" hint="..." />
  A read-only value with a Copy button (clipboard API, with a select-and-Ctrl+C fallback). The script and styles are
  emitted once per page, however many fields there are. Used by the Entra set-up cards (SSO, Microsoft Partner).
--}}
<div class="ui-field">
    <label class="ui-label" for="{{ $id }}">{{ $label }}</label>
    <div class="dd-copy">
        <input class="ui-input" id="{{ $id }}" type="text" readonly value="{{ $value }}" onclick="this.select()" @if ($hint) aria-describedby="{{ $id }}-help" @endif>
        <button type="button" class="ui-btn ui-btn--secondary" data-copy-for="{{ $id }}" aria-label="Copy {{ $label }}">Copy</button>
    </div>
    @if ($hint)
        <p class="ui-help" id="{{ $id }}-help">{{ $hint }}</p>
    @endif
</div>

@once
    <style>
        .dd-copy { display: flex; gap: .5rem; align-items: stretch; }
        .dd-copy input { flex: 1 1 auto; min-width: 0; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: var(--dd-text-sm); }
        .dd-copy .ui-btn { flex: 0 0 auto; min-width: 5.5rem; justify-content: center; }
        @media (max-width: 560px) {
            .dd-copy { flex-direction: column; }
            .dd-copy .ui-btn { width: 100%; }
        }
    </style>
    <p class="sr-only" role="status" aria-live="polite" id="dd-copy-status"></p>
    <script>
        (function () {
            function fallbackCopy(input) {
                input.focus(); input.select(); input.setSelectionRange(0, input.value.length);
                try { return document.execCommand('copy'); } catch (e) { return false; }
            }
            document.addEventListener('click', function (e) {
                var btn = e.target.closest ? e.target.closest('[data-copy-for]') : null;
                if (!btn) { return; }
                var input = document.getElementById(btn.getAttribute('data-copy-for'));
                if (!input) { return; }
                var label = btn.getAttribute('data-label') || btn.textContent;
                btn.setAttribute('data-label', label);
                var status = document.getElementById('dd-copy-status');
                var done = function (ok) {
                    btn.textContent = ok ? 'Copied' : 'Press Ctrl+C';
                    if (status) { status.textContent = ok ? 'Copied to the clipboard.' : 'Copy failed: the value is selected, press Ctrl+C.'; }
                    setTimeout(function () { btn.textContent = label; }, 2000);
                };
                if (navigator.clipboard && window.isSecureContext) {
                    navigator.clipboard.writeText(input.value).then(function () { done(true); }, function () { done(fallbackCopy(input)); });
                } else {
                    done(fallbackCopy(input));
                }
            });
        })();
    </script>
@endonce
