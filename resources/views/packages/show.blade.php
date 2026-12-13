@extends('layouts.app')

@section('title', $package->name.' — ExploreDVO')
@section('meta_description', \Illuminate\Support\Str::limit(trim(strip_tags((string) ($package->description ?? $package->name.' on ExploreDVO, the DOT Region XI tourism platform.'))), 155))

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/accommodation-gallery.css') }}?v={{ filemtime(public_path('css/accommodation-gallery.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/destination-detail.css') }}?v={{ filemtime(public_path('css/destination-detail.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/package-trip.css') }}?v={{ filemtime(public_path('css/package-trip.css')) }}">
@endpush

@section('content')
@php
    $gradients = [
        'linear-gradient(135deg,#ff6b35,#e2551f)',
        'linear-gradient(135deg,#0b6b4f,#14876a)',
        'linear-gradient(135deg,#1d6fa5,#0b4d75)',
        'linear-gradient(135deg,#7a4fc9,#4f2f96)',
    ];
    $gradient = $gradients[$package->id % count($gradients)];
    $operatorLinkable = $package->tourOperator && $package->tourOperator->is_accredited && ! $package->tourOperator->archived_at;
    $providerLabel = $package->tourOperator->name ?? $package->provider_name;
    $providerIsSample = $package->tourOperator && app(\App\Support\SampleData::class)->isSample($package->tourOperator);
    $tierLabel = match ($package->price_tier) {
        'Budget-Friendly' => 'Budget',
        null, '' => null,
        default => $package->price_tier,
    };
    $hasSchedule = $package->itineraryDays->isNotEmpty();
@endphp

<div class="container package-detail-refresh listing-detail-refresh standard-gallery-detail">
    <nav class="breadcrumb">
        <a href="{{ route('home') }}">Home</a> /
        <a href="{{ route('packages.index') }}">Tour Packages</a> /
        {{ $package->name }}
    </nav>

    @include('partials.gallery-hero', [
        'keepOtherPhotos' => true,
        'photos' => $package->galleryPhotos(),
        'title' => $package->name,
        'subtitle' => $package->posterMeta(),
        'isAccredited' => $package->is_accredited,
        'isSample' => app(\App\Support\SampleData::class)->isSample($package),
        'provenance' => app(\App\Support\SampleData::class)->status($package),
        'rating' => number_format($package->rating, 1),
        'reviewCount' => $package->review_count,
        'fallbackGradient' => $gradient,
    ])

    <div class="detail-layout">
        <div>
            <x-promo-banner :promotions="\App\Models\Promotion::active()->forListing($package->getMorphClass(), $package->id)->latest()->get()" />
            @include('partials.stat-strip', ['items' => [
                ['icon' => 'tag', 'label' => 'Price tier', 'text' => $tierLabel ?? '—', 'meter' => $package->posterTier()],
                ['icon' => 'ticket', 'label' => 'Per person', 'text' => $package->price_per_pax ? number_format($package->price_per_pax) : '—', 'peso' => (bool) $package->price_per_pax],
                ['icon' => 'timer', 'label' => 'Duration', 'text' => $package->duration_label ?: '—', 'wrap' => true],
            ]])

            @include('partials.listing-about-card', [
                'listing' => $package,
                'noun' => 'package',
                'groups' => ['Package type' => [$package->type]],
            ])

            @if ($hasSchedule)
                @include('packages.partials.schedule', ['package' => $package, 'timeline' => $timeline])
            @endif

            @include('packages.partials.stops-map', ['package' => $package, 'mapStops' => $mapStops])

            @if ($package->inclusions->isNotEmpty() || $package->not_included || $package->what_to_bring)
                <div class="side-card pkg-lists">
                    @foreach ([
                        ["What's included", $package->inclusions->pluck('item')->all(), 'check', 'is-in'],
                        ['Not included', $package->not_included ?? [], 'x', 'is-out'],
                        ['What to bring', $package->what_to_bring ?? [], 'bag', 'is-bring'],
                    ] as [$heading, $items, $icon, $class])
                        @if ($items !== [])
                            <div class="{{ $class }}">
                                <h3>{{ $heading }}</h3>
                                <ul>@foreach ($items as $item)<li><x-icon :name="$icon" aria-hidden="true" /> <span>{{ $item }}</span></li>@endforeach</ul>
                            </div>
                        @endif
                    @endforeach
                </div>
            @endif

            @include('partials.package-accessibility-card', ['package' => $package])

            @include('partials.reviews-section', ['listing' => $package, 'type' => 'packages', 'kind' => 'package', 'emptyHint' => 'Be the first to try it and share your experience.'])
        </div>

        <div>
            @include('partials.listing-visit-card', [
                'listing' => $package,
                'mapUrl' => null,
                'kicker' => 'Before you book',
                'title' => 'Plan this package',
                'rows' => array_values(array_filter([
                    ['icon' => 'building', 'label' => 'Provided by', 'value' => ($providerLabel ?? 'Tour operator').($providerIsSample ? ' (sample data, not DOT-verified)' : ''), 'href' => $operatorLinkable ? route('tour-operators.show', $package->tourOperator) : null],
                    $package->meeting_point ? ['icon' => 'map-pin', 'label' => 'Meeting point', 'value' => $package->meeting_point] : null,
                    $package->group_max ? ['icon' => 'users', 'label' => 'Group size', 'value' => $package->groupMin().' to '.$package->groupMax().' people'] : null,
                ])),
                'placeBlock' => false,
                'primary' => $hasSchedule
                    ? ['view' => 'packages.partials.plan-form']
                    : ['label' => 'Plan My Trip', 'icon' => 'compass', 'href' => route('plan.edit'), 'hint' => "This provider hasn't published a day-by-day schedule for this package yet."],
            ])
        </div>
    </div>

    @if ($nearby->count())
        <div class="section-tight detail-related">
            <div class="section-head">
                <div><h2 class="detail-related__title">More packages in {{ $package->region?->name ?? 'this area' }}</h2></div>
            </div>
            <div class="card-grid">
                @foreach ($nearby as $n)
                    @include('partials.listing-poster-card', ['listing' => $n])
                @endforeach
            </div>
        </div>
    @endif
</div>

<div class="sticky-cta">
    @if ($hasSchedule)
        <a href="#plan-package" class="btn btn-primary btn-block">Choose a date @if ($package->price_per_pax)&middot; &#8369;{{ number_format($package->price_per_pax) }} each @endif</a>
    @else
        <a href="{{ route('plan.edit') }}" class="btn btn-primary btn-block">Plan My Trip</a>
    @endif
</div>
<script src="{{ asset('js/package-trip.js') }}?v={{ filemtime(public_path('js/package-trip.js')) }}" defer></script>
@endsection
