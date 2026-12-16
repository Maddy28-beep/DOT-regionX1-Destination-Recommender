<?php

namespace App\Services\Packages;

use App\Models\Package;
use App\Models\PackageItineraryDay;
use App\Services\Recommendation\Travel\TravelTimeEstimator;
use Illuminate\Support\Carbon;

/**
 * A package's timed stops as rows a page or an itinerary can use, with the journey between two mapped stops worked out by the same
 * estimator the trip planner uses. A day with no timed stops gives no rows, and the caller falls back to its title and description.
 */
class PackageTimeline
{
    public function __construct(private TravelTimeEstimator $travel) {}

    /**
     * @return array<int, array<string, mixed>>  rows with the fields of an ItineraryItem, plus `stop` (null for a journey)
     */
    public function day(Package $package, PackageItineraryDay $day): array
    {
        $rows = [];
        $from = null;

        foreach ($day->stops as $stop) {
            $here = $this->position($package, $stop);

            if ($from && $here && ($leg = $this->leg($from, $here))) {
                $rows[] = [
                    'stop' => null, 'kind' => 'travel', 'title' => 'Travel to '.$here['label'],
                    'starts_at' => $from['leaves'], 'ends_at' => null, 'note' => null,
                    'distance_km' => $leg['distance_km'], 'travel_min_minutes' => $leg['min_minutes'], 'travel_max_minutes' => $leg['max_minutes'],
                ];
            }

            $rows[] = [
                'stop' => $stop, 'kind' => $stop->kind, 'title' => $stop->title,
                'starts_at' => $stop->starts_at, 'ends_at' => $stop->ends_at, 'note' => $stop->note,
                'destination_id' => $stop->destination?->id, 'restaurant_id' => $stop->restaurant?->id, 'accommodation_id' => $stop->accommodation?->id,
            ];

            $from = $here ? $here + ['leaves' => $stop->ends_at ?? $stop->starts_at] : null;
        }

        return $rows;
    }

    /** The journey between two positions, or null when they are the same place. Each is ['lat', 'lng', 'region']. */
    public function leg(array $from, array $to): ?array
    {
        $km = $this->km($from['lat'], $from['lng'], $to['lat'], $to['lng']);

        return $km < 0.15 ? null : $this->travel->estimate($km, \App\Support\Geo\SamalCrossing::region($from['lat'], $from['lng'], $from['region']), \App\Support\Geo\SamalCrossing::region($to['lat'], $to['lng'], $to['region']));
    }

    /** Where a stop is. The meeting point and the way back have no listing of their own: they are the package's own pin. */
    private function position(Package $package, $stop): ?array
    {
        if ($place = $stop->place()) {
            return $place->latitude === null || $place->longitude === null ? null
                : ['lat' => (float) $place->latitude, 'lng' => (float) $place->longitude, 'region' => $place->region?->name, 'label' => $place->displayName()];
        }

        $atMeetingPoint = $stop->kind === 'departure' || ($stop->kind === 'baseline' && (int) $stop->day->day_number === 1);

        return $atMeetingPoint && $package->latitude !== null && $package->longitude !== null
            ? ['lat' => (float) $package->latitude, 'lng' => (float) $package->longitude, 'region' => null, 'label' => $package->meeting_point ?: 'the meeting point']
            : null;
    }

    private function km(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        return \App\Support\Geo\SamalCrossing::km($lat1, $lng1, $lat2, $lng2);
    }

    public static function clock(?string $time): string
    {
        return blank($time) ? '' : Carbon::parse($time)->format('g:i A');
    }
}
