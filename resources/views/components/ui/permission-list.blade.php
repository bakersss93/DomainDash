@props(['heading', 'type' => 'Delegated', 'items' => [], 'note' => null, 'noteWhen' => null, 'noteHidden' => false, 'api' => 'Microsoft Graph'])

{{--
  <x-ui.permission-list heading="Required Microsoft Graph API permissions" type="Delegated" :items="['openid', 'profile']"
      note="When using the Contracts source also add: Directory.Read.All" />
  A compact list of permission names (heading, one name per line, optional muted note) with a "Copy all" text button
  and a small per-name copy icon shown on hover or keyboard focus. Names stay selectable text, no input boxes.
  $noteWhen (space-separated values) + $noteHidden are used by the Connection tab to show the note per source.
--}}
@php $listId = 'perm-'.\Illuminate\Support\Str::slug($heading).'-'.substr(md5(implode('|', $items)), 0, 6); @endphp
<div class="dd-perms" id="{{ $listId }}">
    <div class="dd-perms__head">
        <span class="dd-perms__heading" id="{{ $listId }}-h">{{ $heading }} ({{ $type }})</span>
        @if (count($items) > 1)
            <button type="button" class="dd-perms__all" data-perm-all="{{ $listId }}" aria-label="Copy all {{ count($items) }} permission names">Copy all</button>
        @endif
    </div>
    <ul class="dd-perms__list" aria-labelledby="{{ $listId }}-h">
        @foreach ($items as $name)
            <li>
                <code class="dd-perms__name" data-perm-name>{{ $name }}</code>
                <button type="button" class="dd-perms__copy" data-perm-one="{{ $name }}" aria-label="Copy {{ $name }}" title="Copy {{ $name }}">
                    <svg viewBox="0 0 20 20" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><rect x="7" y="7" width="9" height="9" rx="1.5"/><path d="M13 7V5.5A1.5 1.5 0 0 0 11.5 4h-6A1.5 1.5 0 0 0 4 5.5v6A1.5 1.5 0 0 0 5.5 13H7"/></svg>
                </button>
            </li>
        @endforeach
    </ul>
    @if ($note)
        <p class="dd-perms__note"
           @if ($noteWhen) data-partner-sources="{{ $noteWhen }}" @if ($noteHidden) hidden @endif @endif>{{ $note }}</p>
    @endif
</div>

@once
    <style>
        .dd-perms { font-size: var(--dd-text-sm); }
        .dd-perms__head { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: .25rem .75rem; }
        .dd-perms__heading { font-size: var(--dd-text-xs); font-weight: 600; color: var(--dd-text-soft); }
        .dd-perms__all, .dd-perms__copy { background: none; border: 0; padding: 0; font: inherit; color: var(--dd-accent-text); cursor: pointer; }
        .dd-perms__all { font-size: var(--dd-text-xs); text-decoration: underline; text-underline-offset: 2px; }
        .dd-perms__all:hover { text-decoration-thickness: 2px; }
        .dd-perms__list { list-style: none; margin: .375rem 0 0; padding: 0; display: grid; gap: .125rem; }
        .dd-perms__list li { display: flex; align-items: center; gap: .5rem; line-height: 1.6; min-width: 0; }
        .dd-perms__name { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: var(--dd-text-sm); color: var(--dd-text); background: none; padding: 0; overflow-wrap: anywhere; user-select: all; }
        .dd-perms__copy { display: inline-flex; align-items: center; justify-content: center; min-width: 1.5rem; min-height: 1.5rem; border-radius: 4px; color: var(--dd-text-soft); opacity: 0; transition: opacity .12s; }
        .dd-perms__list li:hover .dd-perms__copy, .dd-perms__copy:focus-visible { opacity: 1; }
        .dd-perms__copy:hover { color: var(--dd-accent-text); }
        .dd-perms__copy:focus-visible, .dd-perms__all:focus-visible { outline: 2px solid var(--dd-accent-text); outline-offset: 2px; }
        .dd-perms__copy.is-done { opacity: 1; color: var(--dd-success, var(--dd-accent-text)); }
        .dd-perms__note { margin: .5rem 0 0; font-size: var(--dd-text-xs); color: var(--dd-text-soft); }
        @media (hover: none) { .dd-perms__copy { opacity: .7; } }
    </style>
    <p class="sr-only" role="status" aria-live="polite" id="dd-perms-status"></p>
    <script @nonce>
        (function () {
            function copy(text, done) {
                var fallback = function () {
                    var t = document.createElement('textarea'); t.value = text; t.setAttribute('readonly', ''); t.style.position = 'fixed'; t.style.opacity = '0';
                    document.body.appendChild(t); t.select(); var ok = false;
                    try { ok = document.execCommand('copy'); } catch (e) {}
                    document.body.removeChild(t); done(ok);
                };
                if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(text).then(function () { done(true); }, fallback); } else { fallback(); }
            }
            document.addEventListener('click', function (e) {
                var one = e.target.closest ? e.target.closest('[data-perm-one]') : null;
                var all = e.target.closest ? e.target.closest('[data-perm-all]') : null;
                if (!one && !all) { return; }
                var status = document.getElementById('dd-perms-status');
                var text = one ? one.getAttribute('data-perm-one') : Array.prototype.map.call(document.getElementById(all.getAttribute('data-perm-all')).querySelectorAll('[data-perm-name]'), function (n) { return n.textContent.trim(); }).join('\n');
                var btn = one || all;
                copy(text, function (ok) {
                    if (status) { status.textContent = ok ? (one ? 'Copied ' + text : 'Copied all permission names.') : 'Copy failed: select the text and press Ctrl+C.'; }
                    if (all) { var l = all.getAttribute('data-label') || all.textContent; all.setAttribute('data-label', l); all.textContent = ok ? 'Copied' : 'Press Ctrl+C'; setTimeout(function () { all.textContent = l; }, 2000); }
                    else { btn.classList.add('is-done'); setTimeout(function () { btn.classList.remove('is-done'); }, 1500); }
                });
            });
        })();
    </script>
@endonce
