@extends('layouts.app')

@section('title', $restaurant->displayName().' — ExploreDVO')
@section('meta_description', \Illuminate\Support\Str::limit(trim(strip_tags((string) ($restaurant->description ?? $restaurant->displayName().' on ExploreDVO, the DOT Region XI tourism platform.'))), 155))

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/accommodation-gallery.css') }}?v={{ filemtime(public_path('css/accommodation-gallery.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/destination-detail.css') }}?v={{ filemtime(public_path('css/destination-detail.css')) }}">
    <link rel="stylesheet" href="{{ \App\Support\StyleAsset::url('css/restaurant-food-preferences.css') }}">
@endpush

@section('content')
@php
    $gradients = [
        'linear-gradient(135deg,#c9932f,#916b19)',
        'linear-gradient(135deg,#0b6b4f,#14876a)',
        'linear-gradient(135deg,#ff6b35,#e2551f)',
        'linear-gradient(135deg,#1d6fa5,#0b4d75)',
    ];
    $gradient = $gradients[$restaurant->id % count($gradients)];
    $mapUrl = \App\Support\MapLinks::directionsTo($restaurant->latitude, $restaurant->longitude, $restaurant->name, $restaurant->location);

    $tierLabel = match ($restaurant->price_tier) {
        'Budget-Friendly' => 'Budget',
        null, '' => null,
        default => $restaurant->price_tier,
    };

    $hoursText = $restaurant->effectiveHours() ?: null;
    // Made-up demonstration hours are labelled, and never say whether the place is open right now.
    $simulatedHours = $restaurant->hasSimulatedHours() && ! \App\Support\DemoPresentation::hidesLabels();
    $openNow = $simulatedHours ? null : \App\Support\OpeningHours::isOpenNow($hoursText);
    $pill = $restaurant->isClosedByStatus(now()) ? 'closed' : ($openNow === true ? 'open' : ($openNow === false ? 'closed' : null));

    $strip = [
        ['icon' => 'tag', 'label' => 'Price tier', 'text' => $tierLabel ?? '—', 'meter' => $restaurant->posterTier()],
        ['icon' => 'utensils', 'label' => 'Cuisine', 'text' => $restaurant->cuisine_type ?: '—', 'wrap' => true],
    ];
    if ($restaurant->contact_number) {
        $strip[] = ['icon' => 'phone', 'label' => 'Contact', 'text' => $restaurant->contact_number, 'wrap' => true];
    }
@endphp

<div class="container dining-detail-refresh listing-detail-refresh standard-gallery-detail">
    @include('partials.operating-status-notice', ['listing' => $restaurant])
    <nav class="breadcrumb">
        <a href="{{ route('home') }}">Home</a> /
        <a href="{{ route('restaurants.index') }}">Restaurants</a> /
        {{ $restaurant->displayName() }}
    </nav>

    @include('partials.gallery-hero', [
        'keepOtherPhotos' => true,
        'photos' => $restaurant->photos,
        'title' => $restaurant->displayName(),
        'subtitle' => $restaurant->posterMeta(),
        'isAccredited' => $restaurant->is_accredited,
        'isSample' => app(\App\Support\SampleData::class)->isSample($restaurant),
        'provenance' => app(\App\Support\SampleData::class)->status($restaurant),
        'rating' => number_format($restaurant->rating, 1),
        'reviewCount' => $restaurant->review_count,
        'fallbackGradient' => $gradient,
    ])

    <div class="detail-layout">
        <div>
            <x-promo-banner :promotions="\App\Models\Promotion::active()->forListing($restaurant->getMorphClass(), $restaurant->id)->latest()->get()" />
            @include('partials.stat-strip', ['items' => $strip])

            @include('partials.listing-about-card', [
                'listing' => $restaurant,
                'noun' => 'restaurant',
                'groups' => [],
            ])

            @include('partials.listing-amenities-card', ['listing' => $restaurant, 'kind' => 'restaurant'])

            @include('partials.restaurant-food-preferences')

            @include('partials.reviews-section', ['listing' => $restaurant, 'type' => 'restaurants', 'kind' => 'restaurant', 'emptyHint' => 'Be the first to dine and share your experience.'])
        </div>

        <div>
            @include('partials.listing-visit-card', [
                'listing' => $restaurant,
                'type' => 'restaurants',
                'mapUrl' => $mapUrl,
                'kicker' => 'Before you go',
                'title' => 'Plan your visit',
                'rows' => [
                    ['icon' => 'clock', 'label' => 'Hours', 'value' => $hoursText === null ? 'Contact establishment' : $hoursText.($simulatedHours ? ' (simulated, for demonstration only)' : ''), 'pill' => $pill],
                ],
            ])
        </div>
    </div>

    @include('partials.visited-together', ['place' => $restaurant, 'grid' => 'card-grid'])

    @if ($nearby->count())
        <div class="section-tight detail-related">
            <div class="section-head">
                <div><h2 class="detail-related__title">More in {{ $restaurant->region?->name ?? 'this area' }}</h2></div>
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
    <a href="{{ $mapUrl }}" target="_blank" rel="noopener" class="btn btn-primary btn-block">Get Directions</a>
    <x-save-heart type="restaurants" :listing="$restaurant" variant="button" class="cta-half" />
</div>
@endsection
