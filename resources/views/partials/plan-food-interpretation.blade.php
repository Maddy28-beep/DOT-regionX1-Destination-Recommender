{{--
    How the traveller's typed food restrictions were read, shown before any plan is built. They confirm it (untick anything that is
    wrong) or change their words and submit again. Nothing typed is ever dropped without being listed here.
    Shown as a popup over the planner when "Create my itinerary" is pressed (partials/plan-food-restrictions.blade.php), or at the
    top of the form when the page was sent without its script.
    Expects $foodInterpretation (see App\Support\FoodRestrictions::interpret).
--}}
@php
    $typed = array_values(array_filter($foodInterpretation['items'], fn ($r) => $r['typed']));
    $ticked = array_values(array_filter($foodInterpretation['items'], fn ($r) => ! $r['typed']));
    $blocked = $foodInterpretation['conflicts'] !== [];
    // What each kind means for the plan, in a word (the badge) and a sentence (the line under it).
    $kinds = [
        'allergen' => ['Allergy', 'is-allergy', 'Only restaurants confirmed safe for it are suggested.'],
        'avoid' => ['Must avoid', 'is-rule', 'Only restaurants confirmed to avoid it are suggested.'],
        'halal' => ['Must be met', 'is-rule', 'Only restaurants confirmed for it are suggested.'],
        'vegan' => ['Must be met', 'is-rule', 'Only restaurants confirmed for it are suggested.'],
        'vegetarian' => ['Must be met', 'is-rule', 'Only restaurants confirmed for it are suggested.'],
        'other' => ['Note only', 'is-note', 'We cannot check restaurants for this, so we keep it as a note.'],
        'flexible' => ['Preference', 'is-pref', 'A preference, not a rule: it helps choose, it never rules a place out.'],
    ];
    $hasAllergy = collect($foodInterpretation['items'])->contains(fn ($r) => ($r['kind'] ?? null) === 'allergen' || str_starts_with((string) ($r['key'] ?? ''), 'avoid:'));
@endphp
<section class="food-interpretation" data-food-interpretation role="alert" aria-labelledby="food-interpretation-title">
    <header class="fi-head">
        <span class="fi-head__icon" aria-hidden="true"><x-icon name="utensils" /></span>
        <div>
            <p class="fi-eyebrow">Before we build your plan</p>
            <h2 id="food-interpretation-title" class="fi-title">Please check how we read your food restrictions</h2>
        </div>
    </header>

    <div class="fi-quote">
        <span class="fi-quote__label">You wrote</span>
        <q>{{ $note ?? old('food_restrictions_note') }}</q>
    </div>

    <p class="fi-list-title">Your food restrictions <span>untick anything we got wrong</span></p>
    <ul class="fi-list">
        @foreach ($ticked as $restriction)
            @php [$badge, $class, $means] = $kinds[$restriction['kind']] ?? $kinds['avoid']; @endphp
            <li class="fi-item is-ticked">
                <span class="fi-item__check" aria-hidden="true"><x-icon name="check" /></span>
                <span class="fi-item__text">
                    <strong>{{ $restriction['label'] }}</strong>
                    <small>You ticked this. {{ $means }}</small>
                </span>
                <span class="fi-badge {{ $class }}">{{ $badge }}</span>
            </li>
        @endforeach
        @foreach ($typed as $restriction)
            @php [$badge, $class, $means] = $kinds[$restriction['kind']] ?? $kinds['avoid']; @endphp
            <li>
                <label class="fi-item">
                    <input type="checkbox" name="food_confirmed[]" value="{{ $restriction['key'] }}" checked @disabled($blocked)>
                    <span class="fi-item__text">
                        <strong>{{ $restriction['label'] }}</strong>
                        <small>From what you wrote. {{ $means }}</small>
                    </span>
                    <span class="fi-badge {{ $class }}">{{ $badge }}</span>
                </label>
            </li>
        @endforeach
    </ul>

    @foreach ($foodInterpretation['ignored'] as $line)
        <p class="fi-muted">Not treated as a restriction: {{ $line }}</p>
    @endforeach
    @foreach ($foodInterpretation['notes'] as $line)
        <p class="fi-muted">{{ $line }}</p>
    @endforeach

    @if ($blocked)
        <div class="fi-conflict">
            <x-icon name="x-circle" aria-hidden="true" />
            <div>
                @foreach ($foodInterpretation['conflicts'] as $line)
                    <p><strong>{{ $line }}</strong></p>
                @endforeach
                <p>Change your selection or your words above, then we will read them again.</p>
            </div>
        </div>
    @endif

    <div class="fi-safety {{ $hasAllergy ? 'is-strong' : '' }}">
        <x-icon name="alert-triangle" aria-hidden="true" />
        <p>We read your words on this site only. We can never guarantee allergy safety: always tell the restaurant about an allergy.</p>
    </div>

    @unless ($blocked)
        <div class="fi-actions">
            <input type="hidden" name="food_interpretation_hash" value="{{ $foodInterpretation['hash'] }}">
            <span data-food-change-hint class="fi-muted">Or change your words above and we will read them again.</span>
            <button type="submit" name="food_interpretation_ok" value="1" class="btn btn-primary fi-confirm" data-food-confirm>That is right</button>
        </div>
    @endunless
</section>
<style>
    .food-interpretation { margin: 0 0 22px; padding: 20px; border-radius: 16px; background: #f4faf4; border: 2px solid #4c9a57; color: #1d2b20; }
    .fi-head { display: flex; gap: 12px; align-items: center; margin-bottom: 14px; }
    .fi-head__icon { flex: none; display: grid; place-items: center; width: 44px; height: 44px; border-radius: 12px; background: #0f6b3a; color: #fff; }
    .fi-head__icon svg { width: 22px; height: 22px; }
    .fi-eyebrow { margin: 0; font-size: .78rem; font-weight: 600; letter-spacing: .04em; text-transform: uppercase; color: #3f7d4a; }
    .fi-title { margin: 2px 0 0; font-size: 1.12rem; line-height: 1.3; }
    .fi-quote { display: flex; flex-wrap: wrap; gap: 6px 10px; align-items: baseline; margin: 0 0 14px; padding: 10px 12px; border-radius: 10px; background: #fff; border: 1px dashed #9cc7a3; }
    .fi-quote__label { font-size: .78rem; font-weight: 600; color: #5b6b5e; text-transform: uppercase; letter-spacing: .04em; }
    .fi-quote q { font-weight: 600; }
    .fi-list-title { margin: 0 0 8px; font-weight: 700; }
    .fi-list-title span { font-weight: 400; font-size: .85rem; color: #5b6b5e; margin-left: 4px; }
    .fi-list { list-style: none; margin: 0 0 12px; padding: 0; display: grid; gap: 8px; }
    .fi-item { display: flex; gap: 12px; align-items: center; padding: 10px 12px; border-radius: 12px; background: #fff; border: 1px solid #d6e7d8; cursor: pointer; }
    .fi-item.is-ticked { cursor: default; }
    .fi-item input { flex: none; width: 20px; height: 20px; accent-color: #0f6b3a; margin: 0; }
    .fi-item:has(input:not(:checked)) { opacity: .55; }
    .fi-item:has(input:not(:checked)) strong { text-decoration: line-through; }
    .fi-item__check { flex: none; display: grid; place-items: center; width: 20px; height: 20px; border-radius: 5px; background: #0f6b3a; color: #fff; }
    .fi-item__check svg { width: 14px; height: 14px; }
    .fi-item__text { flex: 1; min-width: 0; display: grid; gap: 2px; }
    .fi-item__text strong { text-transform: capitalize; }
    .fi-item__text small { color: #5b6b5e; font-size: .82rem; line-height: 1.35; }
    .fi-badge { flex: none; padding: 3px 9px; border-radius: 999px; font-size: .75rem; font-weight: 700; white-space: nowrap; }
    .fi-badge.is-allergy { background: #fde8e8; color: #9b1c1c; }
    .fi-badge.is-rule { background: #e3f1e5; color: #1f5f2b; }
    .fi-badge.is-note { background: #eeeeee; color: #555; }
    .fi-badge.is-pref { background: #e6effb; color: #1e4f8f; }
    .fi-muted { margin: 2px 0; color: #5b6b5e; font-size: .9rem; }
    .fi-conflict { display: flex; gap: 10px; margin: 10px 0; padding: 10px 12px; border-radius: 10px; background: #fdecec; color: #9b1c1c; }
    .fi-conflict svg { flex: none; width: 20px; height: 20px; margin-top: 2px; }
    .fi-conflict p { margin: 0 0 4px; }
    .fi-safety { display: flex; gap: 10px; align-items: flex-start; margin: 12px 0 0; padding: 10px 12px; border-radius: 10px; background: #fff8e6; color: #6b4e00; font-size: .85rem; }
    .fi-safety.is-strong { background: #fff1d6; border: 1px solid #f0c36a; }
    .fi-safety svg { flex: none; width: 18px; height: 18px; margin-top: 1px; }
    .fi-safety p { margin: 0; }
    .fi-actions { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between; margin-top: 14px; }
    @media (max-width: 480px) {
        .food-interpretation { padding: 16px; }
        .fi-item { flex-wrap: wrap; }
        .fi-item .fi-badge { margin-left: 32px; }
    }
</style>
