{{--
    What the stay planner has to tell the traveller (itineraries.stay_plan). Nothing here for an itinerary made before the
    column existed, or when there is nothing to say. Every sentence is a fact read from the saved plan: places that were
    set out for the trip and could not be placed (with the reason the schedule recorded when it turned each away, or the
    neutral "It was not added to your plan."), nights with no accredited stay, and a strict one-stay range that could not
    be kept because no single accredited stay is open for every night.

    Expects $itinerary and $hasOvernight (does the trip have an overnight stay at all?).
--}}
@php
    $stayPlan = $itinerary->stay_plan;
    $stayNotices = collect(data_get($stayPlan, 'notices', []));
    $stayMode = data_get($stayPlan, 'mode');
    // Every range lists what it could not place, Remote included.
    $unplaced = $stayNotices->where('type', 'unplaced_destination')->values();
    $stayNights = (int) data_get($stayPlan, 'continuity.nights', 0);
    // When the trip has no stay at all, the page already says so; naming each night as well would repeat it.
    $uncoveredNights = $hasOvernight ? $stayNotices->where('type', 'no_stay_for_night')->pluck('night')->values() : collect();
    $noSingleStay = $stayNotices->contains('type', 'no_single_stay_covers_trip');
@endphp

@if ($unplaced->isNotEmpty())
    <details class="itin-notice itin-omissions">
        <summary>
            <x-icon name="info" />
            <span>
                <strong>{{ $unplaced->count() }} {{ \Illuminate\Support\Str::plural('place', $unplaced->count()) }} we set out to include could not be fitted into your plan.</strong>
                @if ($stayMode === 'near' && $stayNights > 0)
                    Your range keeps the same place to stay for the whole trip.
                @endif
            </span>
            <span class="itin-omissions__toggle" aria-hidden="true">View details</span>
        </summary>
        <ul>
            @foreach ($unplaced as $notice)
                <li>
                    <strong>{{ $notice['name'] }}</strong>: {{ \App\Support\OmissionReason::sentence($notice) }}
                </li>
            @endforeach
        </ul>
    </details>
@endif

@php
    // Time on a day that still has room but could not be used: the schedule found no open, reachable place that fits.
    $openTime = $stayNotices->where('type', 'open_time')->values();
@endphp
@if ($openTime->isNotEmpty())
    <details class="itin-notice itin-omissions">
        <summary>
            <x-icon name="info" />
            <span><strong>Some free time could not be filled.</strong> We searched every matching level (75%, 60%, 45% and the best remaining place) for an open, reachable destination that fits; none did.</span>
            <span class="itin-omissions__toggle" aria-hidden="true">View details</span>
        </summary>
        <ul>
            @foreach ($openTime as $gap)
                <li><strong>Day {{ $gap['day'] }}</strong>: about {{ intdiv((int) $gap['minutes'], 60) > 0 ? intdiv((int) $gap['minutes'], 60).' h ' : '' }}{{ (int) $gap['minutes'] % 60 > 0 ? ((int) $gap['minutes'] % 60).' min' : '' }} of free time.
                    @if (($gap['reason'] ?? '') === 'no_other_destination_in_reach')
                        No other accredited destination that fits your interests is within reach of your chosen distance and budget.
                    @else
                        Of the {{ $gap['candidates_considered'] }} other {{ \Illuminate\Support\Str::plural('place', (int) $gap['candidates_considered']) }} within reach, we tried the {{ (int) ($gap['candidates_tried'] ?? 0) }} nearest across every matching level; none was open and reachable in time to fit before your next meal or the end of the day.
                    @endif
                </li>
            @endforeach
        </ul>
    </details>
@endif

@if ($noSingleStay)
    <div class="itin-notice" role="note" style="margin:0 0 16px; padding:12px 16px; border-radius:12px; background:#fff7e6; border:1px solid #f0c36d;">
        <strong>No single DOT-accredited stay is open for every night of your trip.</strong>
        Your plan uses the fewest stays possible. Check the <a href="{{ route('accommodations.index') }}">accommodation list</a> for the latest, or contact DOT Region XI.
    </div>
@endif

@if ($uncoveredNights->isNotEmpty())
    <div class="itin-notice" role="note" style="margin:0 0 16px; padding:12px 16px; border-radius:12px; background:#fff7e6; border:1px solid #f0c36d;">
        <strong>No DOT-accredited accommodation is available for {{ $uncoveredNights->count() === 1 ? 'night' : 'nights' }} {{ $uncoveredNights->implode(', ') }} of your trip.</strong>
        We could not find an accredited place to stay that is open for {{ $uncoveredNights->count() === 1 ? 'that night' : 'those nights' }}, so no stay is planned.
        Check the <a href="{{ route('accommodations.index') }}">accommodation list</a> for the latest, or contact DOT Region XI.
    </div>
@endif

@php
    $otherType = $hasOvernight ? $stayNotices->where('type', 'stay_other_type')->values() : collect();
@endphp
@if ($otherType->isNotEmpty())
    <div class="itin-notice" role="note" style="margin:0 0 16px; padding:12px 16px; border-radius:12px; background:#eef6ff; border:1px solid #9cc3ee;">
        <strong>No {{ $otherType->first()['asked'] }} was available close to your stops.</strong>
        So you do not lose hours on the road, we planned {{ $otherType->map(fn ($n) => \App\Support\SampleData::displayName($n['name']).' ('.$n['stay_type'].')')->implode(', ') }} instead.
    </div>
@endif

@php
    // A night above the traveller's spending style: no accredited stay of the asked type fitted it, so the lowest-priced one is planned.
    $overBudget = $hasOvernight ? $stayNotices->where('type', 'stay_over_budget')->values() : collect();
@endphp
@if ($overBudget->isNotEmpty())
    @php $first = $overBudget->first(); @endphp
    <div class="itin-notice" role="note" style="margin:0 0 16px; padding:12px 16px; border-radius:12px; background:#fff7e6; border:1px solid #f0c36d;">
        <strong>We could not keep every night of your stay within your {{ $first['budget'] }} budget.</strong>
        No DOT-accredited stay under ₱{{ number_format($first['limit']) }} a night was available for your dates and stay type, so the lowest-priced one is planned:
        @foreach ($overBudget->groupBy('name') as $name => $nights)
            {{ $name }} (night {{ $nights->pluck('night')->implode(', ') }}, from about ₱{{ number_format($nights->first()['nightly_from']) }} a night){{ $loop->last ? '.' : ';' }}
        @endforeach
        Rates are estimates, so confirm the price with the property. Choosing another type of stay, or a higher spending style, may give more choice.
    </div>
@endif

@php
    // A night below the traveller's spending style: no accredited stay of the asked band was available, so one of the next band down is planned.
    $belowBudget = $hasOvernight ? $stayNotices->where('type', 'stay_below_budget')->values() : collect();
@endphp
@if ($belowBudget->isNotEmpty())
    @php $first = $belowBudget->first(); @endphp
    <div class="itin-notice" role="note" style="margin:0 0 16px; padding:12px 16px; border-radius:12px; background:#eef6ff; border:1px solid #9cc3ee;">
        <strong>No {{ $first['budget'] }} stay was available for every night.</strong>
        No DOT-accredited stay of {{ $first['band'] }} a night was available close to your stops for your dates and stay type, so the closest lower-priced one is planned:
        @foreach ($belowBudget->groupBy('name') as $name => $nights)
            {{ $name }} (night {{ $nights->pluck('night')->implode(', ') }}, from about ₱{{ number_format($nights->first()['nightly_from']) }} a night){{ $loop->last ? '.' : ';' }}
        @endforeach
        Rates are estimates, so confirm the price with the property. Choosing another type of stay may give more choice.
    </div>
@endif
