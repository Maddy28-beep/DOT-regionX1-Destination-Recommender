@extends('layouts.app')

@section('title', $accommodation->displayName().' — ExploreDVO')
@section('meta_description', \Illuminate\Support\Str::limit(trim(strip_tags((string) ($accommodation->description ?? $accommodation->displayName().' on ExploreDVO, the DOT Region XI tourism platform.'))), 155))

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/accommodation-gallery.css') }}?v={{ filemtime(public_path('css/accommodation-gallery.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/destination-detail.css') }}?v={{ filemtime(public_path('css/destination-detail.css')) }}">
@endpush

@section('content')
@php
    $gradients = [
        'linear-gradient(135deg,#1d6fa5,#0b4d75)',
        'linear-gradient(135deg,#0b6b4f,#14876a)',
        'linear-gradient(135deg,#c9932f,#916b19)',
        'linear-gradient(135deg,#7a4fc9,#4f2f96)',
    ];
    $gradient = $gradients[$accommodation->id % count($gradients)];
    $mapUrl = \App\Support\MapLinks::directionsTo($accommodation->latitude, $accommodation->longitude, $accommodation->name, $accommodation->location);

    $priceTier = \App\Support\StayPricing::tier($accommodation);
    $nightly = $accommodation->nightlyPricing();
    $cityDistance = $accommodation->distanceFromCityCentreKm();
    $estimatedDistance = $accommodation->distance_km === null && $cityDistance !== null;
@endphp

<div class="container accommodation-detail-refresh listing-detail-refresh">
    @include('partials.operating-status-notice', ['listing' => $accommodation])
    <nav class="breadcrumb">
        <a href="{{ route('home') }}">Home</a> /
        <a href="{{ route('accommodations.index') }}">Accommodations</a> /
        {{ $accommodation->displayName() }}
    </nav>

    @include('partials.gallery-hero', [
        'photos' => $accommodation->photos,
        'title' => $accommodation->displayName(),
        'subtitle' => $accommodation->posterMeta(),
        'isAccredited' => $accommodation->is_accredited,
        'isSample' => app(\App\Support\SampleData::class)->isSample($accommodation),
        'provenance' => app(\App\Support\SampleData::class)->status($accommodation),
        'rating' => number_format($accommodation->rating, 1),
        'reviewCount' => $accommodation->review_count,
        'fallbackGradient' => $gradient,
    ])

    <div class="detail-layout">
        <div>
            @include('partials.stat-strip', ['items' => [
                ['icon' => 'tag', 'label' => $priceTier['estimated'] ? 'Estimated price tier' : 'Price tier', 'text' => $priceTier['label'], 'wrap' => true, 'meter' => $accommodation->posterTier()],
                ['icon' => 'ticket', 'label' => ($nightly['kind'] === 'estimated' ? 'Estimated' : ($nightly['kind'] === 'published' ? 'Published' : 'Recorded')).' / night', 'text' => $nightly['amount'], 'peso' => true, 'wrap' => true],
                ['icon' => 'map-pin', 'label' => 'From Davao city center', 'text' => $cityDistance !== null ? rtrim(rtrim(number_format($cityDistance, 1), '0'), '.').' km' : '—', 'wrap' => true],
            ]])

            <p class="stay-rate-note"><strong>{{ $nightly['label'] }}.</strong> {{ $nightly['note'] }}
                @if ($estimatedDistance)
                    Distance is a straight-line estimate from Davao City centre, not driving distance.
                @endif
                @if (isset($nightly['source']))
                    <a href="{{ $nightly['source'] }}" target="_blank" rel="noopener">Property rate source</a> · Checked {{ $nightly['checked'] }}.
                @endif
            </p>

            @php
                $aboutGroups = ['Property type' => [$accommodation->type]];
                if ($accommodation->resortClassificationLabels() !== []) {
                    $aboutGroups['Resort setting'] = $accommodation->resortClassificationLabels();
                }
                $aboutGroups['DOT classification'] = [$accommodation->dot_classification];
            @endphp
            @include('partials.listing-about-card', [
                'listing' => $accommodation,
                'noun' => 'accommodation',
                'groups' => $aboutGroups,
            ])

            @include('partials.listing-amenities-card', ['listing' => $accommodation, 'kind' => 'accommodation'])

            <x-promo-card :listing="$accommodation" :promotions="\App\Models\Promotion::active()->forListing($accommodation->getMorphClass(), $accommodation->id)->latest()->get()" />

            @if ($accommodation->roomTypes->count())
                <div class="side-card">
                    <h3 class="mt-0">Room Types</h3>
                    @foreach ($accommodation->roomTypes as $room)
                        <div class="review-item">
                            <div class="author">{{ $room->name }}</div>
                            <p class="comment">
                                @if ($room->price_min || $room->price_max)
                                    &#8369;{{ number_format($room->price_min ?? 0) }}&ndash;{{ number_format($room->price_max ?? 0) }} / night
                                @else
                                    Contact for rates
                                @endif
                            </p>
                        </div>
                    @endforeach
                </div>
            @endif

            @include('partials.reviews-section', ['listing' => $accommodation, 'type' => 'accommodations', 'kind' => 'accommodation', 'emptyHint' => 'Be the first to stay and share your experience.'])
        </div>

        <div>
            @include('partials.listing-visit-card', [
                'listing' => $accommodation,
                'type' => 'accommodations',
                'mapUrl' => $mapUrl,
                'kicker' => 'Before you book',
                'title' => 'Plan your stay',
                'rows' => [
                    ['icon' => 'log-in', 'label' => 'Check-in', 'value' => $accommodation->check_in ?: 'Not listed'],
                    ['icon' => 'log-out', 'label' => 'Check-out', 'value' => $accommodation->check_out ?: 'Not listed'],
                ],
            ])
        </div>
    </div>

    @include('partials.visited-together', ['place' => $accommodation, 'grid' => 'card-grid'])

    @if ($nearby->count())
        <div class="section-tight detail-related">
            <div class="section-head">
                <div><h2 class="detail-related__title">More in {{ $accommodation->region?->name ?? 'this area' }}</h2></div>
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
    <x-save-heart type="accommodations" :listing="$accommodation" variant="button" class="cta-half" />
</div>
@endsection
