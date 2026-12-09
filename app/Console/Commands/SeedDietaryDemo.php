<?php

namespace App\Console\Commands;

use App\Models\Region;
use App\Models\Restaurant;
use App\Models\RestaurantFoodPreference as Record;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Demonstration dietary data for showing and testing the food-restrictions feature. It is made up, never verified, and kept apart:
 *   - every row is data_origin "demonstration", which the planner ignores unless food_restrictions.demo_mode is on;
 *   - the extra restaurants are named "[DEMO]" and flagged is_demonstration, so they do not exist to any query outside demonstration mode.
 * Dry run by default; refuses to run on a live server. Re-running updates rather than duplicates.
 */
class SeedDietaryDemo extends Command
{
    protected $signature = 'restaurants:dietary-demo {--apply : Write the demonstration data} {--remove : Delete all demonstration restaurants and rows instead}';

    protected $description = 'Seed clearly labelled demonstration dietary information (dry run by default, never on production).';

    /** Name suffix => dietary profile (S supported, N not supported, anything else Unknown). */
    private const PROFILES = [
        'halal_kitchen' => ['halal_certified' => 'S', 'pork_free' => 'S', 'vegetarian' => 'N', 'vegan' => 'N'],
        'green_leaf' => ['vegan' => 'S', 'vegetarian' => 'S', 'dairy_free' => 'S', 'pork_free' => 'S'],
        'pork_house' => ['halal_certified' => 'N', 'pork_free' => 'N', 'vegan' => 'N', 'vegetarian' => 'N'],
        'seafood_shack' => ['allergen_shellfish' => 'N', 'allergen_fish' => 'N', 'vegetarian' => 'N'],
        'gluten_free_bakery' => ['gluten_free' => 'S', 'vegetarian' => 'S', 'allergen_egg' => 'N'],
        'peanut_free_bistro' => ['allergen_peanut' => 'S', 'allergen_nuts' => 'S', 'vegetarian' => 'S'],
        'unknown_diner' => [],
        'halal_vegetarian' => ['halal_certified' => 'S', 'vegetarian' => 'S', 'pork_free' => 'S', 'allergen_peanut' => 'N'],
        'free_from' => ['vegan' => 'S', 'vegetarian' => 'S', 'gluten_free' => 'S', 'dairy_free' => 'S', 'pork_free' => 'S', 'allergen_peanut' => 'S'],
        'carinderia' => ['pork_free' => 'N', 'halal_certified' => 'N'],
        'partial_info' => ['vegetarian' => 'S'],
    ];

    /** The extra [DEMO] restaurants, near the city centre the planner starts from: name, cuisine, profile, lat offset, lng offset. */
    private const RESTAURANTS = [
        ['Bangsamoro Halal Table', 'Halal', 'halal_kitchen', 0.004, 0.003],
        ['Green Leaf Vegan Cafe', 'Vegan', 'green_leaf', -0.003, 0.004],
        ['Lechon Corner', 'Filipino', 'pork_house', 0.006, -0.002],
        ['Pier Seafood Grill', 'Seafood', 'seafood_shack', -0.008, 0.001],
        ['Gluten-Free Bake Shop', 'Cafe', 'gluten_free_bakery', 0.002, -0.006],
        ['Peanut-Free Bistro', 'Cafe', 'peanut_free_bistro', -0.005, -0.004],
        ['Corner Diner (no dietary info)', 'Filipino', 'unknown_diner', 0.009, 0.005],
        ['Halal Veggie Kitchen', 'Halal', 'halal_vegetarian', -0.001, 0.008],
        ['Free-From Kitchen', 'Vegetarian', 'free_from', 0.003, 0.009],
        ['Mang Tomas Carinderia', 'Filipino', 'carinderia', -0.007, -0.008],
        ['Meatless Monday Cafe', 'Vegetarian', 'partial_info', 0.008, -0.007],
        ['Davao Grill & Rice', 'Filipino', 'unknown_diner', -0.002, -0.001],
    ];

    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->error('Demonstration data is never written on a live server. Nothing changed.');

            return self::FAILURE;
        }

        if ($this->option('remove')) {
            if (! $this->option('apply')) {
                $this->info('Dry run: would delete '.Restaurant::withoutGlobalScopes()->where('is_demonstration', true)->count().' demonstration restaurants and every demonstration dietary row.');

                return self::SUCCESS;
            }
            DB::transaction(function () {
                Record::query()->where('data_origin', Record::DEMONSTRATION)->delete();
                Restaurant::withoutGlobalScopes()->where('is_demonstration', true)->delete();
            });
            $this->info('Demonstration data removed.');

            return self::SUCCESS;
        }

        $samples = Restaurant::withoutGlobalScopes()->where('is_demonstration', false)->where('name', 'like', '% [SAMPLE]')->orderBy('id')->get();
        $profiles = array_keys(self::PROFILES);
        $this->info('Existing [SAMPLE] restaurants: '.$samples->count().'. New [DEMO] restaurants: '.(count(self::RESTAURANTS) + 3 * count($this->destinationClusters())).'.');

        if (! $this->option('apply')) {
            $this->info('Dry run: nothing written. Add --apply to write it.');

            return self::SUCCESS;
        }

        $regionId = Region::query()->where('name', 'like', '%Davao City%')->value('id') ?? Region::query()->value('id');
        $rows = 0;

        DB::transaction(function () use ($samples, $profiles, $regionId, &$rows) {
            foreach ($samples as $i => $restaurant) {
                $rows += $this->profile($restaurant, self::PROFILES[$profiles[$i % count($profiles)]]);
            }

            // Demonstration restaurants near where trips actually go, so the demonstration shows matches outside the city centre too:
            // the busiest clusters of accredited destinations (twenty) (rounded to 0.1 degree, about 11 km), two demonstration restaurants each.
            $extra = [];
            foreach ($this->destinationClusters() as $n => [$lat, $lng, $region]) {
                // In the same region as the places around it: the planner only offers a restaurant from the region it is in.
                $extra[] = ['Halal Veggie Stop '.($n + 1), 'Halal', 'halal_vegetarian', $lat, $lng, 0.004, 0.004, $region];
                $extra[] = ['Free-From Stop '.($n + 1), 'Vegetarian', 'free_from', $lat, $lng, -0.004, -0.004, $region];
                $extra[] = ['Peanut-Free Stop '.($n + 1), 'Cafe', 'peanut_free_bistro', $lat, $lng, 0.002, -0.005, $region];
            }
            $demo = array_map(fn ($r) => [$r[0], $r[1], $r[2], \App\Services\Recommendation\ContentBased\ContentBasedRecommendationService::DEFAULT_ORIGIN_LAT + $r[3], \App\Services\Recommendation\ContentBased\ContentBasedRecommendationService::DEFAULT_ORIGIN_LNG + $r[4], $regionId], self::RESTAURANTS);
            foreach ($extra as $r) {
                $demo[] = [$r[0], $r[1], $r[2], $r[3] + $r[5], $r[4] + $r[6], $r[7] ?? $regionId];
            }

            foreach ($demo as [$name, $cuisine, $profile, $lat, $lng, $region]) {
                $restaurant = Restaurant::withoutGlobalScopes()->updateOrCreate(['slug' => str($name.' demo')->slug()->toString()], [
                    'name' => $name.' [DEMO]', 'location' => 'Demonstration address, Davao City', 'region_id' => $region, 'cuisine_type' => $cuisine,
                    'description' => 'A made-up restaurant used only to demonstrate dietary-aware recommendations. It does not exist.',
                    'is_accredited' => true, 'is_demonstration' => true, 'rating' => 0, 'review_count' => 0, 'price_tier' => 'budget',
                    'opening_hours' => '6:00 AM–10:00 PM',
                    'latitude' => round($lat, 7), 'longitude' => round($lng, 7),
                    'dietary_description' => 'Demonstration data, not real.',
                ]);
                $rows += $this->profile($restaurant, self::PROFILES[$profile]);
            }
        });

        $this->info("Written: demonstration rows $rows. They only take effect when FOOD_DEMO_MODE is on.");

        return self::SUCCESS;
    }

    /** The centres of the busiest destination clusters: [lat, lng], most destinations first, at most twenty, away from the city-centre ones. */
    private function destinationClusters(): array
    {
        $cells = [];
        foreach (\App\Models\Destination::query()->where('is_accredited', true)->whereNotNull('latitude')->whereNotNull('longitude')->get(['latitude', 'longitude', 'region_id']) as $d) {
            $key = round((float) $d->latitude, 1).'|'.round((float) $d->longitude, 1);
            $cells[$key]['n'] = ($cells[$key]['n'] ?? 0) + 1;
            $cells[$key]['region'] ??= $d->region_id;
            $cells[$key]['lat'] = ($cells[$key]['lat'] ?? 0) + (float) $d->latitude;
            $cells[$key]['lng'] = ($cells[$key]['lng'] ?? 0) + (float) $d->longitude;
        }
        uasort($cells, fn ($a, $b) => $b['n'] <=> $a['n']);

        return array_values(array_map(fn ($c) => [round($c['lat'] / $c['n'], 5), round($c['lng'] / $c['n'], 5), $c['region']], array_slice($cells, 0, 20)));
    }

    /** One restaurant's demonstration rows: the profile's answers, and no row (Unknown) for everything else. */
    private function profile(Restaurant $restaurant, array $profile): int
    {
        Record::query()->where('restaurant_id', $restaurant->id)->where('data_origin', Record::DEMONSTRATION)->delete();
        $count = 0;

        foreach ($profile as $attribute => $state) {
            Record::query()->updateOrCreate(['restaurant_id' => $restaurant->id, 'preference' => $attribute], [
                'status' => 'demonstration', 'support' => $state === 'S' ? Record::SUPPORTED : Record::NOT_SUPPORTED, 'data_origin' => Record::DEMONSTRATION,
                'source_name' => 'Demonstration data', 'evidence' => 'Made-up demonstration value, not real.', 'checked_on' => today(),
            ]);
            $count++;
        }

        return $count;
    }
}
