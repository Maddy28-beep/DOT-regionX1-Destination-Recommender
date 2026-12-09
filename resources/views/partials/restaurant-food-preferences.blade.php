@php
    $confirmed = $restaurant->foodPreferences()->confirmed()->pluck('preference')->all();
    $evidence = $restaurant->foodPreferences->keyBy('preference');
@endphp
<section class="side-card about-card food-preferences" aria-labelledby="food-preferences-title">
    <h3 id="food-preferences-title">Food preferences</h3>
    <p class="food-preferences__intro">Based on published sources. Ask the restaurant about ingredients and preparation before ordering.</p>
    @foreach (\App\Models\RestaurantFoodPreference::OPTIONS as $key => $label)
        @php $record = $evidence->get($key); $isConfirmed = in_array($key, $confirmed, true); @endphp
        <div class="food-preferences__row">
            <div class="food-preferences__heading"><strong>{{ $label }}</strong><span class="food-preferences__status {{ $isConfirmed ? 'is-confirmed' : '' }}">{{ $isConfirmed ? ($key === 'halal_certified' ? 'Confirmed' : 'Available') : 'Not confirmed' }}</span></div>
            @if ($isConfirmed)
                <p>{{ $record->evidence }}</p>
                @if ($key === 'halal_certified')<p>{{ $record->certifier }} · {{ $record->certificate_reference }}<br>{{ $record->coverage }}<br>Valid until {{ $record->expires_on->format('j M Y') }}</p>@endif
                <p><a href="{{ $record->source_url }}" target="_blank" rel="noopener noreferrer">{{ $record->source_name }}</a> · Checked {{ $record->checked_on->format('j M Y') }}</p>
            @endif
        </div>
    @endforeach
    <p class="food-preferences__intro">“Not confirmed” means we do not have sufficient current evidence. It does not mean the restaurant cannot offer it. DOT accreditation is separate from halal certification.</p>
</section>

{{-- Dietary information in three states with where it comes from. Unknown is the honest default; demonstration data only exists in demonstration mode. --}}
@php
    $dietary = \App\Support\DietaryInformation::current($restaurant);
    $shown = collect($dietary)->filter(fn ($row) => $row['support'] !== 'unknown' && ($row['origin'] !== 'demonstration' || config('food_restrictions.demo_mode')));
@endphp
<section class="side-card about-card food-preferences dietary-information" aria-labelledby="dietary-information-title">
    <h3 id="dietary-information-title">Dietary information</h3>
    @if ($shown->isEmpty())
        <p class="food-preferences__intro">Unknown. This restaurant has not told us which dietary needs it can accommodate. Contact it directly to ask.</p>
    @else
        @foreach ($shown as $attribute => $row)
            <div class="food-preferences__row">
                <div class="food-preferences__heading"><strong>{{ \App\Models\RestaurantFoodPreference::attributes()[$attribute] }}</strong>
                    <span class="food-preferences__status {{ $row['support'] === 'supported' ? 'is-confirmed' : '' }}">{{ \App\Support\DietaryInformation::label($row['support']) }}</span></div>
                <p><small>{{ \App\Support\DietaryInformation::originLabel($row['origin']) }}</small></p>
            </div>
        @endforeach
    @endif
    @if (filled($restaurant->dietary_description))
        <p>{{ $restaurant->dietary_description }}</p>
    @endif
    <p class="food-preferences__intro">Unknown means no information has been given, not that the answer is no. Information declared by a restaurant is not independently verified. We cannot guarantee allergy safety: always tell the restaurant about an allergy before you order.</p>
</section>
