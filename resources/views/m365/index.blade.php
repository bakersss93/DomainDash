@extends('layouts.app')

@section('content')
<div class="ui-page">
    <x-ui.page-header title="Microsoft 365" subtitle="Your Microsoft 365 licence packages and who holds which licence. Read-only: contact support to change licences." />

    @if ($clients->count() > 1)
        <form method="GET" action="{{ route('m365.index') }}" class="ui-toolbar" style="margin-bottom:1rem;">
            <label for="m365-client" class="sr-only">Account</label>
            <select id="m365-client" name="client" class="dd-input" style="flex:0 1 18rem;" onchange="this.form.submit()">
                @foreach ($clients as $c)<option value="{{ $c->id }}" @selected($c->id === $client->id)>{{ $c->business_name }}</option>@endforeach
            </select>
            <noscript><x-ui.button type="submit" variant="secondary">Show</x-ui.button></noscript>
        </form>
    @endif

    @if ($subscriptions->isEmpty())
        <x-ui.card>
            <x-ui.empty-state title="No licence data yet" text="Your licence information has not been loaded yet. It appears here after the next update; contact support if it does not." />
        </x-ui.card>
    @else
        @include('m365._summary')

        <x-ui.card title="Licence packages" :description="$client->business_name.($lastSynced ? ' - updated '.$lastSynced->diffForHumans() : '')" :flush="true">
            @include('m365._packages', ['canBilling' => false])
        </x-ui.card>

        <x-ui.card title="Who has which licence" style="margin-top:1rem;">
            @include('m365._matrix', ['searchUrl' => route('m365.index'), 'extraQuery' => ['client' => $client->id]])
        </x-ui.card>
    @endif
</div>
@endsection
