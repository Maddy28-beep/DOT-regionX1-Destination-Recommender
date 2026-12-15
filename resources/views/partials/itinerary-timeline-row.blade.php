{{--
    One row of a day's timeline on the itinerary page: the time on the left, a dot on the rail, and then
    either a card (a stop, a meal, the night's stay), a slim line (arrival, departure) or a small
    connector (the journey between two places).

    A stop's card shows its photo (or the poster illustration when there is none), its name, what you do
    there, how long to plan for, and its opening hours when they are written as a plain daily schedule.
    Nothing here is made up: every line comes from the schedule row or the listing it points at.

    $item   an ItineraryItem (listing, photos and region already loaded)
    $swap   the swap data from the controller
    $preference  the preference the plan was built from (optional): names the way of travelling on each journey and
            whether a resort stay matches the setting asked for
    $stay   the overnight row that follows when this row is dinner at the place the traveller sleeps: the two are shown as
            one card, "Dinner & overnight stay" (optional)
    $ideas  optional souvenir ideas for this row (only Day 1's "Free time until dinner" has any); see FreeTimeIdeas.
            They are suggestions beside the schedule, never rows of it: no time, nothing booked.
--}}
@php
    // A meal with no confirmed restaurant may name one to try; its card says "Ask first".
    $askFirst = $item->kind === 'meal' ? $item->suggestedPlace() : null;
    $listing = $item->listing() ?? $askFirst;
    $route = match (true) {
        $item->destination_id || $askFirst instanceof \App\Models\Destination => 'destinations.show',
        $item->accommodation_id || $askFirst instanceof \App\Models\Accommodation => 'accommodations.show',
        $item->restaurant_id || $askFirst => 'restaurants.show',
        (bool) $item->souvenir_center_id => 'souvenir-centers.show',
        default => null,
    };

    $kind = $item->kind;
    $start = filled($item->starts_at) ? \Illuminate\Support\Carbon::parse($item->starts_at) : null;
    $end = filled($item->ends_at) ? \Illuminate\Support\Carbon::parse($item->ends_at) : null;

    $isCard = $listing && in_array($kind, ['activity', 'meal', 'overnight'], true);
    $saveSegment = $listing ? \App\Http\Controllers\SavedListingController::segmentFor($listing) : null;
    $merged = ($stay ?? null) !== null && $kind === 'meal';

    // The photo, unless it is only the seeded placeholder drawing.
    $photo = $listing?->coverPhoto();
    $realPhoto = $photo && ! str_ends_with(strtolower($photo->path), '.svg') ? $photo : null;

    // A card whose place is sample data says so in its accreditation line below ("Sample data, not DOT-verified"),
    // not in a second boxed tag beside the name. (The name is shown without its " [SAMPLE]" suffix.)
    // Provenance comes from SampleData, never from the is_accredited eligibility flag alone: a sample is
    // "Sample data, not DOT-verified" even though the flag is set.

    // The card's accreditation line, in the project's three provenance states (G2 completed under
    // explicit authorization, minimum presentation logic only): SampleData::status() is the rule -
    // a genuine non-placeholder record with a number is official, records that are all placeholders
    // are sample, and anything else (no record, or no genuine number) is unverified. The
    // is_accredited eligibility flag never decides this line.
    $accreditationLabel = $listing ? match (app(\App\Support\SampleData::class)->status($listing)) {
        \App\Support\SampleData::SAMPLE => 'Sample data, not DOT-verified',
        \App\Support\SampleData::OFFICIAL => 'DOT accreditation listed',
        default => 'DOT accreditation not verified',
    } : null;
    $accreditationOk = $listing && app(\App\Support\SampleData::class)->status($listing) === \App\Support\SampleData::OFFICIAL;
    if ($listing && ! $accreditationOk && \App\Support\DemoPresentation::hidesLabels()) {
        $accreditationLabel = \App\Support\SampleData::label(app(\App\Support\SampleData::class)->status($listing));   // the (i) mark only, in two words
    }

    $hours = $listing && filled($listing->hours ?? null) && \App\Support\OpeningHours::windows($listing->hours) !== null
        ? $listing->hours
        : null;

    // How they said they would travel, shown on each journey. Nothing is shown when they did not say.
    $transport = $preference?->transport_pref ?? null;
    $transportIcon = match (true) {
        \App\Services\Recommendation\Travel\TransportMode::isTourOperator($transport) => 'van',
        $transport === \App\Services\Recommendation\Travel\TransportMode::JEEP => 'bus',
        $transport === \App\Services\Recommendation\Travel\TransportMode::RENTAL_CAR => 'key',
        default => 'car',
    };

    // A resort stay's settings, and whether they include the one the traveller asked for.
    $isStay = $kind === 'overnight' || $merged;
    $stayTags = $isStay && $listing instanceof \App\Models\Accommodation ? $listing->resortSettingList() : [];
    if ($isStay && $listing instanceof \App\Models\Accommodation && $listing->type === 'Beach Resort' && ! in_array('Beach', $stayTags, true)) {
        array_unshift($stayTags, 'Beach');
    }
    $askedSetting = ($preference?->accommodation_pref ?? null) === 'Resort' ? ($preference->resort_setting ?? null) : null;
    $stayMatches = $askedSetting && in_array($askedSetting, $stayTags, true);

    // "Nature walks and leisure activities — Malagos Garden Resort": the name is the card's title, the rest is what you do.
    $what = $item->title;
    if ($listing && str_contains($what, ' — '.$listing->name)) {
        $what = trim(str_replace(' — '.$listing->name, '', $what));
    }

    $icon = match ($kind) {
        'baseline', 'departure' => 'map-pin',
        'overnight' => 'moon',
        'meal' => 'utensils',
        'travel' => 'car',
        'free' => 'clock',
        default => 'compass',
    };
@endphp

<div class="tl-row tl-row--{{ $kind }}">
    <div class="tl-time">
        @if ($kind !== 'travel' && $start)
            <strong>{{ $start->format('g:i A') }}</strong>
            @if ($end)<span>to {{ $end->format('g:i A') }}</span>@endif
        @endif
    </div>

    <div class="tl-rail" aria-hidden="true">
        <span class="tl-dot"></span>
    </div>

    <div class="tl-content">
        @if ($kind === 'travel')
            {{-- "15 min · 1.4 km": the way of travelling is the icon, the destination is the next card. --}}
            <p class="tl-travel">
                <x-icon :name="$transportIcon" />
                <span class="sr-only">{{ \App\Support\SampleData::displayName($item->title) }}: </span>
                <span>{{ $item->travelBrief() }}</span>
            </p>
        @elseif ($isCard)
            <article class="tl-card tl-card--{{ $kind }}">
                <div class="tl-card__media">
                    {{-- As on the listing cards: the DOT medal on the photo for a place with a genuine DOT record, a small gray "i" for any other.
                         The words are in the tooltip and the accessible name. --}}
                    @if ($listing && $accreditationLabel && ($isStay || in_array($kind, ['activity', 'meal'], true)))
                        @if ($accreditationOk)
                            <span class="tl-card__mark is-official" tabindex="0" role="img" aria-label="{{ $accreditationLabel }}" title="{{ $accreditationLabel }}"><img src="{{ asset('images/dot-accredited-badge.webp') }}" alt="" width="30" height="30" loading="lazy" decoding="async"></span>
                        @else
                            <span class="tl-card__mark is-other" tabindex="0" role="img" aria-label="{{ $accreditationLabel }}" title="{{ $accreditationLabel }}"><x-icon name="info" aria-hidden="true" /></span>
                        @endif
                    @endif
                    @if ($realPhoto)
                        <img src="{{ $realPhoto->url() }}" alt="" loading="lazy" decoding="async">
                        @if ($realPhoto->isIllustration())
                            <span class="photo-illustration-tag photo-illustration-tag--card">Illustration</span>
                        @endif
                    @elseif ($kind === 'activity' && method_exists($listing, 'posterScene'))
                        @include('partials.poster-illustration', ['scene' => $listing->posterScene()])
                    @else
                        <span class="tl-card__icon"><x-icon :name="$icon" /></span>
                    @endif
                </div>

                <div class="tl-card__body">
                    @php
                        // The small line above the name: what kind of place a stop is, or which meal / night this is.
                        $label = match (true) {
                            $merged => 'Dinner & overnight stay',
                            $kind === 'overnight' => $item->title,
                            $kind === 'meal' => trim(\Illuminate\Support\Str::before($item->title, ' — ')),
                            $kind === 'activity' && $item->destination_id => $listing->type ?? null,
                            default => null,
                        };
                        // A stay's kind of place sits in this line too ("Overnight stay · Hotel"), not on a line of its own.
                        if ($isStay && $listing instanceof \App\Models\Accommodation && filled($listing->type) && filled($label)) {
                            $label .= ' · '.$listing->type;
                        }
                        // A restaurant's cuisine goes in the same line ("Lunch · Filipino & International").
                        $isRestaurantMeal = $kind === 'meal' && ! $merged && $listing instanceof \App\Models\Restaurant;
                        if ($isRestaurantMeal && filled($listing->cuisine_type) && filled($label)) {
                            $label .= ' · '.$listing->cuisine_type;
                        }
                        // Only what the listing records: a part with no data is left out, never "N/A".
                        // The town only (the last part of the address), not the full street address.
                        $placeTown = $listing ? collect(explode(',', (string) $listing->location))->map(fn ($part) => trim($part))
                            ->reject(fn ($part) => $part === '' || strcasecmp($part, 'Philippines') === 0 || preg_match('/^\d+$/', $part))->last() : null;
                        $placeRating = $listing && (float) $listing->rating > 0 ? number_format((float) $listing->rating, 1) : null;
                        $placeReviews = $listing ? (int) $listing->review_count : 0;
                    @endphp
                    @if (filled($label))<p class="tl-card__label">{{ $label }}</p>@endif
                    @if ($kind === 'activity' && ! $item->destination_id)
                        {{-- The souvenir stop has no name in its title, so the shop is named as the subject. --}}
                        <h4>{{ \App\Support\SampleData::displayName($item->title) }}</h4>
                        <p class="tl-card__what"><a href="{{ route($route, $listing) }}">{{ $listing->displayName() }}</a></p>
                        <x-provenance-badge :ok="$accreditationOk" :label="$accreditationLabel" />
                    @elseif ($kind === 'activity')
                        <h4>
                            <a href="{{ route($route, $listing) }}">{{ $listing->displayName() }}</a>
                            
                        </h4>
                        @if ($item->destination_id)
                            <x-provenance-badge :ok="$accreditationOk" :label="$accreditationLabel" />
                        @endif
                        <p class="tl-card__what">{{ $what }}</p>
                    @elseif ($isStay && $route)
                        {{-- The night's stay is named, like every other stop, instead of only "Overnight stay". --}}
                        <h4><a href="{{ route($route, $listing) }}">{{ $listing->displayName() }}</a></h4>
                        <x-provenance-badge :ok="$accreditationOk" :label="$accreditationLabel" />
                        @if ($listing instanceof \App\Models\Accommodation)
                            @php
                                $stayCheckIn = filled($listing->check_in) ? \Illuminate\Support\Carbon::parse($listing->check_in)->format('g:i A') : null;
                                $stayRate = $listing->nightlyPricing();
                                $stayNight = ($stayNights ?? [])[($stay ?? $item)->id] ?? null;
                            @endphp
                            @include('partials.itinerary-place-line')
                            {{-- A tour package already has the room in its price, or says it does not. --}}
                            @php $stayRate = ($fromPackage ?? false) ? null : $stayRate; @endphp
                            @if ($stayCheckIn || filled($stayRate['amount'] ?? null))
                                <p class="tl-card__meta">
                                    @if ($stayCheckIn)<x-icon name="key" /> Check-in {{ $stayCheckIn }}@endif
                                    @if ($stayCheckIn && filled($stayRate['amount'] ?? null)) &middot; @endif
                                    @if (filled($stayRate['amount'] ?? null))<x-icon name="wallet" /> About &#8369;{{ $stayRate['amount'] }} a night @endif
                                </p>
                            @endif
                            @if ($stayNight && $stayNight[1] > 1)
                                <p class="tl-card__meta tl-card__night-count">Night {{ $stayNight[0] }} of {{ $stayNight[1] }} here</p>
                            @endif
                        @endif
                        @if ($merged)
                            <p class="tl-card__what"><x-icon name="building" /> Dinner {{ $start?->format('g:i A') }} &middot; check in for the night</p>
                        @endif
                        @if ($stayTags !== [] || $stayMatches)
                            <p class="tl-card__tags">
                                @if ($stayMatches)<span class="tl-tag tl-tag--match"><x-icon name="check" /> Matches your choice</span>@endif
                                @foreach ($stayTags as $tag)<span class="tl-tag">{{ $tag === 'All-Inclusive' ? 'All Inclusive' : $tag }}</span>@endforeach
                            </p>
                        @endif
                    @elseif ($kind === 'meal' && $route && $listing)
                        <h4><a href="{{ route($route, $listing) }}">{{ $listing->displayName() }}</a></h4>
                        <x-provenance-badge :ok="$accreditationOk" :label="$accreditationLabel" />
                        @if ($isRestaurantMeal || $askFirst)
                            @include('partials.itinerary-place-line')
                        @endif
                        @if ($askFirst && ! str_contains((string) $item->title, '(own restaurant)'))
                            <p class="tl-card__tags"><span class="tl-tag tl-tag--beyond" title="Not confirmed for your food restriction"><x-icon name="info" /> Ask first</span></p>
                        @endif
                    @else
                        <h4>{{ \App\Support\SampleData::displayName($item->title) }}</h4>
                        {{-- A package's own rows ("Climb to the summit") are not at one place, so nothing is said about where. --}}
                        @unless ($fromPackage ?? false)<p class="tl-card__what">{{ $item->travelSummary() }}</p>@endunless
                    @endif

                    @if ($item->durationShort() && in_array($kind, ['activity', 'meal'], true))
                        <p class="tl-card__meta"><x-icon name="timer" /> About {{ $item->durationShort() }}</p>
                    @endif
                    @if ($isRestaurantMeal && filled($listing->price_tier))
                        <p class="tl-card__meta"><x-icon name="wallet" /> {{ $listing->price_tier }}</p>
                    @endif
                    @if ($hours && $kind === 'activity')
                        <p class="tl-card__meta"><x-icon name="clock" /> Open {{ $hours }}</p>
                    @endif
                    @if ($kind === 'activity' && $item->destination_id && isset(($alternatives ?? [])[$item->destination_id]))
                        @php $alt = $alternatives[$item->destination_id]; $partial = (int) $alt['match_pct'] < 75; @endphp
                        @if ($partial)
                            <p class="tl-card__tags"><span class="tl-tag tl-tag--beyond" title="No destination matched your preferences more closely for this time slot"><x-icon name="info" /> Suggested alternative &middot; {{ $alt['match_pct'] }}% preference match (partial)</span></p>
                            <p class="cell-muted" style="margin:4px 0 0;font-size:.85rem;">No destination fully matches your preferences within this time slot. This nearby place is suggested to make better use of your available travel time. It is open, within reach and fits your schedule, but it is a {{ $alt['match_pct'] }}% match, not a full one.</p>
                        @else
                            <p class="tl-card__tags"><span class="tl-tag" title="Added to use free time in your day"><x-icon name="info" /> Added to use your free time &middot; {{ $alt['match_pct'] }}% preference match</span></p>
                        @endif
                    @endif
                    @if ($kind === 'activity' && $item->destination_id && isset(($beyondKm ?? [])[$item->destination_id]))
                        <p class="tl-card__tags"><span class="tl-tag tl-tag--beyond" title="Farther than the distance you chose"><x-icon name="info" /> Beyond your distance &middot; about {{ $beyondKm[$item->destination_id] }} km</span></p>
                    @endif

                    @if ($item->note)
                        <p class="tl-card__note">{{ $item->note }}</p>
                    @endif
                    @include('partials.diet-alternatives', ['item' => $item])

                    @php
                        $pairing = $item->ruleFacts($provenance['transactions_demo'] ?? null, $provenance['transactions'] ?? null);
                        // Every other stop gets the same "Why this pick?" panel, built only from what the planner knows:
                        // the interests it matches, its rating, and whether its price level fits the budget.
                        $why = (! $pairing && ! ($fromPackage ?? false) && $kind === 'activity' && $listing instanceof \App\Models\Destination)
                            ? \App\Support\StopReasons::for($listing, $preference) : null;
                        // A place added to use idle time says so, and its real match, instead of "one of the best-scoring places".
                        if ($why && isset(($alternatives ?? [])[$item->destination_id])) {
                            $why['sentence'] = 'Added because there was free time in your day and no better-matching place was open and within reach. Its preference match is '.$alternatives[$item->destination_id]['match_pct'].'%.';
                        }
                    @endphp
                    @if (! $pairing && $why && $why['facts'] !== [])
                        <div class="tl-card__pairing">
                            <div class="pairing-why" data-pairing>
                                <button type="button" class="pairing-why__btn" aria-expanded="false" aria-controls="pairing-{{ $item->day_number * 1000 + $item->sort_order }}">Why this pick? <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg></button>
                                <div class="pairing-why__panel" id="pairing-{{ $item->day_number * 1000 + $item->sort_order }}" role="dialog" aria-label="Why this pick?" hidden>
                                    <div class="pairing-why__head"><strong>Why this pick?</strong><button type="button" class="pairing-why__close" aria-label="Close">&times;</button></div>
                                    <p>{{ $why['sentence'] }}</p>
                                    <ul class="pairing-why__stats">
                                        @foreach ($why['facts'] as $fact)<li>{{ $fact }}</li>@endforeach
                                    </ul>
                                </div>
                            </div>
                        </div>
                    @endif
                    @if ($pairing)
                        @php $paired = \App\Support\SampleData::displayName($pairing['basis']); @endphp
                        <div class="tl-card__pairing">
                            <span class="pairing-tag">Popular pairing with {{ $paired }}</span>
                            <div class="pairing-why" data-pairing>
                                <button type="button" class="pairing-why__btn" aria-expanded="false" aria-controls="pairing-{{ $item->day_number * 1000 + $item->sort_order }}">Why this pick? <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></button>
                                <div class="pairing-why__panel" id="pairing-{{ $item->day_number * 1000 + $item->sort_order }}" role="dialog" aria-label="Why this pick?" hidden>
                                    <div class="pairing-why__head"><strong>Why this pick?</strong><button type="button" class="pairing-why__close" aria-label="Close">&times;</button></div>
                                    <p>Frequently visited together with {{ $paired }}.</p>
                                    <ul class="pairing-why__stats">
                                        <li>Confidence {{ $pairing['confidence'] }}%</li>
                                        <li>Support {{ $pairing['support'] }}%</li>
                                        <li>Based on {{ $pairing['trips'] }} {{ \Illuminate\Support\Str::plural('trip', $pairing['trips']) }}</li>
                                    </ul>
                                    @if (\App\Support\DemoPresentation::hidesLabels())
                                    @elseif ($pairing['simulated'] === 'all')
                                        <p class="pairing-why__note">These are simulated demonstration trips, not real traveller visits.</p>
                                    @elseif ($pairing['simulated'] === 'some')
                                        <p class="pairing-why__note">Includes simulated demonstration trips.</p>
                                    @endif
                                </div>
                            </div>
                        </div>
                    @endif

                </div>

                @php $canSwap = ($swap['available'] ?? false) && $kind === 'activity' && $item->destination_id; @endphp
                @if ($saveSegment || $canSwap)
                    <div class="tl-card__actions">
                        @if ($saveSegment)<x-save-heart :type="$saveSegment" :listing="$listing" variant="square" />@endif
                        @if ($canSwap)
                            <button type="button" class="swap-toggle" data-swap-toggle aria-expanded="false" aria-controls="swap-panel-{{ $item->id }}" aria-label="Swap this stop for a similar place" title="Swap this stop"><x-icon name="swap" aria-hidden="true" /></button>
                        @endif
                    </div>
                @endif

                {{-- Last child of the card, full width: the swap button sits top-right with the heart, and its panel opens
                     underneath the whole card instead of squeezed into the text column. --}}
                @if (($swap['available'] ?? false) && $kind === 'activity' && $item->destination_id)
                    @php $closed = $swap['closed'][$item->destination_id] ?? null; @endphp
                    <div class="swap" data-swap
                         data-destination="{{ $item->destination_id }}"
                         data-url="{{ route('plan.alternatives', $item->destination_id) }}"
                         data-swap-url="{{ route('plan.swap') }}"
                         data-token="{{ csrf_token() }}">
                        @if ($closed)
                            <div class="swap-notice" role="alert">
                                <strong>Not available on your dates:</strong> {{ $closed['advisory'] }}.
                                @if ($closed['substitute'])
                                    Closest open substitute:
                                    <strong>{{ $closed['substitute']['name'] }}</strong>@if ($closed['substitute']['sample'] ?? false)<x-sample-tag label="Sample data, not DOT-verified" title="This place's accreditation number is a placeholder, not an official DOT number." />@endif
                                    ({{ $closed['substitute']['similarity'] }}% similar{{ $closed['substitute']['distance_km'] !== null ? ', '.$closed['substitute']['distance_km'].' km away' : '' }}).
                                    <form method="POST" action="{{ route('plan.swap') }}" class="swap-inline">
                                        @csrf
                                        <input type="hidden" name="original_id" value="{{ $item->destination_id }}">
                                        <input type="hidden" name="replacement_id" value="{{ $closed['substitute']['id'] }}">
                                        <button type="submit" class="btn btn-primary swap-use">Use {{ $closed['substitute']['name'] }} instead</button>
                                    </form>
                                @endif
                            </div>
                        @endif
                        <div class="swap-panel" id="swap-panel-{{ $item->id }}" data-swap-panel hidden></div>
                    </div>
                @endif
            </article>
        @else
            {{-- Arrival, departure, or a row whose place we do not hold: a slim line, not a card. --}}
            <p class="tl-line">
                <span class="tl-line__icon"><x-icon :name="$icon" /></span>
                <span>
                    @if ($kind === 'baseline' && (int) $item->day_number > 1)
                        <strong>Start at {{ \App\Support\SampleData::displayName($item->accommodation?->name ?? preg_replace('/^Start at /', '', (string) $item->title)) }}</strong>
                        <small>Where you stayed last night.</small>
                    @elseif ($kind === 'baseline' && str_starts_with((string) $item->title, 'Meet at '))
                        <strong>{{ $item->title }}</strong>
                        @if ($item->note)<small>{{ $item->note }}</small>@endif
                    @elseif ($kind === 'baseline' && $preference)
                        <strong>Start in {{ $preference->startLabel() }}</strong>
                        <small>
                            @if (blank($preference->arrival_time))
                                No arrival time set, so we assumed {{ $start?->format('g:i A') }}. <a href="{{ route('plan.edit') }}">Set arrival time</a>
                            @else
                                You arrive at {{ $start?->format('g:i A') }}.
                            @endif
                        </small>
                    @elseif ($listing && $route && str_contains($item->title, $listing->name))
                        <a href="{{ route($route, $listing) }}">{{ \App\Support\SampleData::displayName($item->title) }}</a>
                    @else
                        <strong>{{ \App\Support\SampleData::displayName($item->title) }}</strong>
                    @endif
                    @if ($kind === 'free' && $item->note === 'Nothing is arranged for this time.')
                        {{-- The free time before dinner: said plainly, and where to spend it. --}}
                        <small>Nothing planned &mdash; rest at your {{ ($preference?->accommodation_pref ?? null) === 'Resort' ? 'resort' : 'stay' }} or explore nearby.</small>
                    @elseif (($kind !== 'baseline' || ! $preference) && ! ($kind === 'baseline' && (int) $item->day_number > 1))
                        @unless (($fromPackage ?? false) && $kind !== 'departure')<small>{{ $item->travelSummary() }}</small>@endunless
                        @if ($item->note)
                            <small>{{ $item->note }}</small>
                        @endif
                        @include('partials.diet-alternatives', ['item' => $item])
                        {{-- A meal with no restaurant found (ItineraryScheduleBuilder): somewhere to start looking. --}}
                        @if ($kind === 'meal' && ! $item->restaurant_id && str_starts_with((string) $item->note, 'No accredited restaurant'))
                            <small><a href="{{ route('restaurants.index') }}">Browse restaurants</a></small>
                        @endif
                    @endif
                </span>
            </p>

            {{-- An arrival before dawn keeps its slim "free time" line; the nearest hotels to rest at sit under it. --}}
            @if ($kind === 'free' && ($arrivalRest ?? null))
                @include('plan.partials.early-arrival-stays', ['earlyArrival' => $arrivalRest])
            @endif
            @if ($kind === 'free' && ! empty($ideas))
                {{-- Open by default, and a plain section rather than a card: it is empty time, not a booking. Only a
                     shop that really is sample data gets the amber pill; every other idea is an ordinary solid card. --}}
                <div class="tl-ideas" data-ideas>
                    <button type="button" class="tl-ideas__toggle" aria-expanded="true" aria-controls="free-ideas-{{ $item->id }}">Optional ideas for this free time ({{ count($ideas) }}) <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></button>
                    <div class="tl-ideas__panel" id="free-ideas-{{ $item->id }}">
                        <p class="tl-ideas__note"><x-icon name="info" aria-hidden="true" /><span>These are ideas only. They are not part of your plan, nothing is booked, and we can't promise they're open.</span></p>
                        <ul class="tl-ideas__list">
                            @foreach ($ideas as $idea)
                                <li class="tl-idea">
                                    <h5 class="tl-idea__title">
                                        <a href="{{ route('souvenir-centers.show', $idea['shop']) }}">{{ $idea['shop']->displayName() }}</a>
                                        @if (! \App\Support\DemoPresentation::hidesLabels() && app(\App\Support\SampleData::class)->isSample($idea['shop']))<span class="tl-idea__sample">Sample data</span>@endif
                                    </h5>
                                    <p class="tl-idea__meta">Souvenir shop &middot; Approx. {{ rtrim(rtrim(number_format($idea['km'], 1), '0'), '.') }} km from your accommodation</p>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </div>
            @endif
        @endif
    </div>
</div>
