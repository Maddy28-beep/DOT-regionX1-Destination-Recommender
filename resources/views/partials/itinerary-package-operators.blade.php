{{--
    Under the map of a trip made from a tour package: who leads it, and real DOT-accredited operators the traveller can call.

    The second list never includes the package's own operator or a sample one, and says plainly that they do not sell this package:
    without that, their names beside this price would read as an offer they never made.

    $itinerary (with package.tourOperator), $operators (OperatorsToCall::near())
--}}
@php
    $package = $itinerary->package;
    $own = $package->tourOperator;
    $ownName = $own?->name ?? $package->provider_name;
    $ownLink = $own && $own->is_accredited && ! $own->archived_at;
    $meetAt = $itinerary->items->where('day_number', 1)->firstWhere('kind', 'baseline')?->starts_at;
    $ownNumber = trim((string) preg_split('/[\/;,]/', (string) $own?->contact_number)[0]);
    $ownDial = \App\Support\SampleContact::dial($ownNumber);
@endphp

@if (filled($ownName))
    <section class="itin-side__card itin-ops" id="itin-operator" aria-labelledby="itin-operator-title">
        <h2 id="itin-operator-title"><x-icon name="van" /> Your tour operator</h2>
        <div class="itin-op itin-op--own">
            <div class="itin-op__main">
                <span class="itin-op__own">
                    @if ($ownLink)<a class="itin-op__name" href="{{ route('tour-operators.show', $own) }}">{{ $ownName }}</a>@else<span class="itin-op__name">{{ $ownName }}</span>@endif
                    @if ($own)@include('partials.provenance-mark', ['provenance' => app(\App\Support\SampleData::class)->status($own), 'accredited' => $own->is_accredited])@endif
                </span>
                <span class="itin-op__meta">Leads this package</span>
            </div>
            @if ($ownDial !== null)
                <a class="itin-op__phone" href="tel:{{ $ownDial }}"><x-icon name="phone" /> {{ $ownNumber }}</a>
            @elseif ($ownNumber !== '')
                <span class="itin-op__phone is-text"><x-icon name="phone" /> {{ $ownNumber }}</span>
            @endif
        </div>
        @if ($package->meeting_point)
            <p class="itin-op__meet"><x-icon name="map-pin" /> <span>Meet at <strong>{{ $package->meeting_point }}</strong>@if ($meetAt), {{ \Illuminate\Support\Carbon::parse($meetAt)->format('g:i A') }}@endif</span></p>
        @endif
    </section>
@endif

@if ($operators->isNotEmpty())
    <section class="itin-side__card itin-ops" id="itin-ops" aria-labelledby="itin-ops-title">
        <h2 id="itin-ops-title"><x-icon name="phone" /> Other operators you can call</h2>
        <p class="itin-ops__lead">DOT-accredited, from this area or the closest to it. They do not sell this package. Call them to ask about a similar trip.</p>
        <ul class="itin-ops__list">
            @foreach ($operators as $row)
                @include('partials.itinerary-operator-row', [
                    'row' => $row,
                    // The distance is a straight line, so it is only said when it is short enough to mean something.
                    'where' => ($row['operator']->region?->name ?? 'Davao Region').($row['km'] <= 10 ? ' · '.($row['km'] < 0.1 ? 'beside' : $fmtKm($row['km']).' km from').' your meeting point' : ''),
                ])
            @endforeach
        </ul>
        <a class="itin-ops__more" href="{{ route('tour-operators.index') }}">See all tour operators &rarr;</a>
    </section>
@endif
