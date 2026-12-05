@if ($earlyArrival ?? null)
@php
    $stays = $earlyArrival['stays'];
    $anyRecorded = $stays->contains(fn ($entry) => $entry['evidence'] !== null);
    $anyUnconfirmed = $stays->contains(fn ($entry) => $entry['evidence'] === null);
@endphp
<section class="early-arrival-stays" aria-labelledby="early-arrival-title" data-early-arrival-stays>
    <div class="early-arrival-stays__heading"><x-icon name="moon" aria-hidden="true" /><h4 id="early-arrival-title">Rest before exploring</h4></div>
    <details class="early-arrival-stays__options" data-hotel-disclosure open>
        <summary aria-controls="early-arrival-hotels" data-hotel-trigger>
            @if ($stays->isNotEmpty())
                {{ $stays->count() }} {{ \Illuminate\Support\Str::plural('hotel', $stays->count()) }} near your starting point
            @else
                Advice for your early arrival
            @endif
            <x-icon name="chevron-right" aria-hidden="true" />
        </summary>
        <div class="early-arrival-stays__panel" id="early-arrival-hotels" data-hotel-panel>
            {{-- What to do comes first; the hotels it applies to follow. --}}
            <p class="early-arrival-stays__booking"><x-icon name="moon" aria-hidden="true" />
                <span><strong>{{ 'Book the previous night'.($earlyArrival['previous_night'] ? ' ('.$earlyArrival['previous_night'].')' : '').' to get in when you land.' }}</strong>
                @if ($earlyArrival['arrival_date'])
                    You arrive {{ $earlyArrival['arrival_date'] }} at {{ $earlyArrival['arrival'] }}.
                @endif
                Optional, and nothing is booked for you.</span>
            </p>
            @if ($stays->isNotEmpty())
                <ul class="early-arrival-stays__list">
                    @foreach ($stays as $entry)
                        @php
                            $stay = $entry['stay'];
                            $evidence = $entry['evidence'];
                            // The hotel's own page (or its Facebook page, where guests can message it), for a real hotel only: a sample
                            // record's address is not a real one.
                            $contact = collect([$evidence['contact_url'] ?? null, $stay->website_url, $stay->facebook_url])
                                ->first(fn ($url) => is_string($url) && str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL));
                            $contact = $contact && ! app(\App\Support\SampleData::class)->isSample($stay) ? $contact : null;
                        @endphp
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
                                <p>{{ number_format($entry['km'], 1) }} km from your starting point
                                    @if ($evidence['standard_check_in'] ?? null)
                                        &middot; Check-in {{ $evidence['standard_check_in'] }}
                                    @elseif ($stay->check_in)
                                        &middot; Check-in from {{ $stay->check_in }}
                                    @endif
                                </p>
                            </div>
                            <div class="early-arrival-stays__actions">
                                @if ($contact)
                                    <a href="{{ $contact }}" class="early-arrival-stays__call" target="_blank" rel="noopener noreferrer">{{ $evidence ? 'Contact' : 'Ask the hotel' }}<span class="sr-only"> {{ $stay->name }} (opens in a new tab)</span></a>
                                @endif
                                <a href="{{ route('accommodations.show', $stay) }}" class="early-arrival-stays__view">Details<span class="sr-only"> for {{ $stay->name }}</span> <span aria-hidden="true">↗</span></a>
                            </div>
                        </li>
                    @endforeach
                </ul>
                @if ($anyUnconfirmed)
                    <p class="early-arrival-stays__fine">{{ $anyRecorded ? 'The hotels marked "Reception hours not confirmed"' : 'None of these hotels' }} may not have a night reception. Contact the hotel first and ask whether it can receive you at {{ $earlyArrival['arrival'] }}.</p>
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
            {{-- The small print in one place. --}}
            <details class="early-arrival-stays__sources">
                <summary>Notes and sources</summary>
                <p class="early-arrival-stays__fine">A 24-hour front desk does not guarantee early room access. Confirm availability, charges and transfers. Distances are straight-line from your starting point. Suggestions only; nothing is booked or added to your itinerary.</p>
                @if (($earlyArrival['tonight_name'] ?? null) && ! ($earlyArrival['tonight'] ?? null))
                    <p class="early-arrival-stays__fine">Your stay for the night of Day 1 is {{ $earlyArrival['tonight_name'] }}. The hotel where you rest can be a different one.</p>
                @endif
                @foreach ($stays->filter(fn ($entry) => $entry['evidence'] !== null) as $entry)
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
