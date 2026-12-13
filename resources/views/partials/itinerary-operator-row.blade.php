{{-- One suggested tour operator: its page, how far it is, its place on the map and its number. $row (TourOperatorSuggester), $fmtKm,
    $where (optional): what to say about its place instead of the distance --}}
@php
    $operator = $row['operator'];
    $mapsUrl = \App\Support\MapLinks::directionsTo($operator->latitude, $operator->longitude, $operator->name, $operator->location ?: 'Davao');
    // Some entries list two numbers ("0917... / (082) ..."): the first is the one to call.
    $number = trim((string) preg_split('/[\/;,]/', (string) $operator->contact_number)[0]);
    $dial = \App\Support\SampleContact::dial($number);
@endphp
<li class="itin-op">
    <div class="itin-op__main">
        <a class="itin-op__name" href="{{ route('tour-operators.show', $operator) }}">{{ $operator->name }}</a>
        @if (app(\App\Support\SampleData::class)->isSample($operator))
            <x-sample-tag label="Sample data, not DOT-verified" title="This operator's accreditation number is a placeholder, not an official DOT number." />
        @endif
        <span class="itin-op__meta">
            {{ isset($where) ? $where : ($row['km'] !== null ? $fmtKm($row['km']).' km away' : ($operator->location ?: 'Davao region')) }}
            &middot; <a href="{{ $mapsUrl }}" target="_blank" rel="noopener noreferrer">Map<span class="sr-only"> for {{ $operator->name }} (opens in a new tab)</span></a>
        </span>
    </div>
    @if ($dial !== null)
        <a class="itin-op__phone" href="tel:{{ $dial }}"><x-icon name="phone" /> {{ $number }}</a>
    @elseif ($number !== '')
        <span class="itin-op__phone is-text"><x-icon name="phone" /> {{ $number }}</span>
    @endif
</li>
