<?php

namespace App\Services\Recommendation\Itinerary;

/**
 * The restaurant recommendation score: how well an ELIGIBLE restaurant suits a meal, from the traveller's flexible preferences only.
 *
 * Eligibility is not part of the score. A restaurant is eligible only when no record rules it out and every mandatory food restriction
 * (halal, vegan, vegetarian, an allergy...) is confirmed for it (Food Restriction Match = matched / selected = 1, see FoodRestrictions::fit).
 * Mandatory restrictions are a gate, never a weight, so no score, threshold or fallback can buy back an unmet one. The score then ranks what
 * is eligible, and the adaptive threshold (config food_restrictions.restaurant.thresholds) decides how it is described.
 *
 *     R = sum(w_k * s_k) / sum(w_k)         over the components that apply, 0 <= R <= 1
 *
 *   proximity  s = 1 - km / search radius   how close it is to where the traveller will be (always applies)   w = 50
 *   cuisine    s = 1 or 0                    serves the cuisine the traveller would like (only when one was named) w = 25
 *   budget     s = 1, 0.5 or 0               its price tier against the traveller's budget (only when the tier is recorded) w = 25
 *
 * A component that does not apply is left out and the others scale to fill, so a traveller who named no cuisine, or a restaurant with no
 * recorded price, is never scored down for it. Explained, with worked examples, in docs/FOOD_RESTRICTIONS.md.
 */
final class RestaurantScore
{
    private const TIER_ORDER = ['free' => 0, 'budget-friendly' => 1, 'budget' => 1, 'mid-range' => 2, 'premium' => 3];

    /** @return array{proximity: int, cuisine: int, budget: int} */
    public static function weights(): array
    {
        return [
            'proximity' => (int) config('food_restrictions.restaurant.weights.proximity', 50),
            'cuisine' => (int) config('food_restrictions.restaurant.weights.cuisine', 25),
            'budget' => (int) config('food_restrictions.restaurant.weights.budget', 25),
        ];
    }

    /** The thresholds from strictest to most relaxed, as fractions (0.75, 0.60, 0.45). Below the last, the closest eligible restaurant is used. */
    public static function thresholds(): array
    {
        $t = array_map('floatval', (array) config('food_restrictions.restaurant.thresholds', [0.75, 0.60, 0.45]));
        rsort($t);

        return array_values($t);
    }

    /**
     * @param  float  $km  distance from where the traveller will be
     * @param  float  $radiusKm  the meal search radius
     * @param  bool|null  $cuisine  serves the cuisine asked for; null when none was asked for
     * @return array{score: float, gaps: list<string>, parts: array<string, float>}
     */
    public static function score(float $km, float $radiusKm, ?bool $cuisine, ?string $restaurantTier, ?string $budget, ?string $cuisineName = null): array
    {
        $w = self::weights();
        $parts = ['proximity' => max(0.0, min(1.0, 1 - $km / max($radiusKm, 0.1)))];
        $gaps = [];

        if ($parts['proximity'] < 0.5) {
            $gaps[] = 'it is not among the nearest';
        } elseif ($parts['proximity'] < 0.75) {
            $gaps[] = 'it is a little farther away than ideal';
        }

        if ($cuisine !== null) {
            $parts['cuisine'] = $cuisine ? 1.0 : 0.0;
            if (! $cuisine) {
                $gaps[] = 'it does not serve '.($cuisineName ?? 'the cuisine you asked for');
            }
        }

        $tier = self::TIER_ORDER[mb_strtolower(trim((string) $restaurantTier))] ?? null;
        $want = self::TIER_ORDER[mb_strtolower(trim((string) $budget))] ?? null;

        if ($tier !== null && $want !== null) {
            $diff = abs($tier - $want);
            $parts['budget'] = $diff === 0 ? 1.0 : ($diff === 1 ? 0.5 : 0.0);
            if ($diff > 0) {
                $gaps[] = 'its prices are '.($tier > $want ? 'above' : 'below').' the budget you chose';
            }
        }

        $sum = $total = 0.0;
        foreach ($parts as $key => $s) {
            $sum += $w[$key] * $s;
            $total += $w[$key];
        }

        return ['score' => $total > 0 ? round($sum / $total, 4) : 0.0, 'gaps' => $gaps, 'parts' => $parts];
    }

    /**
     * Which threshold a score meets: 0 for the first (full match of the preferences), 1 and 2 for the relaxed ones, or count(thresholds)
     * when it meets none (the closest eligible restaurant, used last).
     */
    public static function level(float $score): int
    {
        foreach (self::thresholds() as $i => $t) {
            if ($score + 1e-9 >= $t) {
                return $i;
            }
        }

        return count(self::thresholds());
    }
}
