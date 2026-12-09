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

    /** @return \Illuminate\Support\Collection<int, Destination> the sightseeing stops of the plan, each place once */
    private static function stops(Itinerary $itinerary): \Illuminate\Support\Collection
    {
        return $itinerary->items()->where('kind', 'activity')->whereNotNull('destination_id')
            ->with('destination.tags')->get()
            ->pluck('destination')->filter()->unique('id')->values();
    }

    private static function km(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $p = deg2rad($lat2 - $lat1);
        $q = deg2rad($lng2 - $lng1);
        $a = sin($p / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($q / 2) ** 2;

        return 2 * 6371.0 * asin(min(1.0, sqrt($a)));
    }
}
