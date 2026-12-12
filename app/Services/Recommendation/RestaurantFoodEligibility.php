<?php

namespace App\Services\Recommendation;

use App\Models\Restaurant;
use App\Models\RestaurantFoodPreference;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** Eligibility is a gate before ranking. Unknown evidence is never a positive match. */
final class RestaurantFoodEligibility
{
    private const DIET_INGREDIENTS = [
        'vegan' => ['pork', 'beef', 'chicken', 'fish', 'seafood', 'shellfish', 'shrimp', 'egg', 'milk', 'honey', 'gelatin'],
        'vegetarian' => ['pork', 'beef', 'chicken', 'fish', 'seafood', 'shellfish', 'shrimp', 'gelatin'],
        'halal_certified' => ['pork', 'alcohol', 'non_halal_meat'],
        'gluten_free' => ['wheat', 'barley', 'rye'],
    ];

    public function assess(Restaurant $restaurant, array $context, ?Carbon $date = null): array
    {
        // This is the request value populated by Agent 1's middleware. No session flag, link, environment
        // variable or second global setting is read or written by the food eligibility service.
        $demonstration = (bool) config('food_restrictions.demo_mode', false);
        if ($restaurant->getAttribute('is_demonstration') && !$demonstration) {
            return ['status' => 'unknown', 'eligible' => false, 'reason' => 'Demonstration restaurant excluded while demonstration mode is off.',
                'reason_code' => 'demonstration_disabled', 'supports' => [], 'synthetic' => true];
        }
        // Re-filter even an already-loaded relation: switching mode must invalidate old in-memory evidence.
        $syntheticFields = (bool) config('food_restrictions.synthetic_dietary', false);
        $rows = $restaurant->foodPreferences->filter(function ($row) use ($demonstration, $syntheticFields) {
            $origin = $row->getAttribute('data_origin');
            if ($origin === 'demonstration') {
                return $demonstration;
            }

            if ($origin === 'synthetic') {
                return $syntheticFields;
            }
            return $origin === null || $origin === 'verified';
        })->map(function ($row) {
            $copy = clone $row;
            if ($copy->getAttribute('support') === 'not_supported') {
                $copy->status = 'not_supported';
            } elseif (array_key_exists('support', $copy->getAttributes()) && $copy->getAttribute('support') !== 'supported') {
                $copy->status = 'not_confirmed';
            }

            return $copy;
        });
        $copy = clone $restaurant;
        $copy->setRelation('foodPreferences', $rows);
        $result = $this->assessEvidence($copy, $context, $date);
        $used = $rows->firstWhere('id', $result['evidence_id'] ?? null);
        $synthetic = (bool) $restaurant->getAttribute('is_demonstration') || in_array($used?->getAttribute('data_origin'), ['demonstration', 'synthetic'], true);
        if ($result['eligible'] && in_array('halal_certified', $context['requirements'] ?? [], true)) {
            // A simulated certificate also makes an otherwise real meal claim a simulation.
            $certificate = $rows->first(fn ($row) => $row->preference === 'halal_certified'
                && $this->documented($row, $date ?? today('Asia/Manila')) && $this->certificate($row, $date ?? today('Asia/Manila')));
            $synthetic = $synthetic || in_array($certificate?->getAttribute('data_origin'), ['demonstration', 'synthetic'], true);
        }

        return $result + ['synthetic' => $synthetic, 'evidence_origin' => $synthetic ? 'demonstration' : ($used?->getAttribute('data_origin') ?? 'verified'),
            'demonstration_notice' => $synthetic ? 'Synthetic dietary data for an academic prototype; not verified restaurant accommodation.' : null];
    }

    private function assessEvidence(Restaurant $restaurant, array $context, ?Carbon $date = null): array
    {
        $requirements = $context['requirements'] ?? [];
        $result = fn ($status, $reason, $code = null) => ['status' => $status, 'eligible' => $status === 'supported', 'reason' => $reason,
            'reason_code' => $code ?? $status, 'supports' => $status === 'supported' ? $requirements : []];
        if (! empty($context['unresolved'])) {
            return $result('unknown', 'Food restrictions require clarification.');
        }
        if ($requirements === []) {
            return $result('supported', 'No mandatory food restrictions selected.');
        }
        $date ??= today('Asia/Manila');
        $rows = $restaurant->foodPreferences;
        // Explicit negative records always veto a positive claim, including conflicting combined evidence.
        foreach ($rows as $row) {
            if (in_array($row->preference, $requirements, true) && in_array($row->status, ['not_supported', 'unsupported', 'cannot_accommodate'], true)) {
                return $this->documented($row, $date, ['not_supported', 'unsupported', 'cannot_accommodate'])
                    ? $result('not_supported', 'Current documented evidence records a required accommodation as not supported.', 'documented_incompatibility')
                    : $result('unknown', 'An unverified or stale negative claim requires review; compatibility cannot be assumed.', 'negative_claim_unverified');
            }
        }
        $valid = $rows->filter(fn ($r) => $this->documented($r, $date));
        if (in_array('halal_certified', $requirements, true) && ! $valid->contains(fn ($r) => $r->preference === 'halal_certified' && $this->certificate($r, $date))) {
            return $result('unknown', 'No complete halal certificate valid on the meal date.', 'certificate_missing_or_expired');
        }
        // A single reviewed vegetarian/vegan/certified requirement can use the existing plain evidence format.
        if (count($requirements) === 1 && isset(RestaurantFoodPreference::OPTIONS[$requirements[0]])) {
            $match = $valid->first(fn ($r) => $r->preference === $requirements[0]);
            $contradiction = $match && preg_match('/\b(?:contains?|includes?|made with|prepared with)\b/i', $match->evidence)
                && array_intersect($this->ingredients([$match->evidence]), self::DIET_INGREDIENTS[$requirements[0]] ?? []) !== [];
            if ($match && ! $contradiction && ! is_array(json_decode($match->evidence, true)) && ! preg_match('/\b(?:no|not|cannot|does not)\s+(?:offer\s+|support\s+|provide\s+)?'.preg_quote(str_replace('_certified', '', $requirements[0]), '/').'\b/i', $match->evidence)) {
                return ['evidence_id' => $match->id] + $result('supported', 'Current venue-specific evidence supports the selected requirement.');
            }
        }
        // Multiple requirements and all allergies require ONE documented meal option satisfying the complete set.
        $conflicting = !empty($contradiction);
        foreach ($valid as $row) {
            $evidence = json_decode($row->evidence, true);
            if (! is_array($evidence) || ($evidence['version'] ?? null) !== 1 || ! is_string($evidence['statement'] ?? null) || blank($evidence['statement']) || ! is_array($evidence['meal_options'] ?? null)) {
                continue;
            }
            foreach ($evidence['meal_options'] ?? [] as $option) {
                if (! is_array($option) || ! is_string($option['name'] ?? null) || blank($option['name']) || ! is_array($option['supports'] ?? null)
                    || count(array_filter($option['supports'], 'is_string')) !== count($option['supports'])) {
                    continue;
                }
                if (array_diff($requirements, $option['supports']) !== []) {
                    continue;
                }
                if (!empty($option['conflicts'])) {
                    $conflicting = true;
                    continue;
                }
                $allergens = array_map(fn ($r) => substr($r, 8), array_values(array_filter($requirements, fn ($r) => str_starts_with($r, 'allergy_'))));
                $avoid = array_map(fn ($r) => substr($r, 6), array_values(array_filter($requirements, fn ($r) => str_starts_with($r, 'avoid_'))));
                $contains = $option['contains'] ?? null;
                if (! is_array($contains) || count(array_filter($contains, 'is_string')) !== count($contains)) {
                    continue;
                }
                $contains = $this->ingredients($contains);
                $forbidden = $this->related(array_merge($allergens, $avoid));
                foreach ($requirements as $requirement) {
                    $forbidden = array_merge($forbidden, self::DIET_INGREDIENTS[$requirement] ?? []);
                }
                if (array_intersect($contains, $forbidden) !== []) {
                    $conflicting = true;
                    continue;
                }
                if (($option['ingredients_reviewed'] ?? false) !== true || ! is_string($option['preparation_notes'] ?? null) || blank($option['preparation_notes'])) {
                    continue;
                }
                if ($allergens !== [] && (! is_string($option['cross_contact_notes'] ?? null) || blank($option['cross_contact_notes']) || ! is_array($option['allergens_accommodated'] ?? null)
                    || count(array_filter($option['allergens_accommodated'], 'is_string')) !== count($option['allergens_accommodated'])
                    || array_diff($allergens, $option['allergens_accommodated']) !== [])) {
                    continue;
                }

                return ['evidence_id' => $row->id, 'option_name' => $option['name']] + $result('supported', 'One documented meal option supports all requirements. Confirm ingredients and cross-contact with staff; this is not a guarantee of allergen safety.');
            }
        }

        return $conflicting
            ? $result('unknown', 'Conflicting ingredient and accommodation evidence requires review.', 'conflicting_evidence')
            : $result('unknown', 'Insufficient current evidence for a meal satisfying every restriction together.', 'insufficient_evidence');
    }

    private function documented(RestaurantFoodPreference $r, Carbon $date, array $statuses = ['confirmed']): bool
    {
        $day = $date->toDateString();
        $today = today('Asia/Manila');

        return in_array($r->status, $statuses, true) && filter_var($r->source_url, FILTER_VALIDATE_URL)
            && strtolower((string) parse_url($r->source_url, PHP_URL_SCHEME)) === 'https'
            && filled($r->source_name) && filled($r->evidence) && $r->checked_on !== null
            && $r->checked_on->toDateString() <= $today->toDateString()
            && $r->checked_on->toDateString() >= $today->copy()->subDays(config('food_restrictions.evidence_max_age_days', 180))->toDateString()
            && $r->checked_on->toDateString() >= $date->copy()->subDays(config('food_restrictions.evidence_max_age_days', 180))->toDateString()
            && ($r->valid_from === null || $r->valid_from->toDateString() <= $day)
            && ($r->expires_on === null || $r->expires_on->toDateString() >= $day);
    }

    private function certificate(RestaurantFoodPreference $r, Carbon $date): bool
    {
        return filled($r->certifier) && filled($r->certificate_reference) && filled($r->coverage)
            && $r->valid_from !== null && $r->expires_on !== null
            && $r->valid_from->toDateString() <= $date->toDateString() && $r->expires_on->toDateString() >= $date->toDateString();
    }

    private function related(array $ingredients): array
    {
        $groups = [
            ['seafood', 'shellfish', 'shrimp', 'fish', 'crab', 'mussel', 'oyster'],
            ['shellfish', 'shrimp', 'crab', 'mussel', 'oyster'],
            // A broad ingredient label cannot establish absence of a constituent allergen.
            ['shrimp', 'shellfish', 'seafood'], ['fish', 'seafood'],
            ['milk', 'dairy', 'butter', 'cheese', 'casein', 'whey'], ['peanut', 'peanut_oil', 'mani'],
            ['egg', 'albumin', 'mayonnaise'], ['soy', 'soy_sauce', 'tofu'], ['sesame', 'tahini'],
            ['pork', 'lard', 'bacon'], ['wheat', 'semolina'], ['coconut', 'coconut_milk'],
        ];
        $related = $ingredients;
        foreach ($groups as $g) {
            if (in_array($g[0], $ingredients, true)) {
                $related = array_merge($related, $g);
            }
        }

        return array_unique($related);
    }

    private function ingredients(array $values): array
    {
        $keys = [];
        foreach ($values as $value) {
            $keys[] = Str::snake(Str::lower(trim($value)));
            $parsed = app(FoodRestrictionNormalizer::class)->normalize([], 'Allergic to '.$value);
            foreach ($parsed['requirements'] as $key) {
                if (str_starts_with($key, 'allergy_')) {
                    $keys[] = substr($key, 8);
                }
            }
        }

        return array_unique($keys);
    }
}
