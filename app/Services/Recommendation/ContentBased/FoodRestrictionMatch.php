<?php

namespace App\Services\Recommendation\ContentBased;

use App\Models\Destination;
use App\Models\Restaurant;
use App\Support\DietaryInformation;
use App\Support\FoodRestrictions;
use App\Support\OfficialOnlyMode;

/**
 * The Food Restrictions category of the Preference Match (5 of its 100 points), worked out for one traveller.
 *
 * A destination is not a restaurant, so it has no dietary record of its own. What a traveller's restrictions mean for a destination is
 * whether a meal near it can meet them: the restaurants within food_restrictions.nearby_km of the place. The category is
 *
 *     Food Restriction Match = matched restrictions / selected restrictions        (0 to 1, the best nearby restaurant)
 *     contribution to the Preference Match = Food Restriction Match x 5
 *
 * where "selected" is every mandatory restriction the traveller chose (ticked or typed and confirmed), each counting the same, and
 * "matched" is one the restaurant is a confirmed match for (a binary 1 or 0, see FoodRestrictions::fit). A restaurant a record rules out
 * is not counted.
 *
 * Not applicable, and so left out of the score instead of scored as zero:
 *   - the traveller selected no restriction, or None (nothing to match);
 *   - no restaurant near the destination has any dietary information on file (nothing to judge by: not knowing is not a failing).
 * For a destination where it is not applicable the other categories are re-weighted to fill the 100 points (see
 * ContentBasedRecommendationService::preferenceMatch), so no place is penalised for what we cannot say about it, and no place is given a
 * dietary score it did not earn. This score only ranks destinations. It never decides a meal: a restaurant is assigned as a meal stop
 * only when it meets every selected restriction (ItineraryScheduleBuilder::dietaryMealStop), whatever any score says.
 */
final class FoodRestrictionMatch
{
    /** @var list<array<string, mixed>> */
    private array $restrictions;

    /** @var list<array{lat: float, lng: float, states: array}> */
    private array $restaurants = [];

    private float $radiusKm;

    /** @var array<int, ?float> */
    private array $cache = [];

    private ?array $strictContext;

    /** @var list<array{0: float, 1: float, 2: float|int}> latitude, longitude and share of the requirements met */
    private array $strictValues = [];

    public function __construct(array $restrictions, ?array $strictContext = null, ?\Illuminate\Support\Carbon $mealDate = null)
    {
        $this->strictContext = $strictContext;
        $this->restrictions = FoodRestrictions::mandatory($restrictions);
        $this->radiusKm = (float) config('food_restrictions.nearby_km', 5);

        if (!$this->applies()) {
            return;
        }

        $restaurants = OfficialOnlyMode::apply(Restaurant::publiclyVisible()->with('foodPreferences'))->whereNotNull('latitude')->whereNotNull('longitude')->orderBy('id')->get();
        $states = DietaryInformation::statesFor($restaurants->pluck('id')->all());

        foreach ($restaurants as $restaurant) {
            $this->restaurants[] = ['lat' => (float) $restaurant->latitude, 'lng' => (float) $restaurant->longitude, 'restaurant' => $restaurant, 'states' => $states[$restaurant->id] ?? []];
            if ($strictContext !== null) {
                $known = false;
                $matched = 0;
                $ruledOut = false;
                foreach ($strictContext['requirements'] ?? [] as $requirement) {
                    $assessment = app(\App\Services\Recommendation\RestaurantFoodEligibility::class)->assess($restaurant, ['requirements' => [$requirement]], $mealDate);
                    $known = $known || $assessment['status'] !== 'unknown';
                    $matched += $assessment['eligible'] ? 1 : 0;
                    $ruledOut = $ruledOut || $assessment['status'] === 'not_supported';
                }
                // Only restaurants with something to say are kept, as plain numbers: every destination is compared with each of them.
                if ($known && !$ruledOut) {
                    $this->strictValues[] = [(float) $restaurant->latitude, (float) $restaurant->longitude, $matched / max(1, count($strictContext['requirements'] ?? []))];
                }
            }
        }
    }

    public function applies(): bool
    {
        return $this->strictContext !== null ? !empty($this->strictContext['requirements']) && empty($this->strictContext['unresolved']) : $this->restrictions !== [];
    }

    /** The Food Restriction Match (0 to 1) near a destination, or null where it does not apply. */
    public function forDestination(Destination $destination): ?float
    {
        if (!$this->applies() || $destination->latitude === null || $destination->longitude === null) {
            return null;
        }

        return array_key_exists($destination->id, $this->cache)
            ? $this->cache[$destination->id]
            : $this->cache[$destination->id] = $this->compute((float) $destination->latitude, (float) $destination->longitude);
    }

    private function compute(float $lat, float $lng): ?float
    {
        $best = null;

        if ($this->strictContext !== null) {
            foreach ($this->strictValues as [$rLat, $rLng, $value]) {
                if ($value > ($best ?? -1.0) && $this->km($lat, $lng, $rLat, $rLng) <= $this->radiusKm) {
                    $best = $value;
                }
            }

            return $best === null ? null : (float) $best;
        }

        foreach ($this->restaurants as $row) {
            if ($row['states'] === [] || $this->km($lat, $lng, $row['lat'], $row['lng']) > $this->radiusKm) {
                continue;
            }

            $fit = FoodRestrictions::fit($row['restaurant'], $this->restrictions, $row['states']);

            if (! $fit['conflict']) {
                $best = max($best ?? 0.0, $fit['fit']);
            }
        }

        return $best;
    }

    private function km(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 6371 * 2 * asin(min(1, sqrt($a)));
    }
}
