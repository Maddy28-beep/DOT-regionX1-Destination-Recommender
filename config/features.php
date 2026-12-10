<?php

/*
 * Feature switches that can be flipped on the server without a deploy.
 *
 * The value here is only the DEFAULT. A row in the `feature_flags` table overrides it, and the row is changed with
 *
 *     php artisan features:set trip_location_v2 on|off
 *
 * which needs no code change and no restart, so a change that misbehaves can be turned off in seconds.
 *
 * trip_location_v2 -- the 13 November 2026 changes to Plan My Trip: no past arrival date, a start point must be inside
 * Region XI, a trip end ("finish by") instead of a departure point, visitor origin as country / province / city, and the
 * admin view of visitor origin. Off = the planner behaves exactly as it did before.
 *
 * global_demo_mode -- Global Demonstration Mode for the thesis defense: every visitor, on any device, sees the expanded
 * demonstration catalogue (docs/REGION11_DEMO_EXPANSION.md) and the demonstration dietary data, with the disclosure banner. It is
 * normally switched from the admin panel (Food demo mode page), which writes the row; the artisan command works too. Off = ordinary.
 *
 * association_rules_table -- "people who visit A also visit B" read from a precomputed table (php artisan
 * association-rules:build, run nightly) instead of being counted from every recorded trip on each lookup. Off = counted
 * live from the trips exactly as before. It also reads live when no build exists yet, so turning it on early is safe.
 */
return [
    'trip_location_v2' => (bool) env('FEATURE_TRIP_LOCATION_V2', false),
    'association_rules_table' => (bool) env('FEATURE_ASSOCIATION_RULES_TABLE', false),
    'global_demo_mode' => false,
];
