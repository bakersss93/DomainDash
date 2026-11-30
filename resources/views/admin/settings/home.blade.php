@extends('layouts.app')

@section('content')
    @include('admin.sync._live')
    <div class="dd-set-page">

        <x-ui.page-header title="Settings" subtitle="Pick an area. Each one has its own page, with tabs for the detail." />

        @if ($errors->any())
            <x-ui.alert variant="danger" title="Please fix the following">
                <ul class="list-disc pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
            </x-ui.alert>
        @endif

        @foreach ($categories as $category)
            <section aria-labelledby="cat-{{ \Illuminate\Support\Str::slug($category['title']) }}">
                <h2 class="dd-set-cat" id="cat-{{ \Illuminate\Support\Str::slug($category['title']) }}">{{ $category['title'] }}</h2>
                <div class="dd-set-grid">
                    @foreach ($category['areas'] as $slug)
                        @php $a = $areas[$slug]; $st = $status[$slug] ?? null; @endphp
                        {{-- Every tile: head (icon + title), full-width description, and a footer pinned to the bottom for the status. --}}
                        <a class="dd-set-tile" href="{{ \App\Support\Settings\SettingsAreas::href($slug) }}" data-tile="{{ $slug }}">
                            <span class="dd-set-tile__head">
                                <span class="dd-set-tile__icon"><x-ui.icon :name="$a['icon']" :size="18" /></span>
                                <h3 class="dd-set-tile__title">{{ $a['title'] }}</h3>
                            </span>
                            <span class="dd-set-tile__body">
                                <p class="dd-set-tile__desc">{{ $a['description'] }}</p>
                                @if (! empty($notes[$slug] ?? null))
                                    <p class="dd-set-tile__desc">{{ $notes[$slug] }}</p>
                                @endif
                            </span>
                            <span class="dd-set-tile__footer{{ $st === null ? ' dd-set-tile__footer--none' : '' }}" data-tile-status>
                                @if ($st !== null)
                                    @if ($st['enabled'])
                                        <x-ui.badge variant="success">Enabled</x-ui.badge>
                                    @else
                                        <x-ui.badge variant="neutral">Disabled</x-ui.badge>
                                    @endif
                                    @if ($st['needs_setup'])
                                        <span class="dd-set-tile__warn" data-tile-warning><x-ui.icon name="alert" :size="12" />Needs setup</span>
                                    @endif
                                @endif
                            </span>
                        </a>
                    @endforeach
                </div>
            </section>
        @endforeach
    </div>
@endsection
