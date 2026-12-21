<?php

namespace App\Support;

use App\Models\Destination;
use App\Models\Itinerary;
use App\Models\TouristPreference;
use App\Services\Recommendation\ContentBased\ContentBasedRecommendationService;
use App\Services\Recommendation\ContentBased\InterestCoverage;

/**
 * What a finished plan does NOT fully match, worked out from the saved trip itself so the page can say so plainly:
 * the stops that lie beyond the distance the traveller chose, and the interests no stop covers. Nothing here changes a
 * plan or scores a place; it only tells the traveller where the plan is the closest available rather than an exact fit.
 */
final class PlanFitNotices
{
    /**
     * Stops farther from where the trip starts than the traveller's distance choice allows.
     *
     * @return array{radius_km: int, stops: list<array{id: int, name: string, km: int}>, nearest_km: int, furthest_km: int}|null
     */
    public static function beyondDistance(Itinerary $itinerary, TouristPreference $preference): ?array
    {
        $radius = ContentBasedRecommendationService::radiusKm($preference->distance_pref, $preference->transport_pref);

        // The Remote choice has no limit, and a package is a fixed tour, not a trip built around a distance.
        if ($radius === null || $itinerary->package_id) {
            return null;
        }

        $origin = $preference->origin() ?? ['lat' => ContentBasedRecommendationService::DEFAULT_ORIGIN_LAT, 'lng' => ContentBasedRecommendationService::DEFAULT_ORIGIN_LNG];

        $stops = self::stops($itinerary)
            ->filter(fn (Destination $d) => $d->latitude !== null && $d->longitude !== null)
            ->map(fn (Destination $d) => ['id' => $d->id, 'name' => $d->name, 'km' => self::km($origin['lat'], $origin['lng'], (float) $d->latitude, (float) $d->longitude)])
            ->filter(fn (array $row) => $row['km'] > $radius)
            ->sortBy('km')
            ->map(fn (array $row) => ['id' => $row['id'], 'name' => $row['name'], 'km' => (int) round($row['km'])])
            ->values();

        if ($stops->isEmpty()) {
            return null;
        }

        return [
            'radius_km' => (int) round($radius),
            'stops' => $stops->all(),
            'nearest_km' => $stops->first()['km'],
            'furthest_km' => $stops->last()['km'],
        ];
    }

    /**
     * The interests the traveller picked that none of the plan's stops covers, and the stops that cover none of them.
     * Null when every interest has a stop, or when no interests were picked.
     *
     * @return array{missing: list<string>, unmatched_stops: list<string>}|null
     */
    public static function interestFit(Itinerary $itinerary, TouristPreference $preference): ?array
    {
        $interests = $itinerary->package_id ? [] : array_values(array_unique(array_filter($preference->activities->pluck('activity')->all())));

        if ($interests === []) {
            return null;
        }

        $stops = self::stops($itinerary);

        if ($stops->isEmpty()) {
            return null;
        }

        $missing = array_values(array_filter($interests, fn (string $interest) => ! $stops->contains(fn (Destination $d) => InterestCoverage::covers($d, $interest))));
        $unmatched = $stops->reject(fn (Destination $d) => collect($interests)->contains(fn (string $interest) => InterestCoverage::covers($d, $interest)))
            ->map(fn (Destination $d) => $d->name)->values()->all();

        return $missing === [] ? null : ['missing' => $missing, 'unmatched_stops' => $unmatched];
    }

    /**
     * What the plan's meals mean for the traveller's food restrictions, or null when they declared none. Counted from the saved meals, so
     * it describes the plan on screen: meals at a restaurant that is a confirmed match, and meals where no restaurant could be confirmed
     * (the meal is the traveller's own choice, with unverified alternatives listed).
     *
     * @return array{mandatory: list<string>, flexible: list<string>, other: list<string>, meals: int, matched_meals: int, unmatched_meals: int, demo: bool}|null
     */
    public static function foodRestrictions(Itinerary $itinerary, TouristPreference $preference): ?array
    {
        $all = FoodRestrictions::for($preference);

        if ($all === []) {
            return null;
        }

        $mandatory = FoodRestrictions::mandatory($all);
        $matched = $unmatched = $closest = 0;
        $demo = false;
        $meals = $itinerary->items()->where('kind', 'meal')->with('restaurant')->get();
        $states = $mandatory === [] ? [] : DietaryInformation::statesFor($meals->pluck('restaurant_id')->filter()->unique()->values()->all());

        foreach ($mandatory === [] ? [] : $meals as $meal) {
            $fit = $meal->restaurant ? FoodRestrictions::fit($meal->restaurant, $mandatory, $states[$meal->restaurant_id] ?? []) : null;

            if ($fit && $fit['full'] && ! $fit['conflict']) {
                $matched++;
                $closest += (int) (($meal->meal_match['level'] ?? 0) > 0);
                $demo = $demo || in_array('demonstration', $fit['basis'], true);
            } else {
                $unmatched++;
            }
        }

        return [
            'mandatory' => array_column(array_filter($mandatory, fn ($r) => $r['kind'] !== 'other'), 'label'),
            'flexible' => array_column(array_filter($all, fn ($r) => ! $r['mandatory']), 'label'),
            'other' => array_column(array_filter($all, fn ($r) => $r['kind'] === 'other'), 'label'),
            'meals' => $meals->count(),
            'matched_meals' => $matched,
            'unmatched_meals' => $unmatched,
            // Meals at a restaurant that meets every restriction but only as the closest available option (below the first threshold).
            'closest_meals' => $closest,
            // Meals that only name a place to try, not confirmed for the restriction (counted in unmatched_meals too).
            'ask_first_meals' => $mandatory === [] ? 0 : $meals->filter(fn ($meal) => $meal->suggestedPlace() !== null)->count(),
            'demo' => $demo,
        ];
    }

    /** @return \Illuminate\Support\Collection<int, Destination> the sightseeing stops of the plan, each place once */
    private static function stops(Itinerary $itinerary): \Illuminate\Support\Collection
    {
        return $itinerary->items()->where('kind', 'activity')->whereNotNull('destination_id')
            ->with('destination.tags')->get()
            ->pluck('destination')->filter()->unique('id')->values();
    }

    /** By road, on the recommender's own scale, so this agrees with the range that chose the stops (ContentBasedRecommendationService::distanceKmFor()). */
    private static function km(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        return \App\Support\Geo\SamalCrossing::kmWithWait($lat1, $lng1, $lat2, $lng2);
    }
}
