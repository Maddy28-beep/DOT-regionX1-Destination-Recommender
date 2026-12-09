<?php

/*
| Food restrictions: the proposed design values for the Dietary Fit score (subject to panel confirmation) and the demo switch.
| Change a number here and every part of the planner follows; nothing else in the code holds these values.
| Explained, with worked examples, in docs/FOOD_RESTRICTIONS.md.
*/
return [
    'weights' => [
        // An allergy: leaving it unchecked is the worst outcome.
        'allergy' => (int) env('FOOD_WEIGHT_ALLERGY', 4),
        // A religious, medical or lifestyle rule: halal, vegan, vegetarian, gluten-free, dairy-free, pork-free, intolerances.
        'strict' => (int) env('FOOD_WEIGHT_STRICT', 3),
        // A flexible preference: the cuisine the traveller would like, a dislike, "no spicy food".
        'flexible' => (int) env('FOOD_WEIGHT_FLEXIBLE', 1),
    ],

    /*
    | Demonstration mode (env FOOD_DEMO_MODE, default off, and it must stay off on the live site).
    |
    | Off: restaurants and dietary records marked as demonstration do not exist for the planner, the public pages or search; a
    | tourist's recommendations are built from verified records only.
    | On: the demonstration restaurants appear and their demonstration records take part in the same algorithm, always labelled
    | "Demonstration data", and never counted as verified. It exists to show the algorithm to the panel.
    */
    'demo_mode' => (bool) env('FOOD_DEMO_MODE', false),

    // Whether information an establishment declared about itself, not independently verified, may make a restaurant a confirmed match.
    // Off by default: a declaration is shown, but only verified records confirm a match. The panel may change this.
    'trust_declared' => (bool) env('FOOD_TRUST_DECLARED', false),

    // How many nearby unverified restaurants are listed when no restaurant fully meets the restrictions.
    'alternatives_limit' => (int) env('FOOD_ALTERNATIVES_LIMIT', 5),
];
