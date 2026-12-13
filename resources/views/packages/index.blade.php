@extends('layouts.app')

@section('title', 'Tour Packages — ExploreDVO')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/stays-catalog.css') }}?v={{ filemtime(public_path('css/stays-catalog.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/package-trip.css') }}?v={{ filemtime(public_path('css/package-trip.css')) }}">
@endpush

@section('content')
<script src="{{ asset('js/stays-categories.js') }}?v={{ filemtime(public_path('js/stays-categories.js')) }}" defer></script>
<div class="packages-catalog catalog-refresh">
<header class="catalog-banner catalog-banner--packages">
    <div class="container">
        <h1 class="poster-title">Explore Davao Together</h1>
        <p>Find your next adventure with local tour packages.</p>
        @include('partials.catalog-brand-line')
    </div>
</header>

<div class="section-tight">
    <div class="container">

        @php
            $featuredTypes = collect(['Nature & Adventure', 'Beach & Island', 'Adventure & Hiking', 'Cultural Heritage'])
                ->filter(fn ($type) => $types->contains($type))
                ->mapWithKeys(fn ($type) => [$type => $type]);
            $moreTypes = $types->reject(fn ($type) => $featuredTypes->has($type));
            $moreTypeSelected = $moreTypes->contains(request('type'));
        @endphp
        @if ($showCategories)
            @include('partials.catalog-categories', ['categoryLabel' => 'Tour package categories'])
        @endif

        <div class="catalog-layout">
            @php $activeFilters = \App\Support\ActiveFilters::from(request(), $regions, 'type'); @endphp

            @include('partials.catalog-filters', [
                'groups' => \App\Support\ListingFilters::groups('package', request()),
                'hidden' => \App\Support\ActiveFilters::carry(request(), ['price_min','price_max','travelers']),
                'route' => 'packages.index',
                'placeholder' => 'e.g. Samal',
                'regions' => $regions,
                'activeFilters' => $activeFilters,
                'categoryParam' => 'type',
            ])

            <div>
                @include('partials.catalog-toolbar', [
                    'results' => $packages,
                    'noun' => 'package',
                    'sortOptions' => ['recommended' => 'Recommended', 'rating' => 'Highest Rated', 'price_low' => 'Price: Low to High', 'price_high' => 'Price: High to Low', 'name' => 'Name (A–Z)'],
                    'activeFilters' => $activeFilters,
                ])

                @if ($packages->count())
                    <div class="card-grid">
                        @foreach ($packages as $package)
                            <div class="pkg-pick">
                                @include('partials.listing-poster-card', ['listing' => $package])
                                @if ($packages->count() > 1)
                                    <label class="pkg-pick__box"><input type="checkbox" name="p[]" value="{{ $package->id }}" form="compare-form" data-compare> Compare<span class="sr-only"> {{ $package->name }}</span></label>
                                @endif
                            </div>
                        @endforeach
                    </div>
                    @if ($packages->count() > 1)
                        <form method="GET" action="{{ route('packages.compare') }}" id="compare-form" class="pkg-comparebar" data-compare-bar>
                            <span data-compare-text role="status">Tick 2 or 3 packages to compare them.</span>
                            <button type="button" data-compare-clear>Clear</button>
                            <button type="submit">Compare</button>
                        </form>
                        <script src="{{ asset('js/package-trip.js') }}?v={{ filemtime(public_path('js/package-trip.js')) }}" defer></script>
                    @endif

                    @include('partials.pagination', ['paginator' => $packages])
                @elseif (! empty($closest))
                    @include('partials.closest-alternatives', ['closest' => $closest])
                @else
                    <x-davo-empty-state :adjust-filters="true" title="No packages match your filters" message="Try another category or clear your filters to explore more options." :action-url="route('packages.index')" action-label="Clear filters" />
                @endif
            </div>
        </div>
    </div>
</div>
</div>
@endsection
