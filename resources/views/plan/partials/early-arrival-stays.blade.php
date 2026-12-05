@if ($earlyArrival ?? null)
<section class="early-arrival-stays" aria-labelledby="early-arrival-title" data-early-arrival-stays>
    <div class="early-arrival-stays__heading"><x-icon name="moon" aria-hidden="true" /><h4 id="early-arrival-title">Rest before exploring</h4></div>
    <p class="early-arrival-stays__intro">Optional: hotels nearest to your starting point. Nothing booked.</p>
    <details class="early-arrival-stays__options" data-hotel-disclosure open>
        <summary aria-controls="early-arrival-hotels" data-hotel-trigger>
            @if ($earlyArrival['stays']->isNotEmpty())
                View {{ $earlyArrival['stays']->count() }} {{ \Illuminate\Support\Str::plural('hotel', $earlyArrival['stays']->count()) }} near your starting point
            @else
                Advice for your early arrival
            @endif
            <x-icon name="chevron-right" aria-hidden="true" />
        </summary>
        <div class="early-arrival-stays__panel" id="early-arrival-hotels" data-hotel-panel>
            <p class="early-arrival-stays__booking"><x-icon name="moon" aria-hidden="true" />
                <span><strong>{{ 'You may need to book the previous night'.($earlyArrival['previous_night'] ? ' ('.$earlyArrival['previous_night'].')' : '').'.' }}</strong>
                @if ($earlyArrival['arrival_date'])
                    Arriving {{ $earlyArrival['arrival_date'] }} at {{ $earlyArrival['arrival'] }}.
                @endif
                Confirm overnight arrival and room access with the hotel.</span>
            </p>
            @if ($earlyArrival['stays']->isNotEmpty())
                <ul class="early-arrival-stays__list">
                    @foreach ($earlyArrival['stays'] as $entry)
                        @php $stay = $entry['stay']; $evidence = $entry['evidence']; @endphp
                        <li class="early-arrival-stays__hotel">
                            <span class="early-arrival-stays__icon" aria-hidden="true"><x-icon name="bed" /></span>
                            <div class="early-arrival-stays__copy">
                                <h5>{{ $stay->name }}</h5>
                                @if ($evidence)
                                    <span class="early-arrival-stays__badge">24-hour front desk listed</span>
                                @else
                                    <span class="early-arrival-stays__badge early-arrival-stays__badge--unconfirmed">Reception hours not confirmed</span>
                                @endif
                                @if (($earlyArrival['tonight'] ?? null) === $stay->id)
                                    <span class="early-arrival-stays__badge early-arrival-stays__badge--tonight">Also your stay tonight</span>
                                @endif
                                <p>{{ number_format($entry['km'], 1) }} km straight-line from your starting point
                                    @if ($evidence['standard_check_in'] ?? null)
                                        &middot; Normal check-in {{ $evidence['standard_check_in'] }}
                                    @elseif ($stay->check_in)
                                        &middot; Check-in from {{ $stay->check_in }}
                                    @endif
                                </p>
                            </div>
                            <a href="{{ route('accommodations.show', $stay) }}" class="early-arrival-stays__view">View hotel details <span aria-hidden="true">↗</span><span class="sr-only"> for {{ $stay->name }}</span></a>
                        </li>
                    @endforeach
                </ul>
                @if ($earlyArrival['stays']->contains(fn ($entry) => $entry['evidence'] === null))
                    <p class="early-arrival-stays__fine">{{ $earlyArrival['stays']->contains(fn ($entry) => $entry['evidence'] !== null) ? 'The hotels marked "Reception hours not confirmed"' : 'None of these hotels' }} have no recorded 24-hour front desk. Message or call the hotel before you book and ask whether it can receive you at {{ $earlyArrival['arrival'] }}.</p>
                @endif
                @if (($earlyArrival['tonight_name'] ?? null) && ! ($earlyArrival['tonight'] ?? null))
                    <p class="early-arrival-stays__fine">Your stay for the night of Day 1 is {{ $earlyArrival['tonight_name'] }}. The hotel where you rest can be a different one.</p>
                @endif
                @if ($earlyArrival['stays']->contains(fn ($entry) => $entry['evidence'] !== null))
                <details class="early-arrival-stays__sources">
                    <summary>Sources &amp; arrival policies</summary>
                    @foreach ($earlyArrival['stays']->filter(fn ($entry) => $entry['evidence'] !== null) as $entry)
                        @php $stay = $entry['stay']; $evidence = $entry['evidence']; @endphp
                        <div class="early-arrival-stays__evidence">
                            <strong>{{ $stay->name }}</strong>
                            <p>Checked {{ \Illuminate\Support\Carbon::parse($evidence['checked_on'])->format('j M Y') }} &middot; {{ $evidence['arrival_note'] ?? 'Confirm overnight arrival directly with the hotel.' }}</p>
                            <a href="{{ $evidence['contact_url'] }}" target="_blank" rel="noopener noreferrer">Contact hotel <span class="sr-only">{{ $stay->name }} (opens in a new tab)</span> <span aria-hidden="true">↗</span></a>
                            @foreach ($evidence['sources'] as $source)
                                <a href="{{ $source['url'] }}" target="_blank" rel="noopener noreferrer">{{ $source['label'] }} <span class="sr-only">for {{ $stay->name }} (opens in a new tab)</span></a>
                            @endforeach
                        </div>
                    @endforeach
                </details>
                @endif
            @else
                <p class="early-arrival-stays__fine">
                    @if (! $earlyArrival['origin_known'])
                        Choose a mapped starting point to see the hotels nearest to it.
                    @else
                        No accredited hotel with a mapped position was found near your starting point. Contact your accommodation directly.
                    @endif
                </p>
            @endif
            <p class="early-arrival-stays__fine">A 24-hour front desk does not guarantee early room access. Confirm availability, charges and transfers. Distances are straight-line from your starting point. Suggestions only; nothing is booked or added to your itinerary.</p>
        </div>
    </details>
    <dialog class="early-arrival-sheet" aria-labelledby="early-arrival-sheet-title" aria-describedby="early-arrival-sheet-note" data-hotel-sheet>
        <div class="early-arrival-sheet__handle" aria-hidden="true"></div>
        <header class="early-arrival-sheet__head">
            <div><h2 id="early-arrival-sheet-title">Places to rest</h2><p id="early-arrival-sheet-note">For your early arrival &middot; Optional</p></div>
            <button type="button" aria-label="Close suggested hotels" data-hotel-close><x-icon name="x" aria-hidden="true" /></button>
        </header>
        <div class="early-arrival-sheet__body" data-hotel-sheet-body></div>
    </dialog>
</section>
@endif
