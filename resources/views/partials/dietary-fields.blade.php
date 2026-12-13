{{--
    Dietary information for a restaurant, three states per attribute (Supported, Not supported, Unknown; Unknown until something is
    said). Used in two modes:
      $mode = 'declare'  the owner declares; it waits for DOT's review and is then shown as "declared by the establishment".
      $mode = 'verify'   a DOT administrator records independently verified information, which needs a source, evidence and a date.
    Expects $mode, $current (App\Support\DietaryInformation::editable), optional $description and $staged (the owner's unsent draft).
--}}
@php
    use App\Models\RestaurantFoodPreference as Rec;
    $verify = $mode === 'verify';
    $staged = $staged ?? [];
    $field = fn (string $attribute, string $name, $fallback = null) => old("dietary.$attribute.$name", $staged[$attribute][$name] ?? $fallback);
@endphp
<div class="dietary-fields">
    <p class="field-hint" style="margin:0 0 10px;">
        @if ($verify)
            Record what an independent source confirms. Every supported or not supported answer needs the source, what it says and the date it was checked.
            Leave Unknown where nothing is confirmed. Information the establishment declared is shown as such until you verify it here.
        @else
            Tell travellers and the trip planner what you can really offer. Everything starts as Unknown. DOT reviews your changes before they go live,
            and your answers are shown as &ldquo;declared by the establishment&rdquo; until DOT verifies them. Never tick Supported for an allergen unless your kitchen can really accommodate it.
        @endif
    </p>

    @foreach (\App\Support\DietaryInformation::sections() as $title => $attributes)
        <h3 style="margin:14px 0 6px; font-size:1rem;">{{ $title }}</h3>
        @foreach ($attributes as $attribute => $label)
            @php
                $row = $current[$attribute];
                $locked = ! $verify && $row['origin'] === Rec::VERIFIED;
                $support = old("dietary.$attribute.support", $staged[$attribute]['support'] ?? $row['support']);
                $model = $row['row'];
            @endphp
            <fieldset class="dietary-row" style="border:1px solid var(--border, #ddd); border-radius:10px; padding:10px 12px; margin:0 0 8px;">
                <legend style="padding:0 6px; font-weight:600;">
                    {{ $label }}{{ $title === 'Allergen information' ? ' (can the kitchen accommodate a guest with this allergy?)' : '' }}
                    @php($shown = $row['shown'] ?? $row)
                    @if ($shown['support'] !== Rec::UNKNOWN)
                        <small style="font-weight:400; color:#555;">· now: {{ \App\Support\DietaryInformation::label($shown['support']) }} ({{ \App\Support\DietaryInformation::originLabel($shown['origin']) }})</small>
                    @endif
                </legend>
                @if ($locked)
                    <p style="margin:0;">Verified by DOT: <strong>{{ \App\Support\DietaryInformation::label($row['support']) }}</strong>. To change verified information, contact DOT.</p>
                @else
                    <div style="display:flex; flex-wrap:wrap; gap:14px;">
                        @foreach (Rec::SUPPORT_STATES as $state => $stateLabel)
                            <label><input type="radio" name="dietary[{{ $attribute }}][support]" value="{{ $state }}" @checked($support === $state)> {{ $stateLabel }}</label>
                        @endforeach
                    </div>
                    <details style="margin-top:8px;" @if ($errors->has("dietary.$attribute.*") || filled($field($attribute, 'evidence', $model?->evidence))) open @endif>
                        <summary style="cursor:pointer;">{{ $verify ? 'Source and evidence' : 'Supporting information or certificate (optional)' }}</summary>
                        <div class="field" style="margin-top:6px;">
                            @if ($verify)
                                <label>Source name <input type="text" name="dietary[{{ $attribute }}][source_name]" maxlength="150" value="{{ $field($attribute, 'source_name', $model?->source_name) }}" class="form-control"></label>
                                <label>Source link (https) <input type="url" name="dietary[{{ $attribute }}][source_url]" maxlength="500" value="{{ $field($attribute, 'source_url', $model?->source_url) }}" class="form-control"></label>
                                <label>Date checked <input type="date" name="dietary[{{ $attribute }}][checked_on]" max="{{ today()->toDateString() }}" value="{{ $field($attribute, 'checked_on', $model?->checked_on?->toDateString()) }}" class="form-control"></label>
                            @endif
                            <label>{{ $verify ? 'What the source says' : 'Details (for example how it is done, or a certificate number)' }}
                                <textarea name="dietary[{{ $attribute }}][evidence]" rows="2" maxlength="500" class="form-control">{{ $field($attribute, 'evidence', $model?->evidence) }}</textarea></label>
                            @if ($attribute === 'halal_certified')
                                <label>Certifying body <input type="text" name="dietary[{{ $attribute }}][certifier]" maxlength="150" value="{{ $field($attribute, 'certifier', $model?->certifier) }}" class="form-control"></label>
                                <label>Certificate number <input type="text" name="dietary[{{ $attribute }}][certificate_reference]" maxlength="150" value="{{ $field($attribute, 'certificate_reference', $model?->certificate_reference) }}" class="form-control"></label>
                                <label>Valid until <input type="date" name="dietary[{{ $attribute }}][expires_on]" value="{{ $field($attribute, 'expires_on', $model?->expires_on?->toDateString()) }}" class="form-control"></label>
                                @if ($verify)
                                    <label>What the certificate covers <input type="text" name="dietary[{{ $attribute }}][coverage]" maxlength="300" value="{{ $field($attribute, 'coverage', $model?->coverage) }}" class="form-control"></label>
                                    <label>Valid from <input type="date" name="dietary[{{ $attribute }}][valid_from]" value="{{ $field($attribute, 'valid_from', $model?->valid_from?->toDateString()) }}" class="form-control"></label>
                                @endif
                            @endif
                            @foreach ($errors->get("dietary.$attribute.*") as $messages)
                                @foreach ($messages as $message)<p class="field-error">{{ $message }}</p>@endforeach
                            @endforeach
                        </div>
                    </details>
                @endif
            </fieldset>
        @endforeach
    @endforeach

    <div class="field" style="margin-top:12px;">
        <label for="dietary_description">Additional dietary description <span class="field-optional-hint">Optional</span></label>
        <textarea id="dietary_description" name="dietary_description" rows="3" maxlength="500" class="form-control"
                  placeholder="For example: separate fryer for fish; vegan menu on request; no pork is ever cooked in the kitchen.">{{ old('dietary_description', $description ?? '') }}</textarea>
    </div>
</div>
