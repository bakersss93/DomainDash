@php
    $b = $settings['branding'] ?? [];
    $palette = [
        'Light mode' => ['primary' => ['Primary', '#26272c'], 'accent' => ['Accent', '#2f7d4b'], 'bg' => ['Background', '#f5f6f8'], 'text' => ['Text', '#1b1d22'], 'button_text' => ['Button text', '#ffffff']],
        'Dark mode' => ['primary_dark' => ['Primary', '#0b1220'], 'accent_dark' => ['Accent', '#86b57a'], 'bg_dark' => ['Background', '#0f172a'], 'text_dark' => ['Text', '#e2e8f0'], 'button_text_dark' => ['Button text', '#0f1a0f']],
    ];
@endphp
<x-settings.form-card area="branding" tab="branding" title="Colours and logo" description="Applied across the dashboard and client-facing pages." save="Save branding" :multipart="true">
    <div class="dd-set-field" style="margin-bottom:1rem;">
        <label for="branding-company_name" class="dd-set-label">Company name</label>
        <input id="branding-company_name" type="text" name="branding[company_name]" maxlength="100" value="{{ old('branding.company_name', $b['company_name'] ?? '') }}" placeholder="{{ config('app.name') }}" class="ui-input">
        <small class="dd-set-help">Shown on the login page ("Log in to ...") and in Help articles. Leave blank to use the application name.</small>
        @error('branding.company_name')<p class="ui-error" role="alert">{{ $message }}</p>@enderror
    </div>

    <div class="dd-set-split">
        @foreach ($palette as $mode => $colours)
            <fieldset class="dd-set-colours">
                <legend class="dd-set-label">{{ $mode }}</legend>
                @foreach ($colours as $key => [$label, $default])
                    <label class="dd-set-colour" for="branding-{{ $key }}">
                        <input id="branding-{{ $key }}" type="color" name="branding[{{ $key }}]" value="{{ old('branding.' . $key, $b[$key] ?? $default) }}">
                        <span>{{ $label }}</span>
                    </label>
                @endforeach
            </fieldset>
        @endforeach
    </div>

    @php
        $loginBg = old('branding.login_bg', $b['login_bg'] ?? '');
        $loginBg2 = old('branding.login_bg2', $b['login_bg2'] ?? '');
    @endphp
    <fieldset class="dd-set-colours dd-login-bg" style="margin-top:1rem;" data-login-bg>
        <legend class="dd-set-label">Login page background</legend>
        <p class="dd-set-help" style="margin-top:0;">Used by the login and password pages only, whatever the viewer's light or dark preference. The sign-in card stays light; the logo caption switches between light and dark text to stay readable. Leave blank to keep the default look. Use a colour that suits your logo (a light logo needs a dark background).</p>
        <div class="dd-login-bg__fields">
            @foreach (['login_bg' => ['Background colour', $loginBg, '#1f2937'], 'login_bg2' => ['Second colour (optional, for a gradient)', $loginBg2, '#374151']] as $key => [$label, $value, $fallback])
                <div class="dd-set-field">
                    <label for="branding-{{ $key }}" class="dd-set-label">{{ $label }}</label>
                    <div class="dd-login-bg__row">
                        <input type="color" id="branding-{{ $key }}-picker" value="{{ preg_match('/^#[0-9a-fA-F]{6}$/', (string) $value) ? $value : $fallback }}" aria-label="{{ $label }} picker" data-picker="{{ $key }}">
                        <input id="branding-{{ $key }}" type="text" name="branding[{{ $key }}]" value="{{ $value }}" maxlength="7" placeholder="#rrggbb" pattern="#[0-9a-fA-F]{6}" class="ui-input" autocomplete="off" spellcheck="false" data-text="{{ $key }}">
                        <button type="button" class="ui-btn ui-btn--ghost ui-btn--sm" data-clear="{{ $key }}">Clear</button>
                    </div>
                    @error('branding.'.$key)<p class="ui-error" role="alert">{{ $message }}</p>@enderror
                </div>
            @endforeach
        </div>
        <div class="dd-login-bg__preview" data-preview aria-live="polite">
            <span class="dd-login-bg__caption" data-preview-caption>{{ \App\Support\Branding::companyName() }}</span>
            <span class="dd-login-bg__card">Sign-in card</span>
            <span class="dd-login-bg__note" data-preview-note></span>
        </div>
    </fieldset>
    <script @nonce>
    (function () {
        var root = document.currentScript.previousElementSibling; if (!root) return;
        var preview = root.querySelector('[data-preview]'), cap = root.querySelector('[data-preview-caption]'), note = root.querySelector('[data-preview-note]');
        var re = /^#[0-9a-fA-F]{6}$/;
        function lum(h) { var c = [1, 3, 5].map(function (i) { var v = parseInt(h.substr(i, 2), 16) / 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); }); return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2]; }
        function cr(a, b) { var x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); }
        function val(k) { var v = root.querySelector('[data-text="' + k + '"]').value.trim(); return re.test(v) ? v : ''; }
        function paint() {
            var a = val('login_bg'), b = val('login_bg2');
            if (!a) { preview.style.background = ''; cap.style.color = ''; note.textContent = 'Default look (no custom background).'; return; }
            var cols = b ? [a, b] : [a];
            var worst = function (t) { return Math.min.apply(null, cols.map(function (c) { return cr(t, c); })); };
            var light = worst('#ffffff') >= worst('#111827'), t = light ? '#ffffff' : '#111827';
            preview.style.backgroundColor = a; preview.style.backgroundImage = b ? 'linear-gradient(160deg,' + a + ',' + b + ')' : 'none';
            cap.style.color = t; note.style.color = t;
            note.textContent = (light ? 'Light' : 'Dark') + ' caption text, contrast ' + worst(t).toFixed(1) + ':1';
        }
        root.addEventListener('input', function (e) {
            var t = e.target;
            if (t.dataset.picker) { root.querySelector('[data-text="' + t.dataset.picker + '"]').value = t.value; }
            if (t.dataset.text && re.test(t.value.trim())) { root.querySelector('[data-picker="' + t.dataset.text + '"]').value = t.value.trim(); }
            paint();
        });
        root.addEventListener('click', function (e) { var k = e.target.dataset && e.target.dataset.clear; if (k) { root.querySelector('[data-text="' + k + '"]').value = ''; paint(); } });
        paint();
    })();
    </script>

    <div class="dd-set-field" style="margin-top:1rem;">
        <label for="branding_logo" class="dd-set-label">Logo</label>
        @if (!empty($b['logo']))
            <img src="{{ Storage::url($b['logo']) }}" alt="Current logo" class="dd-set-logo">
        @endif
        <input id="branding_logo" type="file" name="branding_logo" accept="image/png,image/jpeg,image/svg+xml" class="ui-input">
        <small class="dd-set-help">PNG preferred, about 200px wide; height scales. Up to 2 MB.</small>
        @error('branding_logo')<p class="ui-error" role="alert">{{ $message }}</p>@enderror
    </div>
</x-settings.form-card>
