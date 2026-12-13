<?php

namespace App\Services\Recommendation;

use App\Services\Recommendation\Itinerary\ItineraryScheduleBuilder;

use App\Models\Itinerary;
use App\Models\Restaurant;
use App\Models\TouristPreference;
use App\Support\OfficialOnlyMode;
use App\Support\OpeningHours;
use Illuminate\Support\Carbon;

/** Revalidate saved/rebuilt meals against CURRENT evidence before presentation. Never silently replace a failed meal. */
final class RestaurantMealGuard
{
    public const NO_MATCH = 'No restaurant matching all your selected food restrictions was found within the available itinerary area. Arrange this meal separately or change your answers. Confirm ingredients and cross-contact with staff; no allergy-safety guarantee is made.';

    public function __construct(private FoodRestrictionContext $contexts, private RestaurantFoodEligibility $eligibility) {}

    public static function manualNote(array $context, bool $previouslySuggested = false): string
    {
        if (! empty($context['unresolved'])) {
            return 'Food requirements need clarification or reconfirmation. Re-enter them in your trip preferences, or explicitly confirm that none apply. Arrange this meal separately until then.';
        }

        return $previouslySuggested
            ? 'Previously suggested meal could not be revalidated against the current food requirements and schedule. Regenerate your plan to search again, or arrange this meal separately. Confirm ingredients and cross-contact with staff.'
            : self::NO_MATCH;
    }

    public function validate(Itinerary $itinerary): void
    {
        $preference = TouristPreference::find($itinerary->preference_id);
        if (! $preference) {
            return;
        }
        $context = $this->contexts->forPreference($preference);
        if (! $this->contexts->active($context)) {
            return;
        }
        $items = $itinerary->items()->with(['destination.region', 'accommodation.region', 'souvenirCenter.region'])->orderBy('day_number')->orderBy('sort_order')->get();
        $limit = min(ItineraryScheduleBuilder::MAX_DAILY_DRIVE_MINUTES, app(ItineraryScheduleBuilder::class)->driveBudget($preference));
        $drive = [];
        foreach ($items as $item) {
            $drive[$item->day_number] = ($drive[$item->day_number] ?? 0) + (in_array($item->kind, ['travel', 'meal'], true) ? (int) $item->travel_max_minutes : 0);
        }
        foreach ($items->where('kind', 'meal') as $index => $item) {
            $date = $preference->travelWindow()[0]->copy()->addDays(max(0, (int) $item->day_number - 1));
            if (!$item->restaurant_id && !$item->destination_id && !$item->accommodation_id) {
                if (($item->meal_match['suggestion'] ?? null) !== null) {
                    // A place named as "(ask first)" must still be open to the public and still allowed for these restrictions.
                    if (! app(MealSuggestion::class)->stillValid($item, $context, $date)) {
                        $drive[$item->day_number] -= (int) $item->travel_max_minutes;
                        $item->update(['title' => \Illuminate\Support\Str::before((string) $item->title, ' ').' break (your choice)', 'note' => self::manualNote($context, true),
                            'distance_km' => null, 'travel_min_minutes' => null, 'travel_max_minutes' => null, 'meal_match' => null]);
                    }

                    continue;
                }
                // Directory alternatives are unconfirmed, never assigned meals. Refresh identities and evidence so
                // cached synthetic alternatives cannot survive a mode switch or become compatibility claims.
                $alternatives = [];
                foreach ($item->diet_alternatives ?? [] as $alternative) {
                    $candidate = isset($alternative['id']) ? Restaurant::publiclyVisible()->availableDuring($date, $date)->with('foodPreferences')->find($alternative['id']) : null;
                    if (!$candidate || !empty($context['unresolved'])) {
                        continue;
                    }
                    $proof = $this->eligibility->assess($candidate, $context, $date);
                    if ($proof['status'] === 'not_supported') {
                        continue;
                    }
                    $alternative['name'] = $candidate->name;
                    $alternative['slug'] = $candidate->slug;
                    $alternative['items'] = array_map(fn ($key) => ['label' => FoodRestrictionNormalizer::label($key), 'state' => 'unknown', 'basis' => null], $context['requirements']);
                    $alternatives[] = $alternative;
                }
                $item->update(['diet_alternatives' => $alternatives ?: null]);
                continue;
            }
            $restaurant = $item->restaurant_id ? OfficialOnlyMode::apply(Restaurant::publiclyVisible()->availableDuring($date, $date))
                ->with('foodPreferences', 'region')->find($item->restaurant_id) : null;
            $minutes = $item->starts_at && $item->ends_at ? (int) Carbon::parse($item->starts_at)->diffInMinutes(Carbon::parse($item->ends_at), false) : 0;
            // The meal may have been planned as a return trip or as a stop on the way: it must still be exactly one of them.
            $journey = null;
            if ($restaurant) {
                $anchor = app(MealTravelFeasibility::class)->anchorForMeal($itinerary, $preference, $items, $index);
                $journey = app(MealTravelFeasibility::class)->assess($anchor, $restaurant, $preference->transport_pref, $minutes);
                if ((int) $item->travel_max_minutes !== $journey['max_minutes']) {
                    $journey = app(MealTravelFeasibility::class)->assess(array_diff_key($anchor, ['from' => 1, 'to' => 1]), $restaurant, $preference->transport_pref, $minutes);
                }
            }
            $proof = $restaurant ? $this->eligibility->assess($restaurant, $context, $date) : null;
            $valid = $restaurant && $proof['eligible'] && $journey['feasible']
                && $item->travel_max_minutes !== null && $item->travel_min_minutes !== null
                && $item->distance_km !== null
                && (int) $item->travel_max_minutes === $journey['max_minutes']
                && round((float) $item->distance_km, 1) === round($journey['distance_km'], 1)
                && (!isset($proof['option_name']) || str_contains((string) $item->note, $proof['option_name']))
                && $this->hoursAllow($restaurant, $date, Carbon::parse($item->starts_at), $minutes)
                && $drive[$item->day_number] <= $limit;
            if (! $valid) {
                $drive[$item->day_number] -= (int) $item->travel_max_minutes;
                $meal = str_starts_with((string) $item->title, 'Breakfast') ? 'Breakfast' : (str_starts_with((string) $item->title, 'Dinner') ? 'Dinner' : 'Lunch');
                $previouslySuggested = $item->restaurant_id || $item->destination_id || $item->accommodation_id || str_starts_with((string) $item->note, 'Previously suggested meal');
                $item->update(['title' => $meal.' break (arrange separately)', 'restaurant_id' => null, 'destination_id' => null,
                    'accommodation_id' => null, 'note' => self::manualNote($context, (bool) $previouslySuggested),
                    'distance_km' => null, 'travel_min_minutes' => null, 'travel_max_minutes' => null,
                    'rule_basis' => null, 'rule_support' => null, 'rule_confidence' => null, 'rule_co_count' => null,
                    'meal_match' => null, 'diet_alternatives' => null]);
            }
        }
        $itinerary->unsetRelation('items');
    }

    /** Said under a meal whose restaurant has no opening hours on record. */
    public const HOURS_UNKNOWN = 'Opening hours are not on record, so call before you go. ';

    /** The travel inside a meal block, so its hour is not read as an hour of eating. */
    public static function travelNote(int $roundTripMinutes, bool $onTheWay = false): string
    {
        if ($onTheWay) {
            return $roundTripMinutes === 0 ? 'On your way. ' : 'On your way: adds up to '.$roundTripMinutes.' min of travel, with at least 30 min to eat. ';
        }

        return $roundTripMinutes === 0 ? 'No extra travel. '
            : 'This time includes up to '.(int) ceil($roundTripMinutes / 2).' min of travel each way, with at least 30 min to eat. ';
    }

    /** What a meal must say about its restaurant's hours: nothing when they are on record. */
    public static function hoursNote(Restaurant $restaurant): string
    {
        return $restaurant->hasSimulatedHours() ? 'Simulated opening hours, for demonstration only. '
            : (self::hoursUnknown($restaurant) ? self::HOURS_UNKNOWN : '');
    }

    public static function hoursUnknown(Restaurant $restaurant): bool
    {
        return blank($restaurant->effectiveHours());
    }

    /**
     * Open for the whole meal, or with no hours on record at all (the meal then says to call first). Unknown hours are not proof of being
     * closed, and leaving those restaurants out gave one 24-hour branch every breakfast. Before 10 AM only a place that plausibly
     * serves breakfast passes without hours. A dietary requirement is never judged here.
     */
    public function hoursAllow(Restaurant $restaurant, Carbon $date, Carbon $start, int $minutes): bool
    {
        if (! self::hoursUnknown($restaurant)) {
            return $this->hoursFit($restaurant, $date, $start, $minutes);
        }

        return $minutes > 0 && ($start->hour >= 10
            || preg_match('/caf[eé]|coffee|caffein|bake|panader|brunch|breakfast|jollibee|mcdonald/iu', $restaurant->name.' '.$restaurant->cuisine_type) === 1);
    }

    public function hoursFit(Restaurant $restaurant, Carbon $date, Carbon $start, int $minutes): bool
    {
        $windows = app(MealOpeningHours::class)->windows($restaurant->effectiveHours(), $date);
        if ($windows === null || $minutes <= 0) {
            return false;
        }
        $begin = $start->hour * 60 + $start->minute;
        foreach ($windows as [$open, $close]) {
            if ($begin >= $open && $begin + $minutes <= $close) {
                return true;
            }
        }

        return false;
    }
}
