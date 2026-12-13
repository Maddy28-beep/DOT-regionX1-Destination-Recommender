@extends('layouts.app')

@section('title', 'My Itinerary — ExploreDVO')

@section('content')
@php
    $itemsByDay = $itinerary->items->sortBy(['day_number', 'sort_order'])->groupBy('day_number');
    // "Night 2 of 3 here": consecutive nights at the same place, counted across the whole trip.
    $stayNights = [];
    $nightRun = [];
    foreach ($itinerary->items->where('kind', 'overnight')->sortBy(['day_number', 'sort_order'])->values() as $night) {
        if ($nightRun !== [] && end($nightRun)->accommodation_id !== $night->accommodation_id) {
            foreach ($nightRun as $n => $row) { $stayNights[$row->id] = [$n + 1, count($nightRun)]; }
            $nightRun = [];
        }
        $nightRun[] = $night;
    }
    foreach ($nightRun as $n => $row) { $stayNights[$row->id] = [$n + 1, count($nightRun)]; }
    // At least 5, but never fewer than the destinations actually scheduled
    // below -- a fixed take(5) let the day-by-day plan use a 6th (or later)
    // ranked destination that then never appeared in this summary table at
    // all, which read as the itinerary using a place it hadn't recommended.
    // distinctTopMatches() additionally keeps only the best-scoring branch
    // per business name, so a business with several accredited branches
    // (Elysia Wellness Spa, Rancho Palos Verdes) doesn't occupy more than
    // one of these slots.
    $scheduledDestinationCount = $itinerary->items->pluck('destination_id')->filter()->unique()->count();
    $topMatches = $itinerary->distinctTopMatches(max(5, $scheduledDestinationCount));
    // The ranking includes the places this plan already uses: those are tagged "In your plan", so they don't read as new ideas.
    $plannedDestinationIds = $itinerary->items->pluck('destination_id')->filter()->map(fn ($id) => (int) $id)->unique()->all();
    $routeStops = $itinerary->routeStops();

    // How the traveller said they get around, for the strip, the pick-up rows and the long-day note.
    $transport = $preference?->transport_pref;
    $byOperator = ! $itinerary->package && \App\Services\Recommendation\Travel\TransportMode::suggestsOperators($transport);
    $fmtMinutes = fn (int $m) => $m >= 60 ? intdiv($m, 60).' h'.($m % 60 ? ' '.($m % 60).' min' : '') : $m.' min';
    $longDayMinutes = 240;

    // Each day's stops and distance, for its tab and the map beside it.
    $dayMeta = $itemsByDay->map(fn ($items) => [
        'stops' => $items->where('kind', 'activity')->count(),
        'km' => round((float) $items->where('kind', 'travel')->sum('distance_km'), 1),
    ])->all();

    $rangeTierLabels = ['near' => 'Close Proximity', 'moderate' => 'Commutable', 'far' => 'Remote'];

    // Directions-only "Starting Point" widget below is package-specific and
    // only makes sense once we actually know where the package is -- see the
    // panel itself for why this doesn't fall back to a text-search guess.
    $packageCoords = ($itinerary->package && $itinerary->package->latitude && $itinerary->package->longitude)
        ? ['lat' => (float) $itinerary->package->latitude, 'lng' => (float) $itinerary->package->longitude]
        : null;
@endphp

<link rel="stylesheet" href="{{ asset('css/itinerary-page.css') }}?v={{ filemtime(public_path('css/itinerary-page.css')) }}">
<link rel="stylesheet" href="{{ asset('css/itinerary-redesign.css') }}?v={{ filemtime(public_path('css/itinerary-redesign.css')) }}">
<link rel="stylesheet" href="{{ asset('css/itinerary-editorial.css') }}?v={{ filemtime(public_path('css/itinerary-editorial.css')) }}">
<link rel="stylesheet" href="{{ asset('css/itinerary-map-navigation.css') }}?v={{ filemtime(public_path('css/itinerary-map-navigation.css')) }}">
<link rel="stylesheet" href="{{ asset('css/early-arrival-stays.css') }}?v={{ filemtime(public_path('css/early-arrival-stays.css')) }}">
<div class="dash-shell itinerary-page itin">
    <div class="dash-body">
        <div class="container">
            {{-- One compact banner: the welcome, what the plan is, and what to do with it. Davo is a picture, not a speaker:
                 nothing here claims more than "your plan is ready". --}}
            @php
                $pickedInterests = $itinerary->package ? collect() : ($preference?->activities?->pluck('activity')->filter()->values() ?? collect());
                $startingFrom = $preference?->startLabel() ?? 'Davao City centre';
            @endphp
            <section class="itin-banner" aria-label="Your itinerary is ready">
                <img class="itin-banner__davo" src="{{ asset('images/davo-adventure-ready.webp') }}" alt="Davo celebrating with a travel map" width="450" height="478">

                <div class="itin-banner__copy">
                    <h1 class="itin-banner__title">{{ $itinerary->title ?: ($itinerary->package?->name ?: $itinerary->total_days.'-day Davao Region trip') }}</h1>
                    <p class="itin-banner__sub">
                        {{ $itinerary->total_days }} {{ \Illuminate\Support\Str::plural('day', $itinerary->total_days) }}
                        @if ($itinerary->package)
                            &middot; <a href="{{ route('packages.show', $itinerary->package) }}">Tour package</a>@if ($operatorName = $itinerary->package->tourOperator?->name ?? $itinerary->package->provider_name) by {{ $operatorName }}@endif
                            @if ($preference?->start_date)&middot; {{ \Illuminate\Support\Carbon::parse($preference->start_date)->format('F j, Y') }}@endif
                            @if ($itinerary->est_party_size)&middot; {{ $itinerary->est_party_size }} {{ \Illuminate\Support\Str::plural('person', $itinerary->est_party_size) }}@endif
                            @if ($itinerary->est_budget_total > 0)&middot; <strong>&#8369;{{ number_format($itinerary->est_budget_total) }} {{ ($itinerary->est_party_size ?? 1) > 1 ? 'in total' : 'per person' }}</strong>@endif
                        @else
                            @if (filled($preference?->travel_type))&middot; {{ $preference->travel_type }}@endif
                            @if (filled($preference?->budget))&middot; {{ $preference->budget }}@endif
                        @endif
                    </p>
                    @unless ($itinerary->package)
                        <div class="itin-banner__context">
                            @foreach ($pickedInterests->take(2) as $interest)
                                <span class="itin-around__chip">{{ $interest }}</span>
                            @endforeach
                            @if ($pickedInterests->count() > 2)
                                <span class="itin-around__chip">+{{ $pickedInterests->count() - 2 }} more</span>
                            @endif
                        </div>
                    @endunless
                    {{-- Where it starts and when it was made: one quiet row, each with its own icon, instead of two loose lines. --}}
                    <details class="itin-trip-details">
                    <summary><x-icon name="info" /> Trip details <span class="itinerary-disclosure-chevron" aria-hidden="true"></span></summary>
                    <div class="itin-trip-details__body">
                    <p class="itin-banner__meta">
                        @unless ($itinerary->package)
                            <span><x-icon name="map-pin" aria-hidden="true" /> Starting from {{ $startingFrom }}@if ($preference?->arrival_time), arriving {{ \Illuminate\Support\Carbon::parse($preference->arrival_time)->format('g:i A') }}@endif</span>
                        @endunless
                        <span><x-icon name="clock" aria-hidden="true" /> Generated {{ $itinerary->generated_at->timezone('Asia/Manila')->format('F j, Y g:i A') }}</span>
                    </p>
                    {{-- trip_location_v2: every itinerary states where it starts and when it starts and ends (Philippine time). --}}
                    @if (\App\Support\Features::tripLocation() && ! $itinerary->package && $preference)
                        @php $span = \App\Support\TripSpan::for($preference, $itinerary); @endphp
                        <p class="itin-banner__meta" data-trip-span>
                            <span><x-icon name="calendar" aria-hidden="true" /> {{ $span['summary'] }}</span>
                        </p>
                        @if ($span['known'])
                            <p class="itin-banner__meta" data-trip-span-note>
                                <span><x-icon name="info" aria-hidden="true" /> {{ $span['note'] }}</span>
                            </p>
                        @endif
                    @endif
                    </div>
                    </details>
                </div>

                <div class="itin-banner__actions">
                    <div class="itin-banner__buttons">
                        {{--
                            A package-adopted itinerary has no real preferences behind it to edit (see
                            PackageController::planWith()) -- the correct way to move on from it is the
                            "Start the trip planner" link in the panel below, which says plainly that it builds a
                            fresh, different plan rather than implying there is something of the tourist's own to refine here.
                        --}}
                        @unless ($itinerary->package)
                            <a href="{{ route('plan.edit') }}" class="btn btn-outline"><x-icon name="filter" /> Edit preferences</a>
                        @endunless
                        <a href="#keep" class="btn btn-primary" @if ($itinerary->edit_token_hash) data-keep-manage aria-controls="keep" aria-expanded="{{ session('show_keep_panel') ? 'true' : 'false' }}" @else data-keep-open @endif><x-icon :name="$itinerary->edit_token_hash ? 'link' : 'heart'" /> {{ $itinerary->edit_token_hash ? 'Manage link' : 'Keep this plan' }}</a>
                    </div>
                    @if ($itinerary->edit_token_hash)
                        <p class="itin-banner__saved"><x-icon name="check" /> Saved</p>
                    @endif
                </div>
            </section>

            @include('plan.partials.keep-panel', ['itinerary' => $itinerary, 'keep' => $keep ?? null])

                <div class="itin-bar">
                    @if ($itemsByDay->isNotEmpty())
                    <nav class="itin-tabs" aria-label="Jump to a day" data-day-tabs>
                        @foreach ($itemsByDay as $day => $items)
                            <a href="#itinerary-day-{{ $day }}" data-day-tab="{{ $day }}">
                                <strong>Day {{ $day }}</strong>
                                <small>{{ $dayMeta[$day]['stops'] }} {{ \Illuminate\Support\Str::plural('stop', $dayMeta[$day]['stops']) }}@if ($dayMeta[$day]['km'] >= 1) &middot; {{ round($dayMeta[$day]['km']) }} km @endif</small>
                            </a>
                        @endforeach
                    </nav>
                    @endif
                    @if (data_get($itinerary->day_themes, 'summary.regrouped'))
                        <span class="plan-badge plan-badge--ai itin-bar__theme" title="A pretrained embedding model grouped similar places into the same day, without adding more than a quarter to the travelling."><span aria-hidden="true">&#10024;</span> Days grouped by theme</span>
                    @endif
                    <details class="itin-tools" data-itinerary-tools open>
                        <summary><x-icon name="sliders" /> Plan tools <x-icon name="chevron-down" /></summary>
                        <div class="itin-bar__links">
                            @unless ($itinerary->package)
                            <button type="button" class="itinerary-explainer-trigger" id="itineraryExplainerOpen"
                                    aria-haspopup="dialog" aria-controls="itineraryExplainerModal" aria-expanded="false">
                                <x-icon name="info" />
                                How was this made?
                            </button>
                            <a href="#itinerary-recommendations" class="itin-more"><x-icon name="compass" /> Your matches</a>
                            @endunless
                            <button type="button" class="itin-more" data-print aria-label="Print or save as PDF"><x-icon name="printer" /> Print / PDF</button>
                            <a href="{{ route('plan.itinerary.calendar') }}" class="itin-more"
                               @unless (filled($preference?->start_date)) title="Add an arrival date in your preferences first; a calendar needs the day your trip starts." @endunless>
                                <x-icon name="calendar" /> Add to calendar
                            </a>
                        </div>
                    </details>
                </div>

            @if ($itemsByDay->isNotEmpty() && ! $itinerary->package)
                @include('partials.itinerary-stay-notices', [
                    'itinerary' => $itinerary,
                    'hasOvernight' => $itemsByDay->contains(fn ($rows) => $rows->contains('kind', 'overnight')),
                ])
                @php
                    // Too few places of the traveller's interests within the distance they chose: say why other places fill the days.
                    $shortfall = \App\Support\InterestShortfall::for($itinerary, $preference, $itinerary->items->where('kind', 'activity')->whereNotNull('destination_id'));
                @endphp
                @if ($shortfall)
                    <div class="itin-shortfall" role="note" data-interest-shortfall>
                        <span class="itin-shortfall__icon" aria-hidden="true"><x-icon name="compass" /></span>
                        <div class="itin-shortfall__text">
                            <strong>{{ \App\Support\InterestShortfall::headline($shortfall) }}</strong>
                            <span>{{ \App\Support\InterestShortfall::detail($shortfall) }}</span>
                        </div>
                        @if ($action = \App\Support\InterestShortfall::action($shortfall))
                            <a href="{{ route('plan.edit') }}" class="itin-shortfall__action">{{ $action }} <span aria-hidden="true">&rarr;</span></a>
                        @endif
                    </div>
                @endif
            @endif

            <div class="itin-layout">
                <div class="itin-main">
                    <h2 class="sr-only">Day-by-Day Travel Plan</h2>

                    @if ($itemsByDay->isEmpty())
                        <div class="empty-panel">
                            <div class="icon"><x-icon name="compass" /></div>
                            <h3>No itinerary items yet</h3>
                            <p>Try regenerating your itinerary above.</p>
                        </div>
                    @else
                        @php
                            // A day between the first and the last with no sightseeing at all: the catalogue ran out of
                            // places that fit the picks (a long trip, a narrow range). Say so instead of showing bare days.
                            $lastDay = $itemsByDay->keys()->max();
                            $freeDays = $itemsByDay->filter(fn ($items, $d) => $d !== 1 && $d !== $lastDay && $items->where('kind', 'activity')->isEmpty())->count();
                        @endphp
                        {{-- The "farther than the distance you asked for" banner was removed (10 Dec 2026): each such stop still carries its
                             own "Beyond your distance" tag in the timeline below. --}}

                        @if (! empty($provenance['interest_fit']) && ! $itinerary->package)
                            @php $fit = $provenance['interest_fit']; @endphp
                            <div class="itin-notice itin-notice--fit" id="interest-fit-notice" role="note" style="margin:0 0 16px; padding:12px 16px; border-radius:12px; background:#fff7e6; border:1px solid #f0c36d;">
                                <strong>Nothing in your range fully matches {{ collect($fit['missing'])->implode(', ') }}.</strong>
                                These are the closest available places, not an exact match for that interest.
                            </div>
                        @endif

                        @if (! empty($provenance['food_restrictions']) && ! $itinerary->package)
                            @php
                                $food = $provenance['food_restrictions'];
                                $fullMeals = max(0, $food['matched_meals'] - ($food['closest_meals'] ?? 0));
                                $closestMeals = $food['closest_meals'] ?? 0;
                                $askMeals = $food['ask_first_meals'] ?? 0;
                                $openMeals = max(0, $food['unmatched_meals'] - $askMeals);
                                $isDemo = $food['demo'] || config('food_restrictions.demo_mode') || config('food_restrictions.synthetic_dietary');
                            @endphp
                            {{-- Compact: the restrictions, how the meals came out, and whether the dietary data is synthetic. Each meal row
                                 says the rest (its own match, or "your choice" with alternatives). --}}
                            <section class="fr-notice" id="food-restrictions-notice" role="note" aria-labelledby="fr-notice-title">
                                <span class="fr-notice__icon" aria-hidden="true"><x-icon name="utensils" /></span>
                                <h3 class="fr-notice__title" id="fr-notice-title">Your food restrictions:</h3>
                                <div class="fr-row">
                                    @forelse ($food['mandatory'] as $label)
                                        <span class="fr-chip is-rule"><x-icon name="check" aria-hidden="true" />{{ $label }}</span>
                                    @empty
                                        @if ($food['other'] === [] && $food['flexible'] === [])
                                            <span class="fr-chip is-note">none that must be met</span>
                                        @endif
                                    @endforelse
                                    @foreach ($food['other'] as $label)
                                        <span class="fr-chip is-note" title="Kept as you wrote it; restaurants cannot be checked for it">{{ $label }} · note</span>
                                    @endforeach
                                    @foreach ($food['flexible'] as $label)
                                        <span class="fr-chip is-pref" title="A preference, not a rule">{{ $label }} · preference</span>
                                    @endforeach
                                    @if ($food['meals'] > 0 && $food['mandatory'] !== [])
                                        @if ($fullMeals > 0)
                                            <span class="fr-stat is-good" title="Meals at a restaurant that meets your restrictions and preferences"><strong>{{ $fullMeals }}</strong> full match</span>
                                        @endif
                                        @if ($closestMeals > 0)
                                            <span class="fr-stat is-close" title="Meets your restrictions; farther, or a different cuisine or budget than you asked"><strong>{{ $closestMeals }}</strong> closest option</span>
                                        @endif
                                        @if ($askMeals > 0)
                                            <span class="fr-stat is-open" title="A nearby restaurant to try. It is not confirmed for your restriction, so ask before you order"><strong>{{ $askMeals }}</strong> ask first</span>
                                        @endif
                                        @if ($openMeals > 0)
                                            <span class="fr-stat is-open" title="No restaurant is confirmed for this meal: nearby, not confirmed ones are listed with it"><strong>{{ $openMeals }}</strong> your choice</span>
                                        @endif
                                    @endif
                                    @if ($isDemo)
                                        @unless (\App\Support\DemoPresentation::hidesLabels())<span class="fr-demo" title="The dietary information shown is synthetic data">Synthetic data</span>@endunless
                                    @endif
                                </div>
                            </section>
                            <style>
                                .fr-notice { display: grid; grid-template-columns: auto 1fr; column-gap: 12px; row-gap: 6px; align-items: center; margin: 0 0 18px; padding: 12px 16px; border-radius: 14px; background: #f4faf4; border: 1px solid #b9dbbe; color: #1d2b20; }
                                .fr-notice__icon { grid-row: span 2; display: grid; place-items: center; width: 38px; height: 38px; border-radius: 11px; background: #0f6b3a; color: #fff; }
                                .fr-notice__icon svg { width: 19px; height: 19px; }
                                .fr-notice__title { margin: 0; font-size: .95rem; }
                                .fr-row { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
                                .fr-chip, .fr-stat, .fr-demo { display: inline-flex; align-items: center; gap: 4px; padding: 3px 10px; border-radius: 999px; font-size: .8rem; font-weight: 600; white-space: nowrap; }
                                .fr-chip { text-transform: capitalize; }
                                .fr-chip svg { width: 13px; height: 13px; }
                                .fr-chip.is-rule { background: #0f6b3a; color: #fff; }
                                .fr-chip.is-note { background: #ececec; color: #444; }
                                .fr-chip.is-pref { background: #e6effb; color: #1e4f8f; }
                                .fr-stat { background: #fff; border: 1px solid #d6e7d8; font-weight: 500; }
                                .fr-stat strong { font-weight: 700; }
                                .fr-stat.is-good strong { color: #0f6b3a; }
                                .fr-stat.is-close strong { color: #1e4f8f; }
                                .fr-stat.is-open { background: #fffaf0; border-color: #f0c36a; }
                                .fr-stat.is-open strong { color: #9a6400; }
                                .fr-demo { background: #fff1d6; border: 1px solid #f0c36a; color: #7a5200; font-weight: 700; }
                            </style>
                        @endif

                        @if (($provenance['range_capped_places'] ?? 0) > 0 && ! $itinerary->package)
                            <div class="itin-notice" role="note" style="margin:0 0 16px; padding:12px 16px; border-radius:12px; background:#fff7e6; border:1px solid #f0c36d;">
                                <strong>Some distant places were left out because they are too far for a single day. Choose 'Remote' to include them.</strong>
                            </div>
                        @endif

                        @if ($freeDays > 0 && ! $itinerary->package)
                            <div class="itin-notice" role="note" style="margin:0 0 16px; padding:12px 16px; border-radius:12px; background:#fff7e6; border:1px solid #f0c36d;">
                                <strong>{{ $freeDays }} {{ \Illuminate\Support\Str::plural('day', $freeDays) }} of this trip {{ $freeDays === 1 ? 'has' : 'have' }} no sightseeing planned.</strong>
                                We ran out of accredited places that fit your interests and range. Try adding interests, choosing a farther range, or planning fewer days.
                            </div>
                        @endif

                        {{-- A trip of two or more days with no overnight stay at all: no accommodation was DOT-accredited and open for these
                             dates, so none could be offered. Say so, instead of leaving "your accommodation" to look like a choice we made. --}}
                        @if ($itemsByDay->count() > 1 && ! $itinerary->package && ! $itemsByDay->contains(fn ($rows) => $rows->contains('kind', 'overnight')))
                            <div class="itin-notice" role="note" style="margin:0 0 16px; padding:12px 16px; border-radius:12px; background:#fff7e6; border:1px solid #f0c36d;">
                                <strong>No DOT-accredited accommodation is available for your trip.</strong>
                                We could not find an accredited place to stay that is open for your dates, so no stay is planned. Each day starts and ends
                                wherever you are staying. Check the <a href="{{ route('accommodations.index') }}">accommodation list</a> for the latest, or contact DOT Region XI.
                            </div>
                        @endif

                        @php
                            // Facts about days that are not obvious from the timeline: arrival/transfer day, late check-in, lunch not arranged.
                            $dayNotes = $itinerary->package ? [] : \App\Support\ItineraryDayNotes::forItinerary($itemsByDay, (int) $itinerary->total_days);
                            $dayNoteIcons = ['arrival_transfer' => 'info', 'late_checkin' => 'clock', 'lunch_not_arranged' => 'utensils'];
                        @endphp

                        @foreach ($itemsByDay as $day => $items)
                            @php
                                // Every place of the day, in order, deduped -- see
                                // Itinerary::routeStops(). Only the ones we hold
                                // coordinates for can be drawn on the inline map;
                                // the rest still travel to Google Maps by name.
                                $stops = $routeStops[$day] ?? [];
                                // Day 1 starts from the traveller's chosen start point (only when they gave one); later days are unchanged.
                                if ((int) $day === 1 && ! $itinerary->package) {
                                    $stops = \App\Models\Itinerary::withStartPoint($stops, $preference?->origin(), $preference?->startLabel());
                                } elseif ($dayStart = $itinerary->routeStart((int) $day)) {
                                    // Later days start from the stay of the night before; a package's first day from its meeting point.
                                    $stops = \App\Models\Itinerary::withStartPoint($stops, $dayStart, $dayStart['label']);
                                }
                                $plottable = array_values(array_filter(
                                    $stops,
                                    fn ($s) => $s['lat'] !== null && $s['lng'] !== null
                                ));
                                // Unique by name: the hotel legitimately appears twice
                                // in a day's route (leaving it, returning to it), but
                                // naming it twice in one sentence reads as a bug.
                                $unplottable = collect($stops)
                                    ->filter(fn ($s) => $s['lat'] === null || $s['lng'] === null)
                                    ->pluck('label')
                                    ->unique()
                                    ->values();
                                $mapsUrl = \App\Models\Itinerary::googleMapsUrl($stops);

                                $theme = data_get($itinerary->day_themes, 'days.'.$day);
                                $dayStops = $dayMeta[$day]['stops'];
                                $dayKm = $dayMeta[$day]['km'];
                                // Where the day is: its theme when there is one, otherwise the area most of its stops are in.
                                $dayArea = $items->where('kind', 'activity')
                                    ->map(fn ($row) => $row->destination?->region?->name)->filter()->countBy()->sortDesc()->keys()->first();
                                // The night's stay, for "back at your resort by evening".
                                $night = $items->firstWhere('kind', 'overnight');
                                $stayWord = $night?->accommodation
                                    ? (in_array(strtolower((string) $night->accommodation->type), ['resort', 'hotel', 'homestay', 'hostel', 'inn'], true) ? strtolower($night->accommodation->type) : 'stay')
                                    : null;
                                // When the day's first journey leaves: for a tour operator, the planned pick-up.
                                $pickupAt = $items->firstWhere('kind', 'travel')?->starts_at;
                                $dayDate = $preference?->start_date
                                    ? \Illuminate\Support\Carbon::parse($preference->start_date)->addDays($day - 1)->format('l, F j')
                                    : null;
                            @endphp

                            <section class="itin-day" id="itinerary-day-{{ $day }}" data-day-panel="{{ $day }}" aria-labelledby="itinerary-day-title-{{ $day }}">
                                <header class="itin-day__head">
                                    <div>
                                        <h3 id="itinerary-day-title-{{ $day }}">Day {{ $day }}@if ($theme && $theme['label']) <span>&middot; {{ $theme['label'] }}</span>@elseif ($dayArea) <span>&middot; {{ $dayArea }}</span>@endif</h3>
                                        <p class="itin-day__tag">
                                            @if ($dayDate){{ $dayDate }} &middot; @endif
                                            @if ($dayStops === 0 && $day !== 1 && $day !== $lastDay)Free day, no sightseeing planned
                                            @else{{ $dayStops }} {{ \Illuminate\Support\Str::plural('stop', $dayStops) }}@endif
                                            @if ($dayKm > 0) &middot; {{ rtrim(rtrim(number_format($dayKm, 1), '0'), '.') }} km {{ ! $itinerary->package && filled($transport) ? \App\Services\Recommendation\Travel\TransportMode::phrase($transport) : 'of travel' }} @endif
                                            @if ($stayWord) &middot; back at your {{ $stayWord }} by evening @endif
                                            @if ($theme && $theme['label'] && $theme['similarity'] !== null) &middot; these places are {{ $theme['similarity'] }}% alike @endif
                                        </p>
                                    </div>
                                </header>

                                @if ($plottable)
                                    <a href="#itinDayMapTitle" class="itin-mobile-map"><x-icon name="map-pin" /> View map</a>
                                @endif
                                @php $dayTravelMax = (int) $items->where('kind', 'travel')->sum('travel_max_minutes'); @endphp
                                @if (! $itinerary->package && $dayTravelMax > $longDayMinutes)
                                    <p class="itin-longday" role="note">
                                        <x-icon name="alert-triangle" />
                                        <span>@if ($dayTravelMax > \App\Support\ItineraryDayNotes::longDrivingMinutes())<strong>Long driving day.</strong> @endif This day has up to {{ $fmtMinutes($dayTravelMax) }} of travel {{ \App\Services\Recommendation\Travel\TransportMode::phrase($transport) }}.
                                        You can swap a stop below, or change how you travel in <a href="{{ route('plan.edit') }}">your preferences</a>.</span>
                                    </p>
                                @endif

                                @foreach ($dayNotes[$day] ?? [] as $note)
                                    <p class="itin-longday" role="note" data-day-note="{{ $note['type'] }}">
                                        <x-icon name="{{ $dayNoteIcons[$note['type']] ?? 'info' }}" />
                                        <span>{{ $note['text'] }}</span>
                                    </p>
                                @endforeach

                                @php
                                    // Dinner at the place you sleep, followed by the night there: one card, "Dinner & overnight stay".
                                    $rows = $items->values();
                                    $stayAfterDinner = [];
                                    foreach ($rows as $i => $row) {
                                        $following = $rows[$i + 1] ?? null;
                                        if ($row->kind === 'meal' && $row->accommodation_id && $following?->kind === 'overnight'
                                            && $following->accommodation_id === $row->accommodation_id && str_starts_with(strtolower($row->title), 'dinner')) {
                                            $stayAfterDinner[$row->id] = $following;
                                        }
                                    }
                                    $mergedNights = collect($stayAfterDinner)->pluck('id')->all();
                                    // Hotel advice for an arrival before dawn belongs to the arrival rest row of Day 1 only.
                                    $arrivalClock = $rows->firstWhere('kind', 'baseline')?->starts_at;
                                    $arrivalRestId = (int) $day === 1 && ! $itinerary->package && ($earlyArrival ?? null)
                                        ? $rows->first(fn ($row) => $row->kind === 'free' && $row->starts_at === $arrivalClock)?->id
                                        : null;
                                    // The pick-up happens when the day's first journey leaves, so it sits just above that journey
                                    // (after any breakfast before it). A day with no journey shows it above its first row.
                                    $pickupBeforeId = $rows->firstWhere('kind', 'travel')?->id
                                        ?? $rows->first(fn ($row) => $row->kind !== 'baseline')?->id;
                                @endphp
                                <div class="tl">
                                    @foreach ($rows as $item)
                                        @continue(in_array($item->id, $mergedNights, true))
                                        @if ($byOperator && $item->id === $pickupBeforeId)
                                            @include('partials.itinerary-pickup-row', ['at' => $pickupAt, 'transport' => $transport])
                                        @endif
                                        @include('partials.itinerary-timeline-row', ['fromPackage' => (bool) $itinerary->package, 'alternatives' => collect(data_get($itinerary->stay_plan, 'notices', []))->where('type', 'suggested_alternative')->keyBy('destination_id')->all(), 'beyondKm' => collect($provenance['beyond_distance']['stops'] ?? [])->pluck('km', 'id')->all(), 'item' => $item, 'swap' => $swap, 'ideas' => ($ideas ?? [])[$item->id] ?? [], 'preference' => $preference, 'stay' => $stayAfterDinner[$item->id] ?? null, 'stayNights' => $stayNights, 'arrivalRest' => $item->id === $arrivalRestId ? $earlyArrival : null])
                                    @endforeach
                                </div>

                                @if ($stops)
                                    @if (count($plottable) >= 2)
                                        {{-- Data only: the single MapLibre view consumes the same routing results. --}}
                                        <div class="itin-route-data" data-day-route hidden>
                                            @include('partials.route-map', ['stops' => $plottable, 'mapId' => 'route-day-'.$day])
                                        </div>
                                    @endif

                                    {{-- Say which stops the inline map is missing rather than
                                         quietly drawing an incomplete day. --}}
                                    @if ($unplottable->isNotEmpty())
                                        <p class="sub day-unmapped">
                                            Not shown on the map &mdash; we don't hold coordinates for
                                            {{ $unplottable->join(', ', ' and ') }}.
                                            The Google Maps link includes {{ $unplottable->count() === 1 ? 'it' : 'them' }}.
                                        </p>
                                    @endif
                                @endif
                            </section>
                        @endforeach
                    @endif
                </div>

                @include('partials.itinerary-aside', ['itinerary' => $itinerary, 'preference' => $preference, 'routeStops' => $routeStops, 'dayMeta' => $dayMeta, 'operators' => $operators ?? collect()])
            </div>

            <div class="itinerary-extras">
            @unless ($itinerary->package)
            <section class="itinerary-refine" aria-label="Adjust your itinerary">
                <div class="itinerary-refine-copy">
                    <h2>Your itinerary, your way</h2>
                    <p class="itinerary-refine-note" id="regenerate-note">Get a new mix of places with the same preferences.</p>
                    {{-- Honest about the one thing Regenerate can do beyond that: see the location script at the bottom of this page. --}}
                    <p class="itinerary-refine-note itinerary-refine-note--location"><x-icon name="locate" aria-hidden="true" /> If you share your location, the new plan starts from where you are.</p>
                </div>
                <div class="itinerary-refine-actions">
                    <form method="POST" action="{{ route('plan.regenerate') }}" id="regenerate-form">
                        @csrf
                        <input type="hidden" name="lat" id="regenerate-lat">
                        <input type="hidden" name="lng" id="regenerate-lng">
                        <button type="submit" class="btn btn-primary" aria-describedby="regenerate-note"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M20 7v5h-5M20 12a8 8 0 1 0-2 5"/></svg> Regenerate itinerary</button>
                    </form>
                </div>
            </section>
            @php $otherPlaces = $otherPlaces ?? []; @endphp
            <div class="panel itinerary-support-panel">
                <div class="panel-head">
                    <div>
                        @if ($otherPlaces !== [])
                            <h2 id="itinerary-recommendations">Other places that fit you</h2>
                            <p>Good matches for your interests that didn't make it into your days.</p>
                        @else
                            <h2 id="itinerary-recommendations">Places that fit you</h2>
                            <p>Ranked by your interests first, then by score. Places marked “In your plan” are already in your days.</p>
                        @endif
                    </div>
                </div>
                <div class="panel-body">
                    @if ($otherPlaces !== [])
                        {{-- Each place names the stop it would replace. The swap rebuilds the whole schedule, so the new place may land on another day; the toast says what changed. --}}
                        <ul class="other-places">
                            @foreach ($otherPlaces as $other)
                                @php
                                    $otherPhoto = $other['destination']->coverPhoto();
                                    $otherPhoto = $otherPhoto && ! str_ends_with(strtolower($otherPhoto->path), '.svg') ? $otherPhoto : null;
                                    $otherTown = collect(explode(',', (string) $other['destination']->location))->map(fn ($part) => trim($part))
                                        ->reject(fn ($part) => $part === '' || strcasecmp($part, 'Philippines') === 0 || preg_match('/^\d+$/', $part))->last();
                                @endphp
                                <li class="other-place">
                                    <a class="other-place__photo" href="{{ route('destinations.show', $other['destination']) }}" tabindex="-1" aria-hidden="true">
                                        @if ($otherPhoto)
                                            <img src="{{ $otherPhoto->url() }}" alt="" loading="lazy" decoding="async">
                                        @else
                                            <img src="{{ $other['destination']->posterUrl() }}" alt="" loading="lazy" decoding="async">
                                        @endif
                                    </a>
                                    <div class="other-place__info">
                                        <a class="other-place__name" href="{{ route('destinations.show', $other['destination']) }}">{{ \App\Support\SampleData::displayName($other['destination']->name) }}</a>
                                        @if ($other['matched'] !== [])
                                            <p class="other-place__meta"><x-icon name="heart" /> Matches: {{ implode(', ', $other['matched']) }}</p>
                                        @endif
                                        @if (filled($otherTown))
                                            <p class="other-place__meta"><x-icon name="map-pin" /> {{ $otherTown }}</p>
                                        @endif
                                        @if ($other['original'])
                                            <p class="other-place__meta other-place__replaces"><x-icon name="swap" /> Instead of {{ \App\Support\SampleData::displayName($other['original']->name) }} · Day {{ $other['day'] }}</p>
                                        @endif
                                    </div>
                                    @if ($other['original'])
                                    <form method="POST" action="{{ route('plan.swap') }}" class="other-place__swap">
                                        @csrf
                                        <input type="hidden" name="original_id" value="{{ $other['original']->id }}">
                                        <input type="hidden" name="replacement_id" value="{{ $other['destination']->id }}">
                                        <button type="submit" class="btn btn-outline other-place__btn" aria-label="Swap {{ \App\Support\SampleData::displayName($other['destination']->name) }} in instead of {{ \App\Support\SampleData::displayName($other['original']->name) }}"><x-icon name="swap" /><span>Swap in<span class="other-place__btn-for"> for {{ \App\Support\SampleData::displayName($other['original']->name) }} (Day {{ $other['day'] }})</span></span></button>
                                    </form>
                                    @else
                                        <div class="other-place__swap"><a class="btn btn-outline other-place__btn" href="{{ route('destinations.show', $other['destination']) }}">View</a></div>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    {{-- The ranking itself (the Destination Recommendation Score), kept for anyone who wants the numbers. --}}
                    <div class="itinerary-matches{{ $otherPlaces !== [] ? ' itinerary-matches--folded' : '' }}">
                    <ul class="match-list">
                        @foreach ($topMatches as $match)
                            @php $tier = $match->match_score >= 3.5 ? 'strong' : 'fair'; @endphp
                            <li class="match-row{{ $otherPlaces !== [] || $loop->index >= 3 ? ' match-row--more' : '' }}">
                                <span class="match-rank">{{ $match->rank }}</span>
                                <div class="match-info">
                                    <a href="{{ route('destinations.show', $match->destination) }}">{{ \App\Support\SampleData::displayName($match->destination->name) }}</a>
                                    @if (in_array((int) $match->destination_id, $plannedDestinationIds, true))<span class="match-in-plan">In your plan</span>@endif
                                    @if (app(\App\Support\SampleData::class)->isSample($match->destination))<x-sample-tag label="Sample data" title="Sample data, not DOT-verified: this place's accreditation number is a placeholder, not an official DOT number." />@endif
                                    <div class="match-bar-track">
                                        <div class="match-bar-fill match-bar-fill--{{ $tier }}" style="width: {{ min(100, max(0, $match->match_score / 5 * 100)) }}%;"></div>
                                    </div>
                                </div>
                                {{-- A word first ("Strong match"), the score beside it for anyone who wants the number. --}}
                                <span class="match-score"><span class="match-score__word">{{ $tier === 'strong' ? 'Strong match' : 'Fair match' }}</span> <span class="sr-only">Match Score: </span><small>{{ number_format($match->match_score, 2) }} / 5.00</small></span>
                            </li>
                        @endforeach
                    </ul>
                    @if ($otherPlaces !== [] || $topMatches->count() > 3)
                        <details class="itinerary-more-matches">
                            <summary><span>{{ $otherPlaces !== [] ? 'See how all '.$topMatches->count().' places scored' : 'See all '.$topMatches->count().' matches' }}</span><span class="itinerary-disclosure-chevron" aria-hidden="true"></span></summary>
                        </details>
                    @endif
                    </div>
                </div>
            </div>
            @endunless

            @if ($packageCoords)
                {{--
                    Directions only -- never reorders, reschedules, or
                    resends this package through any recommendation or ML
                    step. Gated on the package actually having coordinates
                    (like every other proximity feature in this codebase,
                    e.g. partials/map-embed) rather than guessing a location
                    from its free-text region string.
                --}}
                <div class="panel">
                    <div class="panel-head">
                        <div>
                            <h2>Getting to the meeting point</h2>
                            <p>Get directions to {{ $itinerary->package->meeting_point ?: $itinerary->package->name }} from wherever your trip begins. This only sets up navigation &mdash; it doesn't change the package's itinerary.</p>
                        </div>
                    </div>
                    <div class="panel-body">
                        <div class="package-nav">
                            <input type="text" id="package-nav-origin" class="package-nav__input"
                                   placeholder="Hotel, airport, or address (optional)">
                            <div class="package-nav__actions">
                                <button type="button" class="btn btn-outline" id="package-nav-locate">Use my current location</button>
                                <a href="#" target="_blank" rel="noopener noreferrer" class="btn btn-primary" id="package-nav-open">Open Navigation</a>
                            </div>
                        </div>
                    </div>
                </div>
            @endif

            @if ($itinerary->package)
            <div class="panel">
                <div class="panel-head">
                    <div>
                        <h2>How This Plan Was Built</h2>
                        <p>This one isn't generated.</p>
                    </div>
                </div>
                <div class="panel-body">
                    <p class="sub">
                        This itinerary is the day-by-day schedule
                        <a href="{{ route('packages.show', $itinerary->package) }}">{{ $itinerary->package->name }}</a>'s
                        provider published for this package, copied here as-is &mdash; no recommendation
                        algorithm ranked or reordered any of it. Want a plan built around your own
                        preferences instead? <a href="{{ route('plan.edit') }}">Start the trip planner</a>.
                    </p>
                    <p class="sub" style="margin-top:14px;">
                        This is a recommended plan, not a booking. It performs no reservation or payment,
                        and it is yours to change to fit your time, budget and pace.
                    </p>
                </div>
            </div>
            @else
            <div class="panel itinerary-support-panel">
                <div class="panel-head">
                    <div>
                        <h2>How your plan was built</h2>
                        <ul class="itinerary-method-list">
                            <li><x-icon name="heart" aria-hidden="true" /> <span>Matched to your interests, with nearby stops on the same day.</span></li>
                            <li><x-icon name="clock" aria-hidden="true" /> <span>Travel times are estimates{{ $preference->transport_pref ? ' for '.\App\Services\Recommendation\Travel\TransportMode::label($preference->transport_pref) : '' }}. Check opening hours before you go.</span></li>
                            @if ($provenance['range_widened'])
                                <li class="is-notice"><x-icon name="info" aria-hidden="true" /> <span>We widened your travel range from {{ $rangeTierLabels[$provenance['range_requested']] ?? $provenance['range_requested'] }} to {{ $rangeTierLabels[$provenance['range_tier_used']] ?? $provenance['range_tier_used'] }} to find enough stops, so some places may be farther than you asked.</span></li>
                            @endif
                        </ul>
                    </div>
                </div>
            </div>
            @endif

            </div>
            <section class="itinerary-feedback" aria-labelledby="itinerary-feedback-title">
                <img src="{{ asset('images/davo-survey-v2.webp') }}" alt="" width="128" height="154" loading="lazy">
                <div>
                    <h2 id="itinerary-feedback-title">How was your Davao adventure?</h2>
                    @php $surveyOpens = \App\Support\ExitSurveyWindow::opensOn($preference); @endphp
                    @if (\App\Support\ExitSurveyWindow::isOpen($preference))
                        <p>After your trip, share your experience to help improve future recommendations.</p>
                        <a href="{{ route('exit-survey.create') }}" class="btn btn-primary">Share feedback</a>
                    @else
                        {{-- The survey records real visits, so it opens on the last day of the trip (ExitSurveyWindow). --}}
                        <p data-survey-opens>Come back on the last day of your trip, <strong>{{ \App\Support\ExitSurveyWindow::label($surveyOpens) }}</strong>, to share your experience and help improve future recommendations.</p>
                    @endif
                    <p class="itinerary-feedback-note">Optional &middot; About 2 minutes</p>
                </div>
            </section>
            <p class="itinerary-plan-note">This itinerary is a suggested plan. No reservations or payments are made.</p>
        </div>
    </div>
</div>

@unless ($itinerary->package)
    {{--
        A hidden-by-default explainer, not a permanent panel: the tourist sees
        the itinerary first, and only reaches this if they click "How was
        this itinerary created?" above. Structurally a sibling of .dash-shell
        (same reasoning as partials/header.blade.php's .mobile-menu) so it is
        never clipped or repositioned by an ancestor's own layout.
    --}}
    <div class="info-modal-overlay" id="itineraryExplainerOverlay"></div>
    <div class="info-modal" id="itineraryExplainerModal" role="dialog" aria-modal="true" aria-labelledby="itineraryExplainerTitle" inert>
        <div class="info-modal__card">
            <div class="info-modal__head">
                <h3 id="itineraryExplainerTitle">How was your itinerary created?</h3>
                <button type="button" class="info-modal__close" id="itineraryExplainerClose" aria-label="Close">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><line x1="6" y1="6" x2="18" y2="18"/><line x1="18" y1="6" x2="6" y2="18"/></svg>
                </button>
            </div>
            <div class="info-modal__body">
                <p>Your itinerary is personalized using several recommendation and planning methods:</p>

                <ul class="explainer-list">
                    <li>
                        <span class="explainer-emoji" aria-hidden="true">🎯</span>
                        <div>
                            <strong>Personalized recommendations</strong>
                            <p>Destinations are ranked based on how well they match your travel preferences.</p>
                        </div>
                    </li>
                    <li>
                        <span class="explainer-emoji" aria-hidden="true">🔗</span>
                        <div>
                            <strong>Travel patterns</strong>
                            <p>The system identifies destinations and establishments that travelers commonly visit together.</p>
                        </div>
                    </li>
                    <li>
                        <span class="explainer-emoji" aria-hidden="true">📍</span>
                        <div>
                            <strong>Route planning</strong>
                            <p>Stops are arranged based on geographic proximity to create a practical travel sequence.</p>
                        </div>
                    </li>
                    <li>
                        <span class="explainer-emoji" aria-hidden="true">🕐</span>
                        <div>
                            <strong>Schedule planning</strong>
                            <p>The system assigns estimated travel, activity, meal, rest, and departure times to create your day-by-day schedule.</p>
                        </div>
                    </li>
                </ul>

                <details class="explainer-technical">
                    <summary>View technical details</summary>
                    <div class="explainer-technical__body">
                        <dl class="explainer-technical-list">
                            <div>
                                <dt>Content-Based Recommendation</dt>
                                <dd>Ranks destinations according to the tourist's stated preferences.</dd>
                            </div>
                            <div>
                                <dt>Apriori Association Rules</dt>
                                <dd>Identifies complementary destinations and establishments based on observed co-visitation patterns.</dd>
                            </div>
                            <div>
                                <dt>Haversine Distance + Nearest-Neighbor Heuristic</dt>
                                <dd>Creates the geographic travel sequence.</dd>
                            </div>
                            <div>
                                <dt>Schedule Builder</dt>
                                <dd>Converts the resulting itinerary structure into practical arrival, activity, meal, travel, rest, and departure times.</dd>
                            </div>
                        </dl>
                    </div>
                </details>
            </div>
        </div>
    </div>
@endunless

<script src="{{ asset('js/itinerary-swap.js') }}?v={{ filemtime(public_path('js/itinerary-swap.js')) }}" defer></script>
<script src="{{ asset('js/itinerary-pairing.js') }}?v={{ filemtime(public_path('js/itinerary-pairing.js')) }}" defer></script>
<script src="{{ asset('js/itinerary-ideas.js') }}?v={{ filemtime(public_path('js/itinerary-ideas.js')) }}" defer></script>
@include('partials.map-library')
<script src="{{ asset('js/itinerary-vector-map.js') }}?v={{ filemtime(public_path('js/itinerary-vector-map.js')) }}" defer></script>
<script src="{{ asset('js/itinerary-days.js') }}?v={{ filemtime(public_path('js/itinerary-days.js')) }}" defer></script>
<script src="{{ asset('js/itinerary-editorial.js') }}?v={{ filemtime(public_path('js/itinerary-editorial.js')) }}" defer></script>
<script src="{{ asset('js/early-arrival-stays.js') }}?v={{ filemtime(public_path('js/early-arrival-stays.js')) }}" defer></script>
<script>
    /*
     * Regenerating takes a fresh position if the traveller allows it, so a plan
     * rebuilt part-way through a trip is sequenced from where they are now
     * rather than where they started. Every failure path still submits: a
     * refused or unavailable location falls back to the saved starting point,
     * never to a blocked button.
     */
    document.getElementById('regenerate-form')?.addEventListener('submit', function (e) {
        if (!navigator.geolocation) return;
        e.preventDefault();
        const form = this;
        navigator.geolocation.getCurrentPosition(
            function (pos) {
                // Coarsened here as well as server-side; see
                // TripPlannerController::applyOrigin.
                document.getElementById('regenerate-lat').value = pos.coords.latitude.toFixed(3);
                document.getElementById('regenerate-lng').value = pos.coords.longitude.toFixed(3);
                form.submit();
            },
            function () { form.submit(); },
            { timeout: 8000, maximumAge: 300000 }
        );
    });

    /*
     * "How was this itinerary created?" explainer -- same inert/overlay/Escape
     * pattern as partials/header.blade.php's mobile menu, just a centered
     * dialog instead of a slide-in drawer. Guarded on the trigger existing
     * since a package itinerary renders none of this markup at all.
     */
    (function () {
        var openBtn = document.getElementById('itineraryExplainerOpen');
        var modal = document.getElementById('itineraryExplainerModal');
        var overlay = document.getElementById('itineraryExplainerOverlay');
        var closeBtn = document.getElementById('itineraryExplainerClose');
        if (!openBtn || !modal || !overlay || !closeBtn) return;

        var open = function () {
            modal.classList.add('open');
            overlay.classList.add('open');
            document.body.classList.add('info-modal-open');
            modal.removeAttribute('inert');
            openBtn.setAttribute('aria-expanded', 'true');
            closeBtn.focus();
        };

        var close = function () {
            modal.classList.remove('open');
            overlay.classList.remove('open');
            document.body.classList.remove('info-modal-open');
            modal.setAttribute('inert', '');
            openBtn.setAttribute('aria-expanded', 'false');
            openBtn.focus();
        };

        openBtn.addEventListener('click', open);
        closeBtn.addEventListener('click', close);
        overlay.addEventListener('click', close);
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && modal.classList.contains('open')) close();
        });
    })();

    /*
     * "Starting Point" navigation widget for an adopted package (see the
     * Starting Point panel above). Entirely client-side: nothing here reads
     * from or writes to the package, the itinerary, or any server route --
     * it only ever builds a Google Maps directions link, so there is no way
     * for this to reorder, reschedule, or resend the package through the
     * recommendation/ML pipeline. Guarded on the button existing since it
     * only renders when the package has real coordinates.
     */
    (function () {
        var openLink = document.getElementById('package-nav-open');
        var locateBtn = document.getElementById('package-nav-locate');
        var originInput = document.getElementById('package-nav-origin');
        if (!openLink || !locateBtn || !originInput) return;

        var destination = @json($packageCoords ? $packageCoords['lat'].','.$packageCoords['lng'] : null);
        var originCoords = null;

        function mapsUrl() {
            var params = 'api=1&destination=' + encodeURIComponent(destination);
            var typed = originInput.value.trim();
            if (originCoords) {
                params += '&origin=' + encodeURIComponent(originCoords);
            } else if (typed) {
                params += '&origin=' + encodeURIComponent(typed);
            }
            // No origin at all is intentional, not an oversight: Google Maps
            // falls back to the visitor's current location on its own end.
            return 'https://www.google.com/maps/dir/?' + params;
        }

        function refreshHref() {
            openLink.href = mapsUrl();
        }

        originInput.addEventListener('input', function () {
            originCoords = null;
            refreshHref();
        });

        locateBtn.addEventListener('click', function () {
            if (!navigator.geolocation) return;
            locateBtn.disabled = true;
            locateBtn.textContent = 'Locating…';
            navigator.geolocation.getCurrentPosition(
                function (pos) {
                    originCoords = pos.coords.latitude + ',' + pos.coords.longitude;
                    originInput.value = 'Your current location';
                    locateBtn.disabled = false;
                    locateBtn.textContent = 'Use my current location';
                    refreshHref();
                },
                function () {
                    locateBtn.disabled = false;
                    locateBtn.textContent = 'Use my current location';
                },
                { timeout: 8000, maximumAge: 300000 }
            );
        });

        refreshHref();
    })();
</script>
@endsection
