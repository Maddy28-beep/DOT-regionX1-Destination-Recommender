{{--
    Food restrictions: straight after "Food you would like". Ticking is optional; "None" cannot be combined with another option
    (the script below keeps them apart, and the server drops "None" if both arrive). The line below is read by fixed rules,
    never sent to an outside service (App\Support\FoodRestrictions).
--}}
@php
    $chosenRestrictions = (array) old('food_restrictions', $preference->food_restrictions ?? []);
    $restrictionNote = old('food_restrictions_note', $preference->food_restrictions_note);
@endphp
<fieldset class="pc-group plan-food-restrictions" id="food-restrictions" data-food-restrictions>
    <legend>Food restrictions <span class="field-optional-hint">Optional. We only suggest restaurants that do not go against them.</span></legend>
    <div class="pc-chips">
        @foreach (\App\Support\FoodRestrictions::OPTIONS as $key => $label)
            <label class="pc-chip">
                <input type="checkbox" name="food_restrictions[]" value="{{ $key }}" @checked(in_array($key, $chosenRestrictions, true))>
                <span>{{ $label }}</span>
            </label>
        @endforeach
    </div>
    <div class="field" style="margin-top:12px;">
        <label for="food_restrictions_note" class="sr-only">Additional food restrictions or allergies</label>
        {{-- Two lines tall so the whole placeholder reads on a phone; one logical line (Enter does nothing, the server folds whitespace). --}}
        <textarea id="food_restrictions_note" name="food_restrictions_note" rows="2" maxlength="{{ \App\Support\FoodRestrictions::NOTE_MAX }}"
                  autocomplete="off" enterkeyhint="done" style="resize:none; width:100%;"
                  placeholder="Please specify any additional food restrictions or allergies.">{{ $restrictionNote }}</textarea>
        @error('food_restrictions_note')<p class="field-error">{{ $message }}</p>@enderror
    </div>
    {{-- How the typed words were read: filled in by the script below, and confirmed here before the plan is built. --}}
    <div data-food-reading aria-live="polite" style="margin-top:12px;"></div>
    <input type="hidden" name="food_interpretation_hash" value="" data-food-hash>
    <input type="hidden" name="food_interpretation_ok" value="" data-food-ok>
</fieldset>
<script>
    (function () {
        var group = document.querySelector('[data-food-restrictions]');
        if (!group) { return; }
        var boxes = group.querySelectorAll('input[type="checkbox"]');
        boxes.forEach(function (box) {
            box.addEventListener('change', function () {
                if (!box.checked) { return; }
                boxes.forEach(function (other) {
                    // "None" excludes everything else, and anything else excludes "None".
                    if (other !== box && ((box.value === 'none') || (other.value === 'none'))) { other.checked = false; }
                });
            });
        });
        // Typed words are read back before the plan is built (the planner page asks confirmFoodReading() before it submits).
        var note = group.querySelector('#food_restrictions_note');
        note.addEventListener('keydown', function (event) { if (event.key === 'Enter') { event.preventDefault(); } });
        var slot = group.querySelector('[data-food-reading]');
        var hash = group.querySelector('[data-food-hash]');
        var ok = group.querySelector('[data-food-ok]');
        var url = @json(route('plan.food-interpretation'));
        var token = @json(csrf_token());
        var confirmedKey = null;
        var key = function () {
            var ticked = [];
            boxes.forEach(function (b) { if (b.checked) { ticked.push(b.value); } });
            return JSON.stringify([ticked, note.value.trim()]);
        };
        var reset = function () { confirmedKey = null; ok.value = ''; hash.value = ''; slot.innerHTML = ''; };
        note.addEventListener('input', reset);
        boxes.forEach(function (b) { b.addEventListener('change', reset); });
        slot.addEventListener('click', function (event) {
            var button = event.target.closest('[data-food-confirm]');
            if (!button) { return; }
            event.preventDefault();
            event.stopPropagation();
            ok.value = '1';
            confirmedKey = key();
            button.disabled = true;
            button.textContent = 'Confirmed ✓';
        });
        window.confirmFoodReading = async function () {
            if (note.value.trim() === '') { reset(); return true; }
            if (confirmedKey === key()) { return true; }
            try {
                var body = new FormData();
                boxes.forEach(function (b) { if (b.checked) { body.append('food_restrictions[]', b.value); } });
                body.append('food_restrictions_note', note.value);
                var response = await fetch(url, { method: 'POST', body: body, headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token }, credentials: 'same-origin' });
                var data = await response.json();
                if (!response.ok) { return true; } // the server refuses what it cannot read; the submit then shows its message
                if (!data.needed) { reset(); return true; }
                slot.innerHTML = data.html;
                hash.value = data.hash;
                ok.value = '';
                slot.scrollIntoView({ block: 'center', behavior: 'smooth' });
                return false;
            } catch (e) {
                return true; // the server checks again when the plan is submitted
            }
        };
    })();
</script>
