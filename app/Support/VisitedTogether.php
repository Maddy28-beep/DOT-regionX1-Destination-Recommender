<?php

namespace App\Support;

use App\Http\Controllers\TripPlannerController;
use App\Models\Restaurant;
use App\Models\TouristPreference;
use App\Services\Recommendation\Apriori\AprioriService;
use App\Services\Recommendation\FoodRestrictionContext;
use App\Services\Recommendation\RestaurantFoodEligibility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * The "Frequently visited together" strip of a place's own page: the establishments that the Apriori rules (place -> other) pair with
 * it, strongest confidence first. Nothing is asked of the visitor; opening the page is enough.
 */
final class VisitedTogether
{
    public const LIMIT = 6;

    /** @return Collection<int, array{listing: Model, co_count: int, support: float, confidence: float}> */
    public static function for(Model $place): Collection
    {
        $rules = app(AprioriService::class)->suggestionsFor($place->getMorphClass(), (int) $place->getKey(), self::LIMIT * 2);

        // A traveler who told the planner about a food restriction is never shown a restaurant that does not meet it.
        $session = request()->hasSession() ? request()->session()->get(TripPlannerController::PREFERENCE_KEY) : null;
        $preference = $session ? TouristPreference::find($session) : null;
        $context = app(FoodRestrictionContext::class);
        $food = $preference ? $context->forPreference($preference) : [];

        if ($context->active($food)) {
            $rules = $rules->filter(fn (array $rule) => ! $rule['listing'] instanceof Restaurant
                || app(RestaurantFoodEligibility::class)->assess($rule['listing'], $food)['eligible']);
        }

        // One resort can be listed as a destination and again as a stay; its stronger rule is enough here.
        return $rules->unique(fn (array $rule) => mb_strtolower(trim((string) $rule['listing']->name)))->take(self::LIMIT)->values();
    }
}
