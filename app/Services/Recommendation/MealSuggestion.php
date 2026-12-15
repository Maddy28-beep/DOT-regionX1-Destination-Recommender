<?php

namespace App\Services\Recommendation;

use App\Models\{Accommodation, Destination, ItineraryItem, Restaurant};
use App\Models\RestaurantFoodPreference as Record;
use App\Support\DietaryInformation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A named place to try when no restaurant meets the food restrictions for a meal. It is never a match: the meal keeps no restaurant_id, its
 * title says "(ask first)", and nothing here changes RestaurantFoodEligibility.
 *
 * Only for a plain vegan or vegetarian trip. An allergy, halal, gluten or "avoid" answer (which can be an intolerance or a religious rule)
 * is never given an unconfirmed restaurant, alone or combined: a wrong guess there can do harm, so those meals stay "(your choice)".
 */
final class MealSuggestion
{
    public const ALLOWED = ['vegan', 'vegetarian'];

    public const PARTIAL = 'partial';   // a vegan trip, at a restaurant with vegetarian dishes

    public const ON_SITE = 'on_site';   // the restaurant of the hotel or sight the traveller is already at

    public const NEAREST = 'nearest';   // the closest open restaurant, nothing known about the restriction

    /** A kitchen built around meat or fish, by its cuisine or its name: sending a vegan or vegetarian there would be a poor suggestion. */
    private const MEAT_OR_FISH = '/steak|lechon|bbq|barbe[cq]ue|grill|seafood|chicken|manok|inasal|bulalo|beef|pork|baboy|ribs|wings|burger|shawarma|samgyup|meat|karne|isda|fish|tuna|crab|shrimp|sushi|lamian/iu';

    public function __construct(private RestaurantFoodEligibility $eligibility) {}

    public static function allowed(array $context): bool
    {
        return empty($context['unresolved']) && ($context['requirements'] ?? []) !== []
            && array_diff($context['requirements'], self::ALLOWED) === [];
    }

    /** Which step this restaurant is, or null when it must not be named (a record or its own kitchen rules the restriction out). */
    public function step(Restaurant $restaurant, array $context, Carbon $date, ?array $states = null): ?string
    {
        if (! self::allowed($context) || $this->eligibility->assess($restaurant, $context, $date)['status'] === 'not_supported') {
            return null;
        }
        $states ??= DietaryInformation::statesFor([$restaurant->id]);
        // A real "not supported" rules a place out. A made-up one (demonstration data) says nothing about the real kitchen, so it only means
        // the place lists no such dish, which is what the note tells the traveller.
        foreach ($context['requirements'] as $diet) {
            $known = $states[$restaurant->id][$diet] ?? null;
            if (($known['support'] ?? null) === Record::NOT_SUPPORTED && ! in_array($known['origin'] ?? null, [Record::DEMONSTRATION, Record::SYNTHETIC], true)) {
                return null;
            }
        }
        if (! $this->greens($restaurant, $date) && preg_match(self::MEAT_OR_FISH, $restaurant->name.' '.$restaurant->cuisine_type) === 1) {
            return null;
        }

        return in_array('vegan', $context['requirements'], true) && $this->greens($restaurant, $date) ? self::PARTIAL : self::NEAREST;
    }

    private function greens(Restaurant $restaurant, Carbon $date): bool
    {
        return $this->eligibility->assess($restaurant, ['requirements' => ['vegetarian'], 'unresolved' => []], $date)['eligible'];
    }

    /** Whether this hotel or sight lists a restaurant of its own. */
    public static function hasOwnRestaurant(Accommodation|Destination|null $place): bool
    {
        return match (true) {
            $place instanceof Destination => $place->tags()->where('kind', 'amenity')->whereRaw('LOWER(TRIM(value)) = ?', ['restaurant'])->exists(),
            $place instanceof Accommodation => preg_match('/\b(restaurant|resto)\b/iu', (string) $place->name) === 1 || DB::table('listing_amenities')->where('listing_kind', 'accommodation')->where('listing_id', $place->id)->where('amenity', 'restaurant')->exists(),
            default => false,
        };
    }

    /** The place the traveller is at when the meal starts (no journey in between), when it has its own restaurant. */
    public function onSite($items, int $index): Accommodation|Destination|null
    {
        $today = $items->where('day_number', $items[$index]->day_number);
        // Either still at the last place, or already arrived at the next one (dinner at the hotel just before the night's stay).
        foreach ([$today->filter(fn ($row, $at) => $at < $index)->reverse(), $today->filter(fn ($row, $at) => $at > $index)] as $side) {
            foreach ($side as $row) {
                if ($row->kind === 'travel') {
                    break;
                }
                if (in_array($row->kind, ['activity', 'overnight', 'baseline'], true)) {
                    $place = $row->destination ?? $row->accommodation;
                    if (self::hasOwnRestaurant($place)) {
                        return $place;
                    }
                    break;
                }
            }
        }

        return null;
    }

    /** True when a place named earlier may still be named for these restrictions. */
    public function stillValid(ItineraryItem $meal, array $context, Carbon $date): bool
    {
        $step = $meal->meal_match['suggestion']['step'] ?? null;
        $place = $meal->suggestedPlace();
        if ($place === null || ! self::allowed($context)) {
            return false;
        }

        return $place instanceof Restaurant
            ? \App\Support\OfficialOnlyMode::apply(Restaurant::publiclyVisible()->availableDuring($date, $date))->whereKey($place->id)->exists() && $this->step($place, $context, $date) === $step
            : $step === self::ON_SITE && self::hasOwnRestaurant($place);
    }

    public static function diet(array $context): string
    {
        return in_array('vegan', $context['requirements'], true) ? 'vegan' : 'vegetarian';
    }

    public static function onSiteNote(array $context): string
    {
        if (($context['requirements'] ?? []) === []) {
            return 'Has its own restaurant, no extra travel. Ask the staff for its serving hours.';
        }
        $diet = self::diet($context);

        return 'Has its own restaurant, no extra travel. No '.$diet.' dishes listed, so ask before you order.';
    }

    public static function note(string $step, array $context, Restaurant $restaurant, array $travel): string
    {
        $diet = self::diet($context);

        return ($step === self::PARTIAL
            ? 'Has vegetarian dishes listed. Please confirm with the restaurant and ask for a vegan one. '
            : 'Closest open restaurant. No '.$diet.' dishes listed, so ask before you order. ')
            .RestaurantMealGuard::hoursNote($restaurant).trim(RestaurantMealGuard::travelNote((int) $travel['max_minutes'], $travel['on_the_way'] ?? false));
    }
}
