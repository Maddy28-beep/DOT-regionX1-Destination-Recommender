{{--
    How the traveller's typed food restrictions were read, shown before any plan is built. They confirm it (untick anything that is
    wrong) or change their words and submit again. Nothing typed is ever dropped without being listed here.
    Expects $foodInterpretation (see App\Support\FoodRestrictions::interpret).
--}}
@php
    $typed = array_values(array_filter($foodInterpretation['items'], fn ($r) => $r['typed']));
    $ticked = array_values(array_filter($foodInterpretation['items'], fn ($r) => ! $r['typed']));
    $blocked = $foodInterpretation['conflicts'] !== [];
    $kindWords = ['allergen' => 'allergy, must be met', 'avoid' => 'must be met', 'halal' => 'must be met', 'vegan' => 'must be met', 'vegetarian' => 'must be met', 'other' => 'cannot be checked against restaurants, kept as a note', 'flexible' => 'a preference, not a rule'];
@endphp
<section class="food-interpretation" data-food-interpretation role="alert" aria-labelledby="food-interpretation-title"
         style="margin:0 0 22px; padding:16px 18px; border-radius:14px; background:#eef6ee; border:2px solid #4c9a57;">
    <h2 id="food-interpretation-title" style="margin:0 0 6px; font-size:1.1rem;">Please check how we read your food restrictions</h2>
    <p style="margin:0 0 12px;">You wrote: <q>{{ $note ?? old('food_restrictions_note') }}</q>. We do not build your plan until you confirm this is right.</p>

    @if ($ticked !== [])
        <p style="margin:0 0 6px;"><strong>You ticked:</strong> {{ collect($ticked)->pluck('label')->implode(', ') }}.</p>
    @endif

    @if ($typed !== [])
        <p style="margin:0 0 4px;"><strong>We understood (untick anything that is wrong):</strong></p>
        <ul style="list-style:none; padding:0; margin:0 0 12px;">
            @foreach ($typed as $restriction)
                <li style="margin:4px 0;">
                    <label>
                        <input type="checkbox" name="food_confirmed[]" value="{{ $restriction['key'] }}" checked @disabled($blocked)>
                        <strong>{{ $restriction['label'] }}</strong>
                        <span style="color:#555;">({{ $kindWords[$restriction['kind']] ?? 'must be met' }})</span>
                    </label>
                </li>
            @endforeach
        </ul>
    @endif

    @foreach ($foodInterpretation['ignored'] as $line)
        <p style="margin:2px 0; color:#555;">Not treated as a restriction: {{ $line }}</p>
    @endforeach
    @foreach ($foodInterpretation['notes'] as $line)
        <p style="margin:2px 0;">{{ $line }}</p>
    @endforeach

    @if ($blocked)
        @foreach ($foodInterpretation['conflicts'] as $line)
            <p style="margin:8px 0; color:#9b1c1c;"><strong>{{ $line }}</strong></p>
        @endforeach
        <p style="margin:6px 0 0;">Change your selection or your words above, then we will read them again.</p>
    @else
        <input type="hidden" name="food_interpretation_hash" value="{{ $foodInterpretation['hash'] }}">
        <button type="submit" name="food_interpretation_ok" value="1" class="btn btn-primary" style="margin-top:6px;" data-food-confirm>That is right</button>
        <span style="margin-left:8px; color:#555;">Or change your words above and we will read them again.</span>
    @endif
    <p style="margin:10px 0 0; font-size:.9rem; color:#555;">We read your words on this site only. We can never guarantee allergy safety: always tell the restaurant about an allergy.</p>
</section>
