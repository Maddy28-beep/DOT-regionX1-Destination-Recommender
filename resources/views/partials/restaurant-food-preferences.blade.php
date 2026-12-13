@php
    // One "Dietary information" section. The three main options (halal, vegetarian, vegan) show the evidence behind a verified record
    // (certificate, source, date); every other attribute, and any option only declared by the restaurant, shows its state and origin.
    $confirmed = $restaurant->foodPreferences()->confirmed()->pluck('preference')->all();
    $evidence = $restaurant->foodPreferences->keyBy('preference');
    $dietary = \App\Support\DietaryInformation::current($restaurant);
    // Made-up evidence is never shown as a certificate: in the defense view it reads as a listed option to confirm with the restaurant.
    $plain = fn ($origin) => \App\Support\DemoPresentation::hidesLabels() && in_array($origin, ['synthetic', 'demonstration'], true);
    $others = collect($dietary)->except(array_keys(\App\Models\RestaurantFoodPreference::OPTIONS))
        ->filter(fn ($row) => $row['support'] !== 'unknown' && ($row['origin'] !== 'demonstration' || config('food_restrictions.demo_mode')));
@endphp
<section class="side-card about-card food-preferences dietary-information" aria-labelledby="dietary-information-title">
    <h3 id="dietary-information-title">Dietary information</h3>
    <p class="food-preferences__intro">Based on published sources and what the restaurant has told us. Ask the restaurant about ingredients and preparation before ordering.</p>
    @foreach (\App\Models\RestaurantFoodPreference::OPTIONS as $key => $label)
        @php
            $record = $evidence->get($key);
            $isConfirmed = in_array($key, $confirmed, true);
            $row = $dietary[$key] ?? ['support' => 'unknown', 'origin' => null];
            $stated = ! $isConfirmed && $row['support'] !== 'unknown' && ($row['origin'] !== 'demonstration' || config('food_restrictions.demo_mode'));
        @endphp
        <div class="food-preferences__row">
            <div class="food-preferences__heading"><strong>{{ $label }}</strong><span class="food-preferences__status {{ ($isConfirmed || ($stated && $row['support'] === 'supported')) ? 'is-confirmed' : '' }}">{{ $plain($row['origin'] ?? null) ? ($row['support'] === 'supported' ? 'Listed' : \App\Support\DietaryInformation::label($row['support'])) : (($row['origin'] ?? null) === 'synthetic' ? 'Synthetic data' : ($isConfirmed ? ($key === 'halal_certified' ? 'Confirmed' : 'Available') : ($stated ? \App\Support\DietaryInformation::label($row['support']) : 'Not confirmed'))) }}</span></div>
            @if ($plain($row['origin'] ?? null))
                <p><small>{{ \App\Support\DietaryInformation::originLabel($row['origin']) }}</small></p>
            @elseif ($isConfirmed)
                <p>{{ $record->evidence }}</p>
                @if ($key === 'halal_certified')<p>{{ $record->certifier }} · {{ $record->certificate_reference }}<br>{{ $record->coverage }}<br>Valid until {{ $record->expires_on->format('j M Y') }}</p>@endif
                <p><a href="{{ $record->source_url }}" target="_blank" rel="noopener noreferrer">{{ $record->source_name }}</a> · Checked {{ $record->checked_on->format('j M Y') }}</p>
            @elseif ($stated)
                <p><small>{{ \App\Support\DietaryInformation::originLabel($row['origin']) }}</small></p>
            @endif
        </div>
    @endforeach
    @foreach ($others as $attribute => $row)
        <div class="food-preferences__row">
            <div class="food-preferences__heading"><strong>{{ \App\Models\RestaurantFoodPreference::attributes()[$attribute] }}</strong>
                <span class="food-preferences__status {{ $row['support'] === 'supported' ? 'is-confirmed' : '' }}">{{ $row['origin'] === 'synthetic' && ! \App\Support\DemoPresentation::hidesLabels() ? 'Synthetic data' : \App\Support\DietaryInformation::label($row['support']) }}</span></div>
            <p><small>{{ \App\Support\DietaryInformation::originLabel($row['origin']) }}</small></p>
        </div>
    @endforeach
    @if ($confirmed === [] && $others->isEmpty() && collect(\App\Models\RestaurantFoodPreference::OPTIONS)->keys()->every(fn ($k) => ($dietary[$k]['support'] ?? 'unknown') === 'unknown'))
        <p class="food-preferences__intro">Unknown. This restaurant has not told us which dietary needs it can accommodate. Contact it directly to ask.</p>
    @endif
    @if (filled($restaurant->dietary_description))
        <p>{{ $restaurant->dietary_description }}</p>
    @endif
    <p class="food-preferences__intro">“Not confirmed” and “Unknown” mean we do not have sufficient current evidence or no information has been given. They do not mean the restaurant cannot offer it. Information declared by a restaurant is not independently verified. DOT accreditation is separate from halal certification. We cannot guarantee allergy safety: always tell the restaurant about an allergy before you order.</p>
</section>
