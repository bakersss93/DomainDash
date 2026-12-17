{{--
  Idle warning: two minutes before the session would end, offer "Stay signed in" (the only thing that counts as activity).
  The countdown is re-checked against the server first (GET session.status is a background route, so asking never extends
  the session), because other tabs and requests may have kept the session alive meanwhile.
--}}
@php
    $sessionLimits = request()->attributes->get('session_limits');
    $sessionState = $sessionLimits ? \App\Services\Auth\SessionPolicy::remaining(request()->session(), $sessionLimits) : null;
@endphp
@if ($sessionState)
    <div id="ddIdleWarning" class="dd-idle-warning" role="alertdialog" aria-labelledby="ddIdleWarningTitle" aria-describedby="ddIdleWarningText" hidden
         data-status-url="{{ route('session.status') }}" data-keep-url="{{ route('session.keep-alive') }}" data-login-url="{{ route('login') }}"
         data-remaining="{{ $sessionState['remaining'] }}" data-reason="{{ $sessionState['reason'] }}" data-warn="{{ \App\Services\Auth\SessionPolicy::WARN_SECONDS }}">
        <p class="dd-idle-warning__title" id="ddIdleWarningTitle">You'll be signed out soon</p>
        <p class="dd-idle-warning__text" id="ddIdleWarningText"></p>
        <div class="dd-idle-warning__actions">
            <button type="button" class="ui-btn ui-btn--primary" id="ddIdleStay">Stay signed in</button>
            <button type="button" class="ui-btn ui-btn--secondary" id="ddIdleDismiss">Dismiss</button>
        </div>
    </div>
    <script @nonce>
        (function () {
            const box = document.getElementById('ddIdleWarning');
            if (!box || !window.fetch) return;
            const warn = parseInt(box.dataset.warn, 10) || 120;
            const text = document.getElementById('ddIdleWarningText');
            const stay = document.getElementById('ddIdleStay');
            const dismiss = document.getElementById('ddIdleDismiss');
            const csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
            let deadline = Date.now() + parseInt(box.dataset.remaining, 10) * 1000;
            let reason = box.dataset.reason;
            let timer = null, tick = null, shown = false, dismissed = false;

            const left = () => Math.max(0, Math.round((deadline - Date.now()) / 1000));
            const fmt = (s) => Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');

            function apply(state) {
                if (!state || typeof state.remaining !== 'number') return;
                deadline = Date.now() + state.remaining * 1000;
                reason = state.reason;
            }
            function hide() { shown = false; box.hidden = true; clearInterval(tick); }
            function render() {
                const s = left();
                if (s <= 0) { window.location.href = box.dataset.loginUrl; return; }
                text.textContent = reason === 'max'
                    ? 'Your session reaches its maximum length in ' + fmt(s) + '. Save your work, then sign in again.'
                    : 'You have been inactive. You will be signed out in ' + fmt(s) + '.';
                stay.hidden = reason === 'max';
            }
            function show() {
                if (shown) return;
                shown = true; box.hidden = false; render();
                tick = setInterval(render, 1000);
                if (!stay.hidden) stay.focus();
            }
            function schedule() {
                clearTimeout(timer);
                const wait = Math.max(5, left() - warn) * 1000;
                timer = setTimeout(check, left() <= warn ? 0 : wait);
            }
            function check() {
                fetch(box.dataset.statusUrl, { credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
                    .then(function (r) {
                        if (r.status === 401 || r.status === 419) { window.location.href = box.dataset.loginUrl; return null; }
                        return r.ok ? r.json() : null;
                    })
                    .catch(function () { return null; })
                    .then(function (state) {
                        apply(state);
                        if (left() <= 0) { window.location.href = box.dataset.loginUrl; return; }
                        if (left() <= warn) { if (!dismissed) show(); } else { hide(); dismissed = false; }
                        const delay = left() <= warn ? (dismissed ? left() + 1 : 15) : left() - warn;
                        timer = setTimeout(check, Math.max(5, delay) * 1000);
                    });
            }
            stay.addEventListener('click', function () {
                stay.disabled = true;
                fetch(box.dataset.keepUrl, { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' } })
                    .then(function (r) { if (r.status === 401 || r.status === 419) { window.location.href = box.dataset.loginUrl; return null; } return r.ok ? r.json() : null; })
                    .catch(function () { return null; })
                    .then(function (state) { stay.disabled = false; apply(state); dismissed = false; hide(); clearTimeout(timer); schedule(); });
            });
            dismiss.addEventListener('click', function () { dismissed = true; hide(); });
            schedule();
        })();
    </script>
@endif
