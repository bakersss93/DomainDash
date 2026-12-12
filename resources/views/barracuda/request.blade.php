@extends('layouts.app')

@section('content')
<div class="ui-page">
    <x-ui.page-header :title="$title" subtitle="This creates a support ticket. Our team makes the change and replies on the ticket." />

    <x-ui.card>
        @if ($errors->any())
            <x-ui.alert variant="danger" title="Please check the form"><ul class="list-disc pl-5">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></x-ui.alert>
        @endif
        <form method="POST" action="{{ route('barracuda.request.store', $type) }}" class="ui-stack">
            @csrf
            @if ($clients->count() > 1)
                <x-ui.field label="Account" name="client_id" as="select">
                    @foreach ($clients as $c)<option value="{{ $c->id }}" @selected((int) old('client_id', $client->id) === $c->id)>{{ $c->business_name }}</option>@endforeach
                </x-ui.field>
            @else
                <input type="hidden" name="client_id" value="{{ $client->id }}">
            @endif

            @if ($type === 'release')
                <x-ui.field label="Recipient (who should have received it)" name="recipient" maxlength="255" :required="true" />
                <x-ui.field label="Sender" name="sender" maxlength="255" :required="true" />
                <x-ui.field label="Subject" name="subject" maxlength="300" :required="true" />
                <x-ui.field label="Date and time received" name="received" maxlength="100" placeholder="For example 12 Dec 2026, about 9:30am" :required="true" />
                <x-ui.field label="Why should it be released?" name="reason" as="textarea" maxlength="2000" :required="true" />
            @elseif ($type === 'report-suspicious')
                <x-ui.field label="Sender" name="sender" maxlength="255" :required="true" />
                <x-ui.field label="Subject" name="subject" maxlength="300" :required="true" />
                <x-ui.field label="Date and time received" name="received" maxlength="100" :required="true" />
                <x-ui.field label="What looks wrong?" name="concern" as="textarea" maxlength="2000" :required="true" />
                <x-ui.field label="Message headers (optional)" name="headers" as="textarea" rows="5" maxlength="{{ \App\Services\Barracuda\BarracudaRequests::MAX_HEADERS }}" spellcheck="false" autocomplete="off"
                    help="Paste the full message headers if you know how. They are only sent to our support team in the ticket (up to {{ number_format(\App\Services\Barracuda\BarracudaRequests::MAX_HEADERS) }} characters)." />
            @elseif ($type === 'allowblock')
                <x-ui.field label="Email address or domain" name="address" maxlength="255" placeholder="name@example.com or example.com" :required="true" />
                <x-ui.field label="What should happen?" name="action" as="select">
                    <option value="allow" @selected(old('action') === 'allow')>Allow (always deliver)</option>
                    <option value="block" @selected(old('action') === 'block')>Block (never deliver)</option>
                </x-ui.field>
                <x-ui.field label="Applies to" name="scope" as="select">
                    <option value="user" @selected(old('scope') === 'user')>One user's mailbox</option>
                    <option value="domain" @selected(old('scope') === 'domain')>Our whole organisation</option>
                </x-ui.field>
                <x-ui.field label="Reason" name="reason" as="textarea" maxlength="2000" :required="true" />
            @else
                <x-ui.field label="What would you like changed?" name="details" as="textarea" rows="6" maxlength="3000" :required="true" help="Describe the change to spam filtering, attachments, quarantine or policy you need." />
            @endif

            @error('halo')<p class="ui-error" role="alert">{{ $message }}</p>@enderror
            <div class="ui-cluster" style="margin-top:.5rem;">
                <x-ui.button type="submit" variant="primary">Send request</x-ui.button>
                <x-ui.button :href="route('barracuda.index', ['client' => $client->id])" variant="secondary">Cancel</x-ui.button>
            </div>
        </form>
    </x-ui.card>
</div>
@endsection
