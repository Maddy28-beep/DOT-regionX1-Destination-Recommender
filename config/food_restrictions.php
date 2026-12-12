<?php

/*
| Food restrictions. Final design (2026-12): Food Restrictions carry 5 of the 100 Preference Match points, and each selected restriction is a
| binary match (1 = the restaurant is a confirmed match, 0 = not), all counting the same. The 5 points are fixed in
| ContentBasedRecommendationService::PM_WEIGHTS so the weights always add up to exactly 100; the rest of this file are switches.
| Explained, with worked examples, in docs/FOOD_RESTRICTIONS.md.
*/
return [
    /*
    | Restaurant recommendation score and adaptive threshold (see Itinerary\RestaurantScore). Only restaurants that meet every mandatory
    | restriction are scored; the score ranks them on the traveller's flexible preferences. When no restaurant reaches the first threshold the
    | next, lower one is tried, and when none reaches the last the closest eligible restaurant is used, with a notice. Mandatory restrictions are
    | never part of this: they are a gate no threshold can open.
    */
    'restaurant' => [
        'weights' => [
            'proximity' => (int) env('FOOD_RESTAURANT_W_PROXIMITY', 50),
            'cuisine' => (int) env('FOOD_RESTAURANT_W_CUISINE', 25),
            'budget' => (int) env('FOOD_RESTAURANT_W_BUDGET', 25),
        ],
        'thresholds' => [0.75, 0.60, 0.45],
    ],

    /*
    | Variety in meals. Among restaurants that already qualify (mandatory restrictions met, open, within the meal radius and, on a dietary trip,
    | at the threshold reached), the planner prefers one that repeats least: not the previous meal's, not used earlier that day, fewest uses on
    | the trip. It may look this many km past the nearest qualifying restaurant to find one (env FOOD_VARIETY_KM). 1 km was the old "about as
    | close" window, which left most days with the same one or two restaurants.
    */
    'variety_km' => (float) env('FOOD_VARIETY_KM', 3.0),

    // How far (km) from a destination a restaurant still counts as "a meal near this place" for the Food Restrictions category.
    'nearby_km' => (float) env('FOOD_NEARBY_KM', 5),

    /*
    | Demonstration mode (env FOOD_DEMO_MODE, default off, and it must stay off on the live site).
    |
    | Off: restaurants and dietary records marked as demonstration do not exist for the planner, the public pages or search; a
    | tourist's recommendations are built from verified records only.
    | On: the demonstration restaurants appear and their demonstration records take part in the same algorithm, always labelled
    | "Demonstration data", and never counted as verified. It exists to show the algorithm to the panel.
    */
    'demo_mode' => (bool) env('FOOD_DEMO_MODE', false),

    // Defense prototype: real places, explicitly synthetic dietary fields. Never verification.
    'synthetic_dietary' => (bool) env('FOOD_SYNTHETIC_DIETARY', false),

    // Whether information an establishment declared about itself, not independently verified, may make a restaurant a confirmed match.
    // Off by default: a declaration is shown, but only verified records confirm a match. The panel may change this.
    'trust_declared' => (bool) env('FOOD_TRUST_DECLARED', false),

    // How many nearby unverified restaurants are listed when no restaurant fully meets the restrictions.
    'alternatives_limit' => (int) env('FOOD_ALTERNATIVES_LIMIT', 5),
];
