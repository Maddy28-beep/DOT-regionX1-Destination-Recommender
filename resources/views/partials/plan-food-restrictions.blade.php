{{--
    Food restrictions: straight after "Food you would like". Ticking is optional; "None" cannot be combined with another option
    (the script below keeps them apart, and the server drops "None" if both arrive). The line below is read by fixed rules,
    never sent to an outside service (App\Support\FoodRestrictions).
--}}
@php
    $chosenRestrictions = (array) old('food_restrictions', $preference->food_restrictions ?? []);
    $restrictionNote = old('food_restrictions_note', $preference->food_restrictions_note);
@endphp
<div class="pc-divider" aria-hidden="true"></div>
<fieldset class="pc-group plan-food-restrictions" id="food-restrictions" data-food-restrictions aria-describedby="food-restrictions-help">
    <legend>Food restrictions <span class="pc-optional">(Optional)</span></legend>
    <p class="pc-help" id="food-restrictions-help">Select your dietary restrictions. Only restaurants with confirmed support for your selected restrictions will be eligible for automatic meal recommendations.</p>
    <div class="pc-chips pc-chips--food">
        @foreach (\App\Support\FoodRestrictions::OPTIONS as $key => $label)
            <label class="pc-chip">
                <input type="checkbox" name="food_restrictions[]" value="{{ $key }}" @checked(in_array($key, $chosenRestrictions, true))>
                <span>{{ $label }}</span>
            </label>
        @endforeach
    </div>
    <div class="pc-note-field">
        <label for="food_restrictions_note" class="pc-note-label">Additional food restrictions or allergies <span class="pc-optional">(Optional)</span></label>
        {{-- One logical line (Enter does nothing, the server folds whitespace); two visible lines so several items fit on a phone. --}}
        <textarea id="food_restrictions_note" name="food_restrictions_note" rows="2" maxlength="{{ \App\Support\FoodRestrictions::NOTE_MAX }}"
                  autocomplete="off" enterkeyhint="done" class="pc-note" aria-describedby="food-restrictions-safety food-restrictions-conflict"
                  placeholder="e.g., peanut allergy, no pork, lactose intolerance">{{ $restrictionNote }}</textarea>
        @error('food_restrictions_note')<p class="field-error">{{ $message }}</p>@enderror
        <p class="pc-safety" id="food-restrictions-safety">
            <svg viewBox="0 0 20 20" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true" focusable="false"><circle cx="10" cy="10" r="8"/><path d="M10 9v5M10 6.2v.1" stroke-linecap="round"/></svg>
            <span>For your safety, please confirm dietary and allergy information directly with the restaurant.</span>
        </p>
        <p class="pc-safety pc-safety--warn" id="food-restrictions-conflict" data-food-conflict hidden role="status">You ticked None but also typed a restriction. We will still read what you typed and ask you to confirm it.</p>
    </div>
    {{-- How the typed words were read: filled in by the script below, and confirmed here before the plan is built. --}}
    <div data-food-reading aria-live="polite" class="pc-food-reading"></div>
    <input type="hidden" name="food_interpretation_hash" value="" data-food-hash>
    <input type="hidden" name="food_interpretation_ok" value="" data-food-ok>
</fieldset>
<script>
    (function () {
        var group = document.querySelector('[data-food-restrictions]');
        if (!group) { return; }
        var boxes = group.querySelectorAll('input[type="checkbox"]');
        var note = group.querySelector('#food_restrictions_note');
        var none = group.querySelector('input[value="none"]');
        var conflict = group.querySelector('[data-food-conflict]');
        var syncHint = function () { conflict.hidden = !(none && none.checked && note.value.trim() !== ''); };
        boxes.forEach(function (box) {
            box.addEventListener('change', function () {
                if (box.checked) {
                    boxes.forEach(function (other) {
                        // "None" excludes everything else, and anything else excludes "None".
                        if (other !== box && ((box.value === 'none') || (other.value === 'none'))) { other.checked = false; }
                    });
                }
                syncHint();
            });
        });
        // Typed words are read back before the plan is built (the planner page asks confirmFoodReading() before it submits).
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
        note.addEventListener('input', function () { reset(); syncHint(); });
        syncHint();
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
