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
<fieldset class="pc-group plan-food-restrictions pc-food-section" id="food-restrictions" data-food-restrictions aria-describedby="food-restrictions-help">
    <legend><span class="pc-food-section__icon" aria-hidden="true"><x-icon name="shield-check" /></span><span>Dietary needs <span class="pc-optional">Optional</span></span></legend>
    <p class="pc-help" id="food-restrictions-help">Choose all that apply. We’ll suggest restaurants with confirmed support.</p>
    @php $restrictionIcons = ['halal' => 'moon', 'vegan' => 'leaf', 'vegetarian' => 'bowl', 'none' => 'x-circle']; @endphp
    <div class="pc-chips pc-chips--food pc-chips--restrictions">
        @foreach (\App\Support\FoodRestrictions::OPTIONS as $key => $label)
            <label class="pc-chip pc-chip--icon">
                <input type="checkbox" name="food_restrictions[]" value="{{ $key }}" @checked(in_array($key, $chosenRestrictions, true))>
                <x-icon :name="$restrictionIcons[$key] ?? 'utensils'" />
                <span>{{ $label }}</span>
            </label>
        @endforeach
    </div>
    <div class="pc-note-field">
        <label for="food_restrictions_note" class="pc-note-label">Allergies or other food restrictions <span class="pc-optional">Optional</span></label>
        {{-- One logical line (Enter does nothing, the server folds whitespace); two visible lines so several items fit on a phone. --}}
        <textarea id="food_restrictions_note" name="food_restrictions_note" rows="2" maxlength="{{ \App\Support\FoodRestrictions::NOTE_MAX }}"
                  autocomplete="off" enterkeyhint="done" class="pc-note" aria-describedby="food-note-help food-restrictions-safety food-restrictions-conflict"
                  placeholder="e.g., peanut allergy, no pork, lactose intolerance">{{ $restrictionNote }}</textarea>
        @error('food_restrictions_note')<p class="field-error">{{ $message }}</p>@enderror
        <p class="pc-note-help" id="food-note-help">These notes do not guarantee a restaurant can accommodate your needs.</p>
        <p class="pc-safety" id="food-restrictions-safety">
            <svg viewBox="0 0 20 20" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true" focusable="false"><circle cx="10" cy="10" r="8"/><path d="M10 9v5M10 6.2v.1" stroke-linecap="round"/></svg>
            <span>Please confirm dietary and allergy details directly with the restaurant.</span>
        </p>
        <p class="pc-safety pc-safety--warn" id="food-restrictions-conflict" data-food-conflict hidden role="status">You ticked None but also typed a restriction. We will still read what you typed and ask you to confirm it.</p>
    </div>
    {{-- How the typed words were read: filled in by the script below, and confirmed here before the plan is built. --}}
    <div data-food-reading aria-live="polite" class="pc-food-reading"></div>
    <input type="hidden" name="food_interpretation_hash" value="" data-food-hash>
    <input type="hidden" name="food_interpretation_ok" value="" data-food-ok>
    {{-- The reading pops up here when "Create my itinerary" is pressed, so the traveller confirms it without going back to this step.
         Inside the form on purpose: the boxes they leave ticked are sent with the plan. --}}
    <dialog class="food-dialog" data-food-dialog aria-labelledby="food-interpretation-title">
        <div data-food-dialog-body></div>
        <div class="food-dialog__actions">
            <button type="button" class="btn food-dialog__edit" data-food-edit>Edit my words</button>
        </div>
    </dialog>
</fieldset>
<style>
    .food-dialog { width: min(560px, calc(100vw - 32px)); max-height: calc(100vh - 48px); overflow: auto; padding: 0; border: 0; border-radius: 16px; box-shadow: 0 24px 60px rgba(0, 0, 0, .25); }
    .food-dialog::backdrop { background: rgba(15, 30, 20, .55); }
    .food-dialog .food-interpretation { margin: 0 !important; border: 0 !important; border-radius: 0 !important; }
    .food-dialog .fi-actions { display: none; }
    .food-dialog__actions { position: sticky; bottom: 0; display: flex; justify-content: space-between; gap: 10px; flex-wrap: wrap; padding: 14px 20px 18px; background: #f4faf4; border-top: 1px solid #d6e7d8; }
    .food-dialog__actions .btn { min-height: 44px; padding-inline: 18px; }
    .food-dialog__edit { background: #fff; border: 1px solid #4c9a57; color: #1f5f2b; }
    @media (max-width: 480px) { .food-dialog__actions .btn { flex: 1; } }
</style>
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
        var dialog = group.querySelector('[data-food-dialog]');
        var dialogBody = group.querySelector('[data-food-dialog-body]');
        var answer = null; // resolves the open popup: true = confirmed, false = edit
        var clearDialog = function () {
            if (!dialog) { return; }
            dialogBody.innerHTML = '';
            var moved = dialog.querySelector('.food-dialog__actions [data-food-confirm]');
            if (moved) { moved.remove(); }
        };
        // The step this section is on is hidden by the time "Create my itinerary" is pressed, and a dialog inside a hidden step is not
        // drawn: keep it a direct child of the form instead (still inside it, so its boxes are sent with the plan).
        var form = group.closest('form');
        if (dialog && form) { form.appendChild(dialog); }
        var reset = function () { confirmedKey = null; ok.value = ''; hash.value = ''; slot.innerHTML = ''; clearDialog(); };
        note.addEventListener('input', function () { reset(); syncHint(); });
        syncHint();
        boxes.forEach(function (b) { b.addEventListener('change', reset); });
        // "That is right" may be in the reading shown here, or in the one the server put at the top of the form: either confirms.
        (group.closest('form') || slot).addEventListener('click', function (event) {
            var button = event.target.closest('[data-food-confirm]');
            if (!button) { return; }
            event.preventDefault();
            event.stopPropagation();
            if (dialog && dialog.contains(button)) {
                // Confirmed in the popup: the plan is built straight away (the wizard goes on once this resolves).
                ok.value = '1';
                hash.value = dialog.querySelector('input[name="food_interpretation_hash"]').value || hash.value;
                confirmedKey = key();
                dialog.close();
                if (answer) { answer(true); answer = null; }
                return;
            }
            ok.value = '1';
            // The reading's own hash travels in this field (the last one of that name wins on the server).
            var own = button.closest('[data-food-interpretation]');
            var ownHash = own && own.querySelector('input[name="food_interpretation_hash"]');
            if (ownHash && ownHash !== hash && ownHash.value) { hash.value = ownHash.value; }
            confirmedKey = key();
            button.disabled = true;
            button.textContent = 'Confirmed ✓';
        });
        if (dialog) {
            var editWords = function () {
                if (dialog.open) { dialog.close(); }
                clearDialog();
                if (answer) { answer(false); answer = null; }
                setTimeout(function () { note.focus(); }, 0);
            };
            dialog.querySelector('[data-food-edit]').addEventListener('click', editWords);
            dialog.addEventListener('cancel', function (event) { event.preventDefault(); editWords(); }); // Escape
        }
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
                hash.value = data.hash;
                ok.value = '';
                if (dialog && typeof dialog.showModal === 'function') {
                    // A popup over the last step: "That is right" goes on to build the plan, "Edit my words" goes back to the words.
                    slot.innerHTML = '';
                    clearDialog();
                    dialogBody.innerHTML = data.html;
                    return await new Promise(function (resolve) {
                        answer = resolve;
                        dialog.showModal();
                        var confirm = dialog.querySelector('[data-food-confirm]');
                        // Both choices side by side at the bottom: "Edit my words" on the left, "That is right" on the right.
                        if (confirm) { confirm.style.marginTop = '0'; dialog.querySelector('.food-dialog__actions').appendChild(confirm); }
                        (confirm || dialog.querySelector('[data-food-edit]')).focus();
                    });
                }
                slot.innerHTML = data.html;
                slot.scrollIntoView({ block: 'center', behavior: 'smooth' });
                return false;
            } catch (e) {
                return true; // the server checks again when the plan is submitted
            }
        };
    })();
</script>
