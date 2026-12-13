<?php

namespace App\Services\Recommendation;

use App\Models\{Region, Restaurant, TouristPreference};
use App\Support\OfficialOnlyMode;
use Illuminate\Support\Carbon;

/** A feasibility screen for itinerary locations, not another recommendation score or food-evidence source. */
final class MealCoverage
{
    private ?TouristPreference $preference = null;
    private array $context = [];
    private $restaurants;
    private array $documented = [];
    /** @var list<array{0: float, 1: float, 2: Restaurant}>|null plain positions, read once: this is asked for every place and stay */
    private ?array $positions = null;
    private array $locations = [];
    private array $regions = [];

    public function __construct(private FoodRestrictionContext $contexts, private RestaurantFoodEligibility $eligibility,
        private MealTravelFeasibility $travel, private RestaurantMealGuard $guard) {}

    public function prepare(TouristPreference $p): void
    {
        $this->preference = $p;
        $this->context = $this->contexts->forPreference($p);
        $this->restaurants = $this->positions = null;
        $this->documented = $this->locations = [];
        $this->regions = $this->active() ? Region::pluck('name', 'id')->all() : [];
    }

    public function active(): bool
    {
        return !empty($this->context['requirements']) && empty($this->context['unresolved']);
    }

    public function lunchNear($listing, Carbon $date): bool
    {
        return $this->at($listing, $date, '12:00');
    }

    public function overnightMealsNear($listing, Carbon $night): bool
    {
        if (!$this->at($listing, $night, '18:30')) {
            return false;
        }
        $morning = $night->copy()->addDay();
        return $this->at($listing, $morning, '07:00') || $this->at($listing, $morning, '07:30') || $this->at($listing, $morning, '08:00');
    }

    private function at($listing, Carbon $date, string $time): bool
    {
        if (!$this->active() || $listing->latitude === null || $listing->longitude === null) {
            return false;
        }
        $point = ['lat' => (float) $listing->latitude, 'lng' => (float) $listing->longitude, 'region' => $this->regions[$listing->region_id] ?? null];
        $key = json_encode([$point, $date->toDateString(), $time]);
        if (array_key_exists($key, $this->locations)) {
            return $this->locations[$key];
        }
        if ($this->restaurants === null) {
            [$first, $last] = $this->preference->travelWindow();
            $this->restaurants = OfficialOnlyMode::apply(Restaurant::publiclyVisible()->availableDuring($first, $last))
                ->whereNotNull('latitude')->whereNotNull('longitude')->with('region', 'foodPreferences')->get();
        }
        $day = $date->toDateString();
        $this->positions ??= $this->restaurants->map(fn ($r) => [(float) $r->latitude, (float) $r->longitude, $r])->all();
        $at = $date->copy()->setTimeFromTimeString($time);
        foreach ($this->positions as [$lat, $lng, $r]) {
            // A generous bounding box only avoids expensive work; the unchanged food, travel and hours checks decide.
            if (abs($point['lat'] - $lat) > 0.1 || abs($point['lng'] - $lng) > 0.1
                || !($this->documented[$day][$r->id] ??= $this->eligibility->assess($r, $this->context, $date)['eligible'])) {
                continue;
            }
            if ($this->guard->hoursFit($r, $date, $at, 60)
                && $this->travel->assess($point, $r, $this->preference->transport_pref, 60)['feasible']) {
                return $this->locations[$key] = true;
            }
        }
        return $this->locations[$key] = false;
    }
}
