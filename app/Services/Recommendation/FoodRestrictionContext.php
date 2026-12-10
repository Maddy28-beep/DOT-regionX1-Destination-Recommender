<?php

namespace App\Services\Recommendation;

use App\Models\TouristPreference;

/** Versioned payload in the existing TEXT accessibility_notes column: no migration or dataset rewrite. */
final class FoodRestrictionContext
{
    public function __construct(private FoodRestrictionNormalizer $normalizer) {}

    public function forPreference(TouristPreference $preference): array
    {
        // The newer planner stores food answers in dedicated columns. Keep the original accepted wrapper readable
        // for old/private plans, and normalize the dedicated answers without trusting a cached interpretation.
        if ($preference->getAttribute('food_restrictions') !== null || filled($preference->getAttribute('food_restrictions_note'))) {
            $selected = array_values(array_filter(array_map(fn ($key) => $key === 'halal' ? 'halal_certified' : $key,
                (array) $preference->food_restrictions), fn ($key) => $key !== 'none'));
            $original = (string) $preference->food_restrictions_note;
            $legacyOther = (string) $preference->healthProfile()->where('consent', true)->value('other_text');
            foreach ([$legacyOther, (string) $this->accessText($preference->accessibility_notes)] as $legacy) {
                if ($this->normalizer->looksDietary($legacy) && !str_contains($original, trim($legacy))) {
                    $original = trim($original.'; '.$legacy, '; ');
                }
            }

            return ['selected' => $selected, 'original' => $original] + $this->normalizer->normalize($selected, $original);
        }
        $stored = json_decode((string) $preference->accessibility_notes, true);
        if (is_array($stored) && ($stored['format'] ?? null) === 'food-restrictions-v1') {
            $food = $stored['food'] ?? null;
            if (! is_array($food) || ! is_array($food['selected'] ?? null) || count(array_filter($food['selected'], 'is_string')) !== count($food['selected']) || ! is_string($food['original'] ?? null)) {
                return ['selected' => [], 'original' => '', 'requirements' => [], 'unresolved' => ['Re-enter incomplete food requirements.']];
            }

            // Derive again rather than trusting old normalization or a cached eligibility decision.
            return array_replace($food, $this->normalizer->normalize($food['selected'] ?? [], $food['original'] ?? ''),
                ! empty($food['confirmation_required']) ? ['unresolved' => ['Re-enter food restrictions before automatic meal recommendations.']] : []);
        }
        $other = (string) $preference->healthProfile()->where('consent', true)->value('other_text');
        $legacy = implode('; ', array_filter([$other, (string) $preference->accessibility_notes], fn ($s) => $this->normalizer->looksDietary($s)));

        if ($legacy === '' && $preference->exists && $preference->itineraries()->whereNotNull('edit_token_hash')->exists()) {
            return ['selected' => [], 'original' => '', 'requirements' => [], 'confirmation_required' => true,
                'unresolved' => ['An older private link may have removed health details. Reconfirm food requirements.']];
        }

        return ['selected' => [], 'original' => $legacy] + $this->normalizer->normalize([], $legacy);
    }

    public function pack(?string $access, array $selected, string $original, bool $confirmedUnrestricted = false): ?string
    {
        $parsed = $this->normalizer->normalize($selected, $original);
        if ($selected === [] && trim($original) === '' && ! $confirmedUnrestricted) {
            return $access;
        }

        return json_encode(['format' => 'food-restrictions-v1', 'access' => $access,
            'food' => ['selected' => $selected, 'original' => $original,
                'confirmed_unrestricted' => $confirmedUnrestricted && $selected === [] && trim($original) === ''] + $parsed], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public function active(array $context): bool
    {
        return ! empty($context['requirements']) || ! empty($context['unresolved']);
    }

    public function accessText(?string $value): ?string
    {
        $stored = json_decode((string) $value, true);

        return is_array($stored) && ($stored['format'] ?? null) === 'food-restrictions-v1' ? (is_string($stored['access'] ?? null) ? $stored['access'] : null) : $value;
    }

    /** Health is deliberately removed from kept plans. Keep a non-sensitive fail-closed flag, never silently lift restrictions. */
    public function clearForKeptPlan(TouristPreference $preference): void
    {
        $active = $this->active($this->forPreference($preference));
        $changes = ['accessibility_notes' => json_encode(['format' => 'food-restrictions-v1', 'access' => null,
            'food' => ['selected' => [], 'original' => '', 'requirements' => [], 'unresolved' => [], 'confirmation_required' => $active,
                'confirmed_unrestricted' => ! $active]], JSON_THROW_ON_ERROR)];
        foreach (['food_restrictions', 'food_restrictions_note', 'food_restrictions_confirmed'] as $field) {
            if (array_key_exists($field, $preference->getAttributes())) {
                $changes[$field] = null;
            }
        }
        $preference->update($changes);
    }
}
