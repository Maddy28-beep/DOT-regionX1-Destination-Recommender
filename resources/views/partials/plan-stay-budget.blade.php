{{--
    Step 3 of the trip form: what the traveller will spend and where they will sleep.

    Every choice is a card or a chip over a real radio button, so the form posts exactly what it always did
    (budget, accommodation_pref, resort_setting) and works without JavaScript. A choice is already made for
    the two required questions, so someone who only wants a plan can go straight on.

    The resort settings offered are only those a bookable resort is filed under ($resortSettings), so no chip
    leads to an empty answer. They appear when "Resort" is picked (app.js, [data-resort-toggle]) and the server
    clears a stray one for any other stay (TripPlannerController::update).

    $preference, $resortSettings
--}}
@php
    $budgetNow = old('budget', $preference->budget) ?: 'Mid-range';
    $stayNow = old('accommodation_pref', $preference->accommodation_pref) ?: 'Any';
    $settingNow = (string) old('resort_setting', $preference->resort_setting);
    if ($stayNow === 'Beach Resort') {
        $stayNow = 'Resort';
        $settingNow = $settingNow !== '' ? $settingNow : 'Beach';
    }

    $budgetNotes = [
        'Budget-Friendly' => 'Stays under ₱2,500 a night, local eats, free or low-fee attractions.',
        'Mid-range' => 'Stays of ₱2,500 to ₱7,000 a night. A comfortable balance of value and experience.',
        'Premium' => 'Stays of ₱7,000 a night and up, and signature experiences.',
    ];
    $stayNames = ['Any' => 'Any', 'Hotel' => 'Hotel', 'Resort' => 'Resort', 'Homestay' => 'Homestay / Self-catering'];
    $budgetIcons = ['Budget-Friendly' => 'tag', 'Mid-range' => 'heart', 'Premium' => 'sparkles'];
    // A rough room price for each level, from the same allowances the stay cards use (config/stay-pricing.php),
    // so "Mid-range" means something in pesos. The planner keeps the planned stay in the chosen level (app/Support/StayBudget.php).
    $budgetPrices = [];
    foreach (config('stay-pricing.tier_estimates', []) as $tier => [$low, $high]) {
        $budgetPrices[$tier] = 'Stays '.match ($tier) {
            'Budget-Friendly' => 'under ₱'.number_format($high),
            'Premium' => 'from ₱'.number_format($low),
            default => '₱'.number_format($low).'–'.number_format($high),
        }.' a night';
    }
    $stayIcons = ['Any' => 'map', 'Hotel' => 'building', 'Resort' => 'umbrella', 'Homestay' => 'home'];
    $settingIcons = ['Beach' => 'umbrella', 'Mountain' => 'mountain', 'Inland' => 'leaf', 'Island' => 'map-pin', 'Lake' => 'pool', 'Hot Spring' => 'sun', 'All-Inclusive' => 'sparkles'];
@endphp

<div class="plan-section">
    
    <fieldset class="pc-group">
        <legend>Your budget</legend>
        <p class="pc-help">Used to match stays, dining and activities to your budget. Room prices are a rough guide per room.</p>
        <div class="pc-cards pc-budget-options">
            @foreach ($budgetNotes as $value => $note)
                <label class="pc-card">
                    <input type="radio" name="budget" value="{{ $value }}" @checked($budgetNow === $value) required>
                    <span class="pc-card__icon" aria-hidden="true"><x-icon :name="$budgetIcons[$value]" /></span>
                    <span class="pc-card__text"><strong>{{ $value }}</strong><small>{{ $note }}</small>@isset($budgetPrices[$value])<span class="pc-card__price">{{ $budgetPrices[$value] }}</span>@endisset</span>
                    <span class="pc-card__tick" aria-hidden="true"><x-icon name="check" /></span>
                </label>
            @endforeach
        </div>
    </fieldset>

    <fieldset class="pc-group">
        <legend>Where would you like to stay?</legend>
        <p class="pc-help">Choosing a resort lets you narrow it down by setting.</p>
        <div class="pc-chips pc-stay-options">
            @foreach ($stayNames as $value => $name)
                <label class="pc-chip pc-stay-choice">
                    <input type="radio" name="accommodation_pref" value="{{ $value }}" data-resort-toggle @checked($stayNow === $value) required>
                    <span class="pc-stay-choice__icon" aria-hidden="true"><x-icon :name="$stayIcons[$value]" /></span>
                    <span class="pc-stay-choice__name">{{ $name }}</span>
                    <span class="pc-stay-choice__tick" aria-hidden="true"><x-icon name="check" /></span>
                </label>
            @endforeach
        </div>

        @if ($resortSettings !== [])
            <div class="pc-sub" data-resort-setting-field @unless ($stayNow === 'Resort') hidden @endunless>
                <strong>What kind of resort? <span class="field-optional-hint">Optional</span></strong>
                <span class="pc-help">Only settings we have resorts for are shown.</span>
                <div class="pc-chips">
                    <label class="pc-chip">
                        <input type="radio" name="resort_setting" value="" @checked($settingNow === '')>
                        <x-icon name="umbrella" aria-hidden="true" />
                        <span>Any resort</span>
                    </label>
                    @foreach ($resortSettings as $setting)
                        <label class="pc-chip">
                            <input type="radio" name="resort_setting" value="{{ $setting }}" @checked($settingNow === $setting)>
                            <x-icon :name="$settingIcons[$setting] ?? 'map-pin'" aria-hidden="true" />
                            <span>{{ $setting === 'All-Inclusive' ? 'All Inclusive Resort' : $setting.' Resort' }}</span>
                        </label>
                    @endforeach
                </div>
            </div>
        @endif
    </fieldset>
</div>
