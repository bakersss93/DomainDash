{{--
    Account type (Staff | Client) and the role list that goes with it. Server-rendered for the current type; the small script
    below only swaps what is shown when the radio changes. The server enforces every rule again (UsersController::assertTypeRules).
    Expects: $accountType, $staffRoles, $clientRoles, $selectedRole; optional $editing (the user being edited).
--}}
@php($editing = $editing ?? null)
@php($type = old('account_type', $accountType))
<fieldset class="dd-account-field dd-type-field">
    <legend class="dd-type-legend">Account type</legend>
    <div class="dd-type-options" role="radiogroup" aria-label="Account type">
        <label class="dd-type-option">
            <input type="radio" name="account_type" value="staff" data-account-type @checked($type === 'staff')>
            <span><strong>Staff</strong><small>Your own team. Administrator or Technician. Sees every client. Not linked to a client organisation.</small></span>
        </label>
        <label class="dd-type-option">
            <input type="radio" name="account_type" value="client" data-account-type @checked($type === 'client')>
            <span><strong>Client</strong><small>A customer. Linked to one or more client organisations and only ever sees their data.</small></span>
        </label>
    </div>
    @error('account_type')<div class="ui-error" role="alert" style="margin-top:0.25rem;">{{ $message }}</div>@enderror
</fieldset>

@if ($editing)
    <div class="dd-account-field dd-account-toggle-field" id="typeChangeConfirm" data-original-type="{{ $accountType }}" @if ($type === $accountType) hidden @endif>
        <input type="hidden" name="confirm_type_change" value="0">
        <label class="dd-account-checkbox-row">
            <input class="dd-account-checkbox" type="checkbox" name="confirm_type_change" value="1" @checked(old('confirm_type_change'))>
            <span>Yes, change this account's type</span>
        </label>
        <small class="dd-account-help-text">Changing between Staff and Client signs this user out everywhere, removes the single sign-on link that belonged to the old type and is recorded in the audit log. Switching to Staff removes the user's client organisations.</small>
        @error('confirm_type_change')<div class="ui-error" role="alert" style="margin-top:0.25rem;">{{ $message }}</div>@enderror
    </div>
@endif

<div class="dd-account-field">
    <label for="role">Permission Group</label>
    <select class="dd-account-input" id="role" name="role" required>
        <option value="">Select role</option>
        @foreach ($staffRoles as $r)
            <option value="{{ $r->name }}" data-type="staff" {{ old('role', $selectedRole) === $r->name ? 'selected' : '' }} @if ($type !== 'staff') disabled hidden @endif>{{ $r->name }}</option>
        @endforeach
        @foreach ($clientRoles as $r)
            <option value="{{ $r->name }}" data-type="client" {{ old('role', $selectedRole) === $r->name ? 'selected' : '' }} @if ($type !== 'client') disabled hidden @endif>{{ $r->name }}</option>
        @endforeach
    </select>
    <small class="dd-account-help-text" data-for-type="staff" @if ($type !== 'staff') hidden @endif>Staff roles: Administrator and Technician.</small>
    <small class="dd-account-help-text" data-for-type="client" @if ($type !== 'client') hidden @endif>Customer roles only. Staff roles cannot be given to a client account.</small>
    @error('role')<div class="ui-error" role="alert" style="margin-top:0.25rem;">{{ $message }}</div>@enderror
</div>

<style>
    .dd-account-wrap [hidden], .dd-type-field ~ [hidden] { display: none !important; }
    .dd-type-field { border: 0; padding: 0; margin: 0 0 1rem; min-width: 0; }
    .dd-type-legend { font-weight: 600; font-size: var(--dd-text-sm); margin-bottom: .5rem; padding: 0; }
    .dd-type-options { display: grid; gap: .75rem; grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .dd-type-option { display: flex; gap: .625rem; align-items: flex-start; padding: .75rem .875rem; border: 1px solid var(--dd-border-strong); border-radius: var(--dd-radius); cursor: pointer; background: var(--dd-surface); }
    .dd-type-option:has(input:checked) { border-color: var(--dd-accent); box-shadow: 0 0 0 1px var(--dd-accent); }
    .dd-type-option input { margin-top: .25rem; }
    .dd-type-option strong { display: block; }
    .dd-type-option small { display: block; color: var(--dd-text-soft); font-size: var(--dd-text-xs); line-height: 1.4; margin-top: .125rem; }
    @media (max-width: 560px) { .dd-type-options { grid-template-columns: 1fr; } }
</style>
<script @nonce>
    document.addEventListener('DOMContentLoaded', function () {
        var radios = document.querySelectorAll('[data-account-type]');
        if (!radios.length) return;
        function apply(type) {
            var select = document.getElementById('role');
            Array.prototype.forEach.call(select.options, function (o) {
                if (!o.dataset.type) return;
                var on = o.dataset.type === type;
                o.disabled = !on; o.hidden = !on;
                if (!on && o.selected) { select.value = ''; }
            });
            document.querySelectorAll('[data-for-type]').forEach(function (el) { el.hidden = el.dataset.forType !== type; });
            var org = document.getElementById('orgBlock');
            if (org) { org.hidden = type !== 'client'; org.querySelectorAll('input').forEach(function (i) { i.disabled = type !== 'client'; }); }
            var confirmBox = document.getElementById('typeChangeConfirm');
            if (confirmBox) { confirmBox.hidden = confirmBox.dataset.originalType === type; }
        }
        radios.forEach(function (r) { r.addEventListener('change', function () { if (r.checked) apply(r.value); }); });
        var checked = document.querySelector('[data-account-type]:checked');
        if (checked) apply(checked.value);
    });
</script>
