<?php

namespace App\Services\Recommendation;

use App\Services\Recommendation\Travel\TravelTimeEstimator;
use App\Services\Recommendation\ContentBased\ContentBasedRecommendationService;

use App\Models\Itinerary;
use App\Models\Restaurant;
use App\Models\TouristPreference;
use Illuminate\Support\Collection;

/** Conservative return detours fit inside the meal block; radius alone never establishes feasibility. */
final class MealTravelFeasibility
{
    public function __construct(private TravelTimeEstimator $travel) {}

    public function assess(array $anchor, Restaurant $restaurant, ?string $mode, int $blockMinutes): array
    {
        $no = fn ($reason) => ['feasible' => false, 'reason' => $reason, 'min_minutes' => null, 'max_minutes' => null, 'distance_km' => null];
        if (!empty($anchor['uncertain_transfer'])) {
            return $no('A meal stop cannot be confirmed on an island-transfer segment.');
        }
        if (($anchor['lat'] ?? null) === null || ($anchor['lng'] ?? null) === null || $restaurant->latitude === null || $restaurant->longitude === null) {
            return $no('Missing coordinates: additional travel cannot be established.');
        }
        $distance = $this->distance((float) $anchor['lat'], (float) $anchor['lng'], (float) $restaurant->latitude, (float) $restaurant->longitude);
        $leg = $this->travel->estimate($distance, $anchor['region'] ?? null, $restaurant->region?->name, $mode);
        if ($distance <= 0.15 && !$leg['ferry']) {
            $leg = ['distance_km' => round($distance, 2), 'min_minutes' => $distance < 0.001 ? 0 : 2.5, 'max_minutes' => $distance < 0.001 ? 0 : 5];
        }
        $roundTrip = ['min_minutes' => (int) ceil($leg['min_minutes'] * 2), 'max_minutes' => (int) ceil($leg['max_minutes'] * 2), 'distance_km' => round($leg['distance_km'] * 2, 2)];
        // A usual meal allows a short detour. The long dinner (FallbackMealPlanner) is the only block of 90 minutes or more: up to an hour there and back.
        $longest = max((int) config('food_restrictions.maximum_round_trip_minutes', 30), $blockMinutes >= 90 ? 60 : 0);
        $allowance = min($longest, $blockMinutes - (int) config('food_restrictions.minimum_dining_minutes', 30));

        return ['feasible' => $roundTrip['max_minutes'] <= $allowance,
            'reason' => $roundTrip['max_minutes'] <= $allowance ? 'Estimated return detour fits within the meal block.' : 'Additional travel would leave insufficient dining time.'] + $roundTrip;
    }

    /** Reconstruct the scheduler's anchor, including a split journey, without adding schema or storing sensitive positions again. */
    public function anchorForMeal(Itinerary $itinerary, TouristPreference $preference, Collection $items, int $index): array
    {
        $origin = ($preference->origin() ?? ['lat' => ContentBasedRecommendationService::DEFAULT_ORIGIN_LAT, 'lng' => ContentBasedRecommendationService::DEFAULT_ORIGIN_LNG]) + ['region' => null];
        // With no selected stay, openDay explicitly schedules breakfast near the saved origin. There is no
        // accommodation baseline row in that case, so yesterday's final activity is not its meal anchor.
        if (str_starts_with((string) $items[$index]->title, 'Breakfast')) {
            $priorToday = $items->take($index)->where('day_number', $items[$index]->day_number);
            if (!$priorToday->contains(fn ($item) => $item->kind === 'travel' || $this->placeOfItem($item, $preference, $origin) !== null)) {
                return $origin;
            }
        }
        $before = $origin;
        $previous = -1;
        for ($i = 0; $i < $index; $i++) {
            if (($place = $this->placeOfItem($items[$i], $preference, $origin)) !== null) {
                $before = $place;
                $previous = $i;
            }
        }
        $after = $preference->departure()['point'] ?? $origin;
        $following = $items->count();
        for ($i = $index + 1; $i < $items->count(); $i++) {
            if (($place = $this->placeOfItem($items[$i], $preference, $origin)) !== null) {
                $after = $place;
                $following = $i;
                break;
            }
        }
        $elapsed = 0;
        $total = 0;
        for ($i = $previous + 1; $i < $following; $i++) {
            if ($items[$i]->kind === 'travel') {
                $minutes = max(0, (int) $items[$i]->travel_max_minutes);
                $total += $minutes;
                if ($i < $index) {
                    $elapsed += $minutes;
                }
            }
        }
        if ($elapsed === 0) {
            return $before;
        }
        if ($elapsed === $total) {
            return $after;
        }
        if (($before['lat'] ?? null) === null || ($after['lat'] ?? null) === null || ($before['lng'] ?? null) === null || ($after['lng'] ?? null) === null) {
            return ['lat' => null, 'lng' => null, 'region' => null];
        }
        $fraction = $elapsed / max(1, $total);
        $sameRegion = ($before['region'] ?? null) === ($after['region'] ?? null);

        return ['lat' => $before['lat'] + ($after['lat'] - $before['lat']) * $fraction,
            'lng' => $before['lng'] + ($after['lng'] - $before['lng']) * $fraction,
            'region' => $sameRegion ? ($before['region'] ?? null) : null,
            'uncertain_transfer' => (($before['region'] ?? null) === 'Island Garden City of Samal') !== (($after['region'] ?? null) === 'Island Garden City of Samal')];
    }

    private function placeOfItem($item, TouristPreference $preference, array $origin): ?array
    {
        if ($item->kind === 'meal' || $item->kind === 'travel' || $item->kind === 'free') {
            return null;
        }
        $listing = $item->destination ?? $item->accommodation ?? $item->souvenirCenter;
        if ($listing) {
            return ['lat' => $listing->latitude === null ? null : (float) $listing->latitude, 'lng' => $listing->longitude === null ? null : (float) $listing->longitude,
                'region' => $listing->region?->name];
        }
        if ($item->kind === 'baseline') {
            return $origin;
        }

        return $item->kind === 'departure' ? ($preference->departure()['point'] ?? $origin) : null;
    }

    private function distance(float $a, float $b, float $c, float $d): float
    {
        $h = sin(deg2rad($c - $a) / 2) ** 2 + cos(deg2rad($a)) * cos(deg2rad($c)) * sin(deg2rad($d - $b) / 2) ** 2;

        return 6371 * 2 * asin(min(1, sqrt($h)));
    }
}
