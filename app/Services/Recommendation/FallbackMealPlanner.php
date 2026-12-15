<?php

namespace App\Services\Recommendation;

use App\Models\{Itinerary, Restaurant, TouristPreference};
use App\Services\Recommendation\Itinerary\{ItineraryScheduleBuilder, RestaurantScore};
use App\Support\{CategoryChips, DietaryInformation, OfficialOnlyMode};
use Illuminate\Support\Carbon;

/** Resolve unassigned meals against the final route, without moving sightseeing, stays or deadlines. */
final class FallbackMealPlanner
{
    /**
     * Dinner closes the day, so it may take this long when no other restaurant is near: it allows a round trip of up to an hour. A breakfast or
     * lunch may take it too, but only out of free time that is already in the day.
     */
    private const LONG_MEAL_MINUTES = 90;

    /** The farthest a meal may be (km, straight line). The travel check above it is what usually decides. */
    private const REACH_KM = 20;

    public function __construct(private FoodRestrictionContext $contexts, private RestaurantFoodEligibility $eligibility,
        private MealTravelFeasibility $travel, private RestaurantMealGuard $guard, private MealSuggestion $suggestions) {}

    public function recover(Itinerary $trip, TouristPreference $preference): void
    {
        $context = $this->contexts->forPreference($preference);
        if (!empty($context['unresolved'])) {
            return;
        }
        $items = $trip->items()->with('restaurant', 'destination.region', 'accommodation.region', 'souvenirCenter.region')
            ->orderBy('day_number')->orderBy('sort_order')->get();
        $missing = $items->filter(fn ($i) => $i->kind === 'meal' && !$i->restaurant_id && !$i->destination_id && !$i->accommodation_id);
        // A dinner that repeats an earlier day's restaurant may reach farther for a new one; when there is none it stays as it is.
        $eaten = [];
        $repeated = $items->filter(function ($i, $index) use (&$eaten, $items) {
            if ($i->kind !== 'meal' || !$i->restaurant_id) {
                return false;
            }
            $brand = MealVariety::brand((string) $i->restaurant?->name);
            $again = isset($eaten[$brand]);
            $eaten[$brand] = true;

            return $again && $this->closesTheDay($items, $index);
        });
        $missing = $missing->union($repeated)->sortKeys();
        if ($missing->isEmpty()) {
            return;
        }
        [$first, $last] = $preference->travelWindow();
        $restaurants = OfficialOnlyMode::apply(Restaurant::publiclyVisible()->availableDuring($first, $last))
            ->whereNotNull('latitude')->whereNotNull('longitude')->with('region', 'foodPreferences')->orderBy('id')->get();
        $limit = min(ItineraryScheduleBuilder::MAX_DAILY_DRIVE_MINUTES, app(ItineraryScheduleBuilder::class)->driveBudget($preference));
        $proofs = [];
        $states = null;
        foreach ($missing as $index => $meal) {
            if (!$meal->starts_at || !$meal->ends_at) {
                continue;
            }
            $date = $first->copy()->addDays($meal->day_number - 1);
            $start = $date->copy()->setTimeFromTimeString($meal->starts_at);
            $end = $date->copy()->setTimeFromTimeString($meal->ends_at);
            $minutes = (int) $start->diffInMinutes($end, false);
            if ($minutes < 30) {
                continue;
            }
            $anchor = $this->travel->anchorForMeal($trip, $preference, $items, $index);
            $driving = $items->where('day_number', $meal->day_number)->filter(fn ($i) => in_array($i->kind, ['travel', 'meal'], true))->sum('travel_max_minutes');
            $counts = ['catalogue' => $restaurants->count(), 'evidence' => 0, 'hours' => 0, 'travel' => 0, 'daily_budget' => 0];
            $isRepeat = $repeated->has($index);
            if ($isRepeat) {
                $driving -= (int) $meal->travel_max_minutes; // its own detour is replaced, not added to
            }
            $found = null;
            $attempts = [];
            // The same restaurant, or another branch of it, is never given two meals on one day.
            $usedToday = $items->where('kind', 'meal')->where('day_number', $meal->day_number)->whereNotNull('restaurant_id')
                ->map(fn ($i) => MealVariety::brand((string) $i->restaurant?->name))
                ->concat($items->where('day_number', $meal->day_number)->map(fn ($i) => $i->suggestedPlace()?->name)->filter()->map(fn ($name) => MealVariety::brand((string) $name)))->all();
            $usedOnTrip = $items->where('kind', 'meal')->whereNotNull('restaurant_id')
                ->mapWithKeys(fn ($i) => [MealVariety::brand((string) $i->restaurant?->name) => true])->all();
            $alreadyToday = [];
            $tries = array_map(fn ($at) => [$at, $minutes], $this->startsWithinExistingSlack($items, $index, $start, $minutes));
            $usual = $tries;
            if ($minutes < self::LONG_MEAL_MINUTES) {
                if ($this->closesTheDay($items, $index)) {
                    $tries[] = [$start, self::LONG_MEAL_MINUTES];
                } elseif (! $isRepeat && $this->freeMinutesAfter($items, $index, $end) >= self::LONG_MEAL_MINUTES - $minutes) {
                    foreach ($this->startsWithinExistingSlack($items, $index, $start, self::LONG_MEAL_MINUTES) as $at) {
                        $tries[] = [$at, self::LONG_MEAL_MINUTES];
                    }
                }
            }
            if ($isRepeat) {
                $tries = [[$start, max($minutes, self::LONG_MEAL_MINUTES)]];
            }
            foreach ($tries as [$at, $block]) {
                $before = $counts;
                $pool = [];
                foreach ($restaurants as $r) {
                    $key = $date->toDateString().':'.$r->id;
                    $proof = $proofs[$key] ??= $this->eligibility->assess($r, $context, $date);
                    if (!$proof['eligible']) {
                        continue;
                    }
                    $counts['evidence']++;
                    if (!$this->guard->hoursAllow($r, $date, $at, $block)) {
                        continue;
                    }
                    $counts['hours']++;
                    $travel = $this->travel->assess($anchor, $r, $preference->transport_pref, $block);
                    if (!$travel['feasible']) {
                        continue;
                    }
                    $counts['travel']++;
                    if ($driving + $travel['max_minutes'] > $limit) {
                        continue;
                    }
                    $counts['daily_budget']++;
                    $km = $this->km($anchor, $r);
                    if ($km > self::REACH_KM) {
                        continue;
                    }
                    if (in_array(MealVariety::brand((string) $r->name), $usedToday, true)) {
                        $alreadyToday[$r->id] = $r->name;
                        continue;
                    }
                    $cuisine = filled($preference->food_cuisine) ? in_array($preference->food_cuisine,
                        CategoryChips::cuisineGroupsOf((string) $r->cuisine_type) ?: [(string) $r->cuisine_type], true) : null;
                    $score = RestaurantScore::score($km, 10, $cuisine, $r->price_tier, $preference->budget, $preference->food_cuisine);
                    // New to the trip with known hours, then new without hours on record, then a sample one beside a hotel, then one from an earlier day.
                    $tier = match (true) {
                        isset($usedOnTrip[MealVariety::brand((string) $r->name)]) => 3,
                        $r->isLastResort() => 2,
                        default => RestaurantMealGuard::hoursUnknown($r) ? 1 : 0,
                    };
                    if ($isRepeat && $tier >= 2) {
                        continue;
                    }
                    $pool[] = compact('r', 'proof', 'travel', 'score', 'km', 'tier');
                }
                $remaining = ['available_mapped' => $restaurants->count()];
                foreach (['evidence', 'hours', 'travel', 'daily_budget'] as $gate) {
                    $remaining[$gate] = $counts[$gate] - $before[$gate];
                }
                $attempts[] = ['start' => $at->format('H:i:s'), 'remaining' => $remaining];
                if ($pool === []) {
                    continue;
                }
                $tier = min(array_column($pool, 'tier'));
                $pool = array_values(array_filter($pool, fn ($c) => $c['tier'] === $tier));
                $leastTravel = min(array_column(array_column($pool, 'travel'), 'max_minutes'));
                $pool = array_values(array_filter($pool, fn ($c) => $c['travel']['max_minutes'] === $leastTravel));
                $level = RestaurantScore::level(max(array_column(array_column($pool, 'score'), 'score')));
                $threshold = RestaurantScore::thresholds()[$level] ?? null;
                if ($threshold !== null) {
                    $pool = array_values(array_filter($pool, fn ($c) => $c['score']['score'] + 1e-9 >= $threshold));
                }
                $lastMeal = $items->take($index)->where('kind', 'meal')->last()?->restaurant_id;
                $seed = MealVariety::seed($preference);
                $variety = fn ($c) => [$c['r']->id === $lastMeal ? 1 : 0,
                    $items->where('restaurant_id', $c['r']->id)->count(), MealVariety::tieBreak($c['r']->id, $seed, (int) $meal->day_number), $c['km'], $c['r']->id];
                usort($pool, fn ($a, $b) => $variety($a) <=> $variety($b));
                $found = $pool[0] + compact('at', 'block', 'level', 'threshold');
                break;
            }
            if ($found === null && $isRepeat) {
                continue;
            }
            if ($found === null) {
                $reason = $counts['evidence'] === 0 ? 'No current meal evidence supports every selected restriction together.'
                    : ($counts['hours'] === 0 ? 'Compatible restaurants exist, but their opening hours do not fit the available meal window.'
                    : ($counts['travel'] === 0 ? 'Compatible restaurants exist, but none fits the existing meal travel and dining allowance.'
                    : ($alreadyToday !== [] ? 'You already eat at '.reset($alreadyToday).' this day, and no other suitable restaurant is close enough.'
                    : 'Compatible restaurants exist, but adding the journey would exceed the daily driving allowance.')));
                $states ??= MealSuggestion::allowed($context) ? DietaryInformation::statesFor($restaurants->pluck('id')->all()) : [];
                $suggested = $this->suggest($restaurants, $preference, $context, $date, $usual, $anchor, $limit - $driving, $usedToday, $items, $index, $states);
                // The traveller's own hotel (or the sight they are at) comes before a drive to a restaurant nothing is known about.
                $place = ($suggested[1] ?? null) !== MealSuggestion::PARTIAL
                    && (MealSuggestion::allowed($context) || $context['requirements'] === []) ? $this->suggestions->onSite($items, $index) : null;
                if ($place !== null && ! in_array(MealVariety::brand((string) $place->name), $usedToday, true)) {
                    $meal->update(['title' => $this->mealName($meal).' — '.$place->name.($context['requirements'] === [] ? ' (own restaurant)' : ' (ask first)'), 'diet_alternatives' => null, 'note' => MealSuggestion::onSiteNote($context),
                        'travel_min_minutes' => 0, 'travel_max_minutes' => 0, 'distance_km' => 0,
                        'meal_match' => ['fallback_trace' => $attempts, 'fallback_reason' => $reason, 'suggestion' => [
                            'kind' => $place instanceof \App\Models\Accommodation ? 'accommodation' : 'destination', 'id' => $place->id, 'step' => MealSuggestion::ON_SITE]]]);

                    continue;
                }
                if ($suggested !== null) {
                    [$r, $step, $at, $travel] = $suggested;
                    $shift = (int) $start->diffInMinutes($at, false);
                    if ($shift !== 0) {
                        $this->moveFollowingTravel($items, $index, $shift);
                    }
                    $meal->update(['title' => $this->mealName($meal).' — '.$r->name.' (ask first)',
                        'starts_at' => $at->format('H:i:s'), 'ends_at' => $at->copy()->addMinutes($minutes)->format('H:i:s'),
                        'travel_min_minutes' => $travel['min_minutes'], 'travel_max_minutes' => $travel['max_minutes'], 'distance_km' => $travel['distance_km'],
                        'diet_alternatives' => null, 'note' => MealSuggestion::note($step, $context, $r, $travel),
                        'meal_match' => ['fallback_trace' => $attempts, 'fallback_reason' => $reason, 'suggestion' => ['kind' => 'restaurant', 'id' => $r->id, 'step' => $step]]]);

                    continue;
                }
                $meal->update(['meal_match' => ['fallback_trace' => $attempts, 'fallback_reason' => $reason],
                    'note' => str_contains((string) $meal->note, $reason) ? $meal->note : trim((string) $meal->note).' '.$reason]);
                continue;
            }
            // How much later the meal now ends: a later start, or (with free time after it) a longer block.
            $shift = $this->closesTheDay($items, $index) ? 0 : (int) $end->diffInMinutes($found['at']->copy()->addMinutes($found['block']), false);
            if ($shift !== 0) {
                $this->moveFollowingTravel($items, $index, $shift);
            }
            $name = $this->mealName($meal);
            $proof = $found['proof'];$travel = $found['travel'];
            $meal->update(['title' => $name.' — '.$found['r']->name, 'restaurant_id' => $found['r']->id,
                'starts_at' => $found['at']->format('H:i:s'), 'ends_at' => $found['at']->copy()->addMinutes($found['block'])->format('H:i:s'),
                'travel_min_minutes' => $travel['min_minutes'], 'travel_max_minutes' => $travel['max_minutes'], 'distance_km' => $travel['distance_km'],
                'diet_alternatives' => null, 'meal_match' => ['score' => $found['score']['score'], 'level' => $found['level'], 'stage' => $found['level'],
                    'threshold' => $found['threshold'], 'gaps' => $found['score']['gaps'], 'fallback_recovered' => true,
                    'food_evidence' => ['id' => $proof['evidence_id'] ?? null, 'origin' => $proof['evidence_origin'] ?? null,
                        'synthetic' => $proof['synthetic'] ?? false, 'option_name' => $proof['option_name'] ?? null, 'requirements' => $context['requirements']]],
                'note' => (($proof['synthetic'] ?? false) ? 'Demonstration data only. '
                    : ($context['requirements'] !== [] ? 'Documented meal option. ' : 'Nearby restaurant. '))
                    .RestaurantMealGuard::hoursNote($found['r'])
                    .(isset($proof['option_name']) ? 'Ask for '.$proof['option_name'].'. ' : '')
                    .RestaurantMealGuard::travelNote((int) $travel['max_minutes'], $travel['on_the_way'] ?? false)
                    .($shift !== 0 ? 'Uses free time; other stops unchanged. ' : '')
                    .'Check ingredients and cross-contact with staff; not an allergy guarantee.']);
            $meal->setRelation('restaurant', $found['r']); // the day's later meals must see this one
        }
        $trip->unsetRelation('items');
        $this->guard->validate($trip);
    }

    /**
     * The best place to name for a meal no restaurant could be confirmed for (see MealSuggestion), under the same hours, travel, driving and
     * no-repeat-today rules as any meal: one with vegetarian dishes for a vegan first, then new to the trip, then the shortest trip.
     *
     * @return array{0: Restaurant, 1: string, 2: Carbon, 3: array}|null
     */
    private function suggest($restaurants, TouristPreference $preference, array $context, Carbon $date, array $tries, array $anchor, int $driveLeft, array $usedToday, $items, int $index, array $states): ?array
    {
        if (! MealSuggestion::allowed($context)) {
            return null;
        }
        $seen = $items->filter(fn ($i, $at) => $at !== $index && $i->kind === 'meal')
            ->map(fn ($i) => $i->restaurant?->name ?? $i->suggestedPlace()?->name)->filter()
            ->mapWithKeys(fn ($name) => [MealVariety::brand((string) $name) => true])->all();
        foreach ($tries as [$at, $block]) {
            $best = null;
            foreach ($restaurants as $r) {
                $brand = MealVariety::brand((string) $r->name);
                if (in_array($brand, $usedToday, true) || ! $this->guard->hoursAllow($r, $date, $at, $block)) {
                    continue;
                }
                $travel = $this->travel->assess($anchor, $r, $preference->transport_pref, $block);
                if (! $travel['feasible'] || $travel['max_minutes'] > $driveLeft || $this->km($anchor, $r) > self::REACH_KM
                    || ($step = $this->suggestions->step($r, $context, $date, $states)) === null) {
                    continue;
                }
                $rank = [$step === MealSuggestion::PARTIAL ? 0 : 1, isset($seen[$brand]) ? 1 : 0, RestaurantMealGuard::hoursUnknown($r) ? 1 : 0, $travel['max_minutes'], $this->km($anchor, $r), $r->id];
                if ($best === null || $rank < $best[0]) {
                    $best = [$rank, [$r, $step, $at, $travel]];
                }
            }
            if ($best !== null) {
                return $best[1];
            }
        }

        return null;
    }

    private function mealName($meal): string
    {
        return str_starts_with((string) $meal->title, 'Breakfast') ? 'Breakfast' : (str_starts_with((string) $meal->title, 'Dinner') ? 'Dinner' : 'Lunch');
    }

    /** Unused minutes between the end of this meal and the next fixed appointment of the day, after the travel in between. */
    private function freeMinutesAfter($items, int $index, Carbon $end): int
    {
        $travel = 0;
        foreach ($items->slice($index + 1) as $row) {
            if ($row->day_number !== $items[$index]->day_number) {
                break;
            }
            if ($row->kind === 'travel') {
                $travel += (int) $row->travel_max_minutes;
            } elseif ($row->kind !== 'free') {
                return $row->starts_at ? (int) $end->diffInMinutes($end->copy()->setTimeFromTimeString((string) $row->starts_at), false) - $travel : 0;
            }
        }

        return 0;
    }

    /** A dinner with nothing but the night's stay after it: making it longer moves no other appointment. */
    private function closesTheDay($items, int $index): bool
    {
        $meal = $items[$index];
        return str_starts_with((string) $meal->title, 'Dinner') && $items->slice($index + 1)
            ->every(fn ($row) => $row->day_number !== $meal->day_number || $row->kind === 'overnight');
    }

    /** Only breakfast may start later, and only by using genuine idle time before the next fixed appointment. */
    private function startsWithinExistingSlack($items, int $index, Carbon $start, int $minutes): array
    {
        $out = [$start];$meal = $items[$index];
        if (!str_starts_with($meal->title, 'Breakfast')) {
            return $out;
        }
        $travel = 0;$fixed = null;
        foreach ($items->slice($index + 1) as $row) {
            if ($row->day_number !== $meal->day_number) {
                break;
            }
            if ($row->kind === 'travel') {
                $travel += (int) $row->travel_max_minutes;
            } elseif ($row->kind !== 'free') {
                $fixed = $row->starts_at;
                break;
            }
        }
        if (!$fixed) {
            return $out;
        }
        $latest = $start->copy()->setTimeFromTimeString($fixed)->subMinutes($travel + $minutes);
        for ($shift = 15; $shift <= 60; $shift += 15) {
            $at = $start->copy()->addMinutes($shift);
            if ($at->greaterThan($latest) || $at->format('H:i') > '09:00') {
                break;
            }
            $out[] = $at;
        }
        return $out;
    }

    private function moveFollowingTravel($items, int $index, int $minutes): void
    {
        $meal = $items[$index];
        foreach ($items->slice($index + 1) as $row) {
            if ($row->day_number !== $meal->day_number || !in_array($row->kind, ['travel', 'free'], true)) {
                break;
            }
            if ($row->kind === 'travel' && $row->starts_at) {
                $row->update(['starts_at' => Carbon::parse($row->starts_at)->addMinutes($minutes)->format('H:i:s')]
                    + ($row->ends_at ? ['ends_at' => Carbon::parse($row->ends_at)->addMinutes($minutes)->format('H:i:s')] : []));
            } elseif ($row->kind === 'free' && $row->starts_at && $row->ends_at) {
                $begin = Carbon::parse($row->starts_at)->addMinutes($minutes);
                $free = (int) Carbon::parse($row->starts_at)->diffInMinutes(Carbon::parse($row->ends_at), false);
                // Free time that is used up leaves the plan instead of staying as a row of no length.
                $free > $minutes ? $row->update(['starts_at' => $begin->format('H:i:s')]) : $row->delete();
                // What the free time took in does not push the rows after it.
                if (($minutes -= $free) <= 0) {
                    break;
                }
            }
        }
    }

    private function km(array $anchor, Restaurant $r): float
    {
        $lat = (float) $anchor['lat'];$lng = (float) $anchor['lng'];
        $h = sin(deg2rad((float) $r->latitude - $lat) / 2) ** 2 + cos(deg2rad($lat)) * cos(deg2rad((float) $r->latitude))
            * sin(deg2rad((float) $r->longitude - $lng) / 2) ** 2;
        return 6371 * 2 * asin(min(1, sqrt($h)));
    }
}
