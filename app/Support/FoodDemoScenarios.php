<?php

namespace App\Support;

/**
 * The inputs to enter in the trip planner (demonstration mode on) to show each part of the food-restrictions feature at the capstone defense,
 * and what the real algorithm does with them on the reference data (the production restaurant list of December 2026). Nothing is forced:
 * if the restaurant list or its hours change, the restaurants named may change, but the kind of outcome (a full match, a relaxed match, the
 * closest option, no confirmed restaurant) is what each scenario is chosen to show. Documented in docs/FOOD_RESTRICTIONS.md.
 */
final class FoodDemoScenarios
{
    /** The trip every scenario uses unless it says otherwise. */
    public const BASE = 'From Ma-a, Talomo, Davao City; Dec 14 7:30 AM to Dec 16 6:00 PM; Family; Mid-range; Hotel; Moderate distance; interests Food Tourism and Nature & Adventure';

    /** @return list<array{group: string, title: string, enter: string, expect: string}> */
    public static function all(): array
    {
        return [
            ['group' => 'Dietary', 'title' => 'No food restrictions', 'enter' => self::BASE.'. Leave Food restrictions empty (or tick None).',
                'expect' => 'Every restaurant stays eligible; meals are the nearest open restaurants; no food notice; Food Restrictions is not applicable and the other weights fill 100.'],
            ['group' => 'Dietary', 'title' => 'Halal only', 'enter' => self::BASE.'. Tick Halal.',
                'expect' => 'Breakfast, dinner and most other meals are halal-supported restaurants (full match at 75%); a food notice lists them as demonstration data.'],
            ['group' => 'Dietary', 'title' => 'Vegan only', 'enter' => self::BASE.'. Tick Vegan.',
                'expect' => 'Meals come from vegan-supporting restaurants, each labelled demonstration data.'],
            ['group' => 'Dietary', 'title' => 'Vegetarian only', 'enter' => self::BASE.'. Tick Vegetarian.',
                'expect' => 'Meals come from vegetarian-supporting restaurants (vegan restaurants also qualify, vegan implies vegetarian).'],
            ['group' => 'Dietary', 'title' => 'Vegan and no milk (redundant restriction)', 'enter' => self::BASE.'. Tick Vegan; type "no milk"; press Continue and confirm.',
                'expect' => 'The reading says "No milk is already covered by vegan", so it is counted once: the plan is the same as Vegan only, with confirmed vegan restaurants for every meal that has one in reach.'],
            ['group' => 'Dietary', 'title' => 'No milk only (ingredient avoidance)', 'enter' => self::BASE.'. Type "no milk"; confirm.',
                'expect' => 'Dairy-free or vegan restaurants are used (vegan food has no milk). Vegetarian-only restaurants are not enough: vegetarian food can contain milk.'],
            ['group' => 'Dietary', 'title' => 'Vegan and milk allergy (allergy is not avoidance)', 'enter' => self::BASE.'. Tick Vegan; type "milk allergy"; confirm.',
                'expect' => 'Two restrictions: vegan does not promise milk-allergy care or protection from cross-contact, so only restaurants that confirm both are used (a smaller set; some meals use the 60% or 45% stage).'],
            ['group' => 'Dietary', 'title' => 'Halal and vegetarian', 'enter' => self::BASE.'. Tick Halal and Vegetarian.',
                'expect' => 'Only restaurants supporting both are used; some meals fall to a lower threshold, the first to the 45% stage.'],
            ['group' => 'Dietary', 'title' => 'Halal and vegan (multiple restrictions)', 'enter' => self::BASE.'. Tick Halal and Vegan.',
                'expect' => 'Only restaurants supporting both are used; fewer qualify, so some meals use the 60% or 45% stage.'],
            ['group' => 'Dietary', 'title' => 'Typed allergy', 'enter' => self::BASE.'. Type "peanut allergy" in the additional box, press Continue and confirm how it was read.',
                'expect' => 'The reading is shown for confirmation; meals come only from restaurants with a peanut-allergy accommodation (demonstration data).'],
            ['group' => 'Dietary', 'title' => 'Tick plus typed restrictions', 'enter' => self::BASE.'. Tick Halal; type "peanut allergy, no shellfish"; confirm the reading.',
                'expect' => 'Restaurants must meet every restriction; those that do are used, the rest of the meals are "your choice" with the closest unconfirmed list.'],
            ['group' => 'Dietary', 'title' => 'Typed no pork and lactose intolerance', 'enter' => self::BASE.'. Type "no pork, lactose intolerance"; confirm.',
                'expect' => 'Pork-free and dairy-free restaurants only. No pork does not make a restaurant halal.'],
            ['group' => 'Thresholds', 'title' => 'Match at 75%', 'enter' => 'Halal only (scenario above).', 'expect' => 'Day 1 breakfast: a restaurant scoring 0.75 or more, no "closest option" note.'],
            ['group' => 'Thresholds', 'title' => 'Fallback to 60%', 'enter' => 'Halal only (scenario above).', 'expect' => 'Day 1 lunch: no halal restaurant reaches 0.75, the best reaches 0.60 and the meal says it is the closest available option, with the gap (for example cuisine or budget).'],
            ['group' => 'Thresholds', 'title' => 'Fallback to 45%', 'enter' => 'Halal and vegetarian (scenario above).', 'expect' => 'Day 1 breakfast: the best matching restaurant scores between 0.45 and 0.60.'],
            ['group' => 'Thresholds', 'title' => 'Closest eligible restaurant', 'enter' => 'Vegan only (scenario above).', 'expect' => 'Day 2 lunch: only a distant vegan restaurant exists; it scores below 0.45 and is used as the closest eligible option, with a notice. It still meets the vegan restriction.'],
            ['group' => 'Thresholds', 'title' => 'No confirmed restaurant', 'enter' => self::BASE.'. Tick Vegan and type "peanut allergy"; confirm.',
                'expect' => 'No restaurant supports both. Every meal stays on the schedule as "(your choice)" with the approved message and a labelled, expandable list of nearby restaurants that are NOT confirmed. Nothing relaxes the restrictions.'],
            ['group' => 'Meals and places', 'title' => 'Other origins', 'enter' => 'Same as Halal only, but start from Tagum City, Mati City, Digos City or Babak, Samal.',
                'expect' => 'Meals come from restaurants near each place, mostly at the 60% and 45% stages because there are fewer; a few meals can be "(your choice)" where no open restaurant is in reach (the same happens with no restrictions).'],
            ['group' => 'Meals and places', 'title' => 'Budget category', 'enter' => 'Halal only, but choose Budget.', 'expect' => 'Restaurants priced above the budget lose budget points; the notice names the gap when the closest option is used.'],
            ['group' => 'Safety', 'title' => 'Unsupported, unknown and unverified restaurants', 'enter' => 'Any restriction scenario with a "(your choice)" meal.',
                'expect' => 'A restaurant recorded as not supporting a restriction never appears, not even in the unconfirmed list; restaurants with unknown information appear only in the labelled list.'],
            ['group' => 'Safety', 'title' => 'Distance and opening hours', 'enter' => 'Any scenario.', 'expect' => 'Restaurants beyond the 10 km meal radius or closed at the meal time are skipped, so a few meals are "(your choice)" where nothing is open nearby.'],
            ['group' => 'Safety', 'title' => 'Isolation', 'enter' => 'Open the planner in a private window, or sign out, and repeat Halal only.',
                'expect' => 'No demonstration banner and no demonstration restaurants: the meals say no confirmed restaurant (there is no verified halal data), with a labelled unconfirmed list.'],
        ];
    }
}
