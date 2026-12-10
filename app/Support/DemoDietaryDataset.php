<?php

namespace App\Support;

use App\Models\Restaurant;
use App\Models\RestaurantFoodPreference as Record;

/**
 * The demonstration dietary dataset: made-up dietary answers for EVERY existing restaurant, for showing the food-restrictions feature at
 * the capstone defense. It is an overlay computed in memory, never written to the database:
 *   - nothing real is touched (restaurants keep their names, places, cuisines, prices and hours) and nothing needs cleaning up;
 *   - it exists only while demonstration mode is on for the request (config food_restrictions.demo_mode, which only a signed-in DOT
 *     administrator can switch on for their own session, see FoodDemoSession), so an ordinary visitor can never meet it;
 *   - every answer is marked origin "demonstration": shown as "Demonstration data, not real", never counted as verified or declared;
 *   - a genuine record (verified, or declared) of the same attribute always wins over the overlay (DietaryInformation::statesFor).
 *
 * Deterministic: the same restaurants always get the same profiles. Restaurants are grouped by region and by whether they are open for
 * breakfast, and each group is dealt the profile sequence in order of id, so every region (and breakfast hour) sees every kind of
 * restaurant as soon as it has enough restaurants, instead of one place holding all the halal ones. A restaurant whose own cuisine says
 * so (vegan, halal, seafood) is given a profile that agrees with it. Adding a restaurant does not change the others' profiles.
 *
 * Internally consistent: vegan implies vegetarian (and dairy-free and egg-allergy friendly), halal implies pork-free, but pork-free alone
 * never implies halal. Allergy answers mean "the kitchen can accommodate", for demonstration only: they are not a safety guarantee.
 */
final class DemoDietaryDataset
{
    /** S supported, N not supported, anything else (or absent) Unknown. */
    public const PROFILES = [
        'halal_vegan_veg' => ['halal_certified' => 'S', 'pork_free' => 'S', 'vegetarian' => 'S', 'vegan' => 'S', 'dairy_free' => 'S', 'allergen_egg' => 'S', 'allergen_milk' => 'S'],
        'halal_veg' => ['halal_certified' => 'S', 'pork_free' => 'S', 'vegetarian' => 'S', 'vegan' => 'N'],
        'halal_only' => ['halal_certified' => 'S', 'pork_free' => 'S', 'vegetarian' => 'N', 'vegan' => 'N'],
        'vegan' => ['vegan' => 'S', 'vegetarian' => 'S', 'dairy_free' => 'S', 'allergen_egg' => 'S', 'pork_free' => 'S', 'halal_certified' => 'N'],
        'vegetarian' => ['vegetarian' => 'S', 'vegan' => 'N', 'pork_free' => 'S'],
        'allergy_friendly' => ['vegetarian' => 'S', 'vegan' => 'N', 'allergen_peanut' => 'S', 'allergen_nuts' => 'S', 'allergen_egg' => 'S', 'allergen_milk' => 'S', 'allergen_soy' => 'S', 'allergen_sesame' => 'S', 'allergen_shellfish' => 'S', 'allergen_fish' => 'S', 'gluten_free' => 'S'],
        'halal_multi' => ['halal_certified' => 'S', 'pork_free' => 'S', 'vegetarian' => 'S', 'vegan' => 'N', 'allergen_peanut' => 'S', 'allergen_shellfish' => 'S', 'allergen_fish' => 'S', 'allergen_egg' => 'S', 'allergen_milk' => 'S', 'dairy_free' => 'S'],
        'gluten_dairy_free' => ['gluten_free' => 'S', 'dairy_free' => 'S', 'vegetarian' => 'S', 'pork_free' => 'S', 'allergen_soy' => 'S', 'halal_certified' => 'N'],
        'no_pork' => ['pork_free' => 'S', 'vegan' => 'N'],
        'meat_house' => ['halal_certified' => 'N', 'pork_free' => 'N', 'vegan' => 'N', 'vegetarian' => 'N'],
        'seafood_house' => ['allergen_shellfish' => 'N', 'allergen_fish' => 'N', 'vegetarian' => 'N', 'vegan' => 'N', 'pork_free' => 'S'],
        'partial_info' => ['vegetarian' => 'S'],
        'unknown' => [],
    ];

    /**
     * On top of its profile, each restaurant gets a few more accommodations so the allergies and ingredient needs are spread across many kinds of
     * restaurant instead of sitting in a handful. Each attribute is given to about ADDON_SHARE percent of the restaurants, chosen by a fixed hash of
     * (restaurant, attribute), so the result never changes between runs, and never contradicts the profile (a profile's own answer always wins; the
     * unknown and partial fixtures and the meat house get none, and a meat house is never beef-free).
     */
    private const ADDONS = [
        'allergen_peanut', 'allergen_nuts', 'allergen_shellfish', 'allergen_fish', 'allergen_milk', 'allergen_egg',
        'allergen_soy', 'allergen_sesame', 'gluten_free', 'dairy_free', 'beef_free',
    ];

    private const ADDON_SHARE = 35;

    /** The order profiles are dealt to the restaurants of a group: every kind of match appears within the first few. */
    private const SEQUENCE = [
        'halal_vegan_veg', 'vegetarian', 'halal_veg', 'allergy_friendly', 'halal_only', 'vegan', 'no_pork',
        'halal_multi', 'gluten_dairy_free', 'meat_house', 'partial_info', 'unknown', 'seafood_house',
    ];

    /** @var array<int, array{profile: string, states: array<string, array{support: string, origin: string}>}>|null */
    private static ?array $cache = null;

    /** Forget the computed dataset (tests, or after restaurants change within one process). */
    public static function flush(): void
    {
        self::$cache = null;
    }

    /**
     * What the overlay says, by restaurant: attribute => [support, origin], for the restaurants asked for (or all).
     *
     * @param  list<int>|null  $ids
     * @return array<int, array<string, array{support: string, origin: string}>>
     */
    public static function statesFor(?array $ids = null): array
    {
        $out = [];

        foreach (self::all() as $id => $entry) {
            if ($ids === null || in_array($id, $ids, true)) {
                if ($entry['states'] !== []) {
                    $out[$id] = $entry['states'];
                }
            }
        }

        return $out;
    }

    /** The profile name a restaurant was dealt, or null when it is not a real restaurant. */
    public static function profileOf(int $restaurantId): ?string
    {
        return self::all()[$restaurantId]['profile'] ?? null;
    }

    /** @return array<int, array{profile: string, states: array<string, array{support: string, origin: string}>}> every real restaurant */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $restaurants = Restaurant::withoutGlobalScopes()->with('region:id,name')->where('is_demonstration', false)->whereNull('archived_at')
            ->orderBy('id')->get(['id', 'region_id', 'cuisine_type', 'opening_hours']);
        $dealt = [];
        $result = [];

        foreach ($restaurants as $restaurant) {
            $profile = self::forcedProfile((string) $restaurant->cuisine_type);

            if ($profile === null) {
                $group = ($restaurant->region?->name ?? '-').'|'.(self::opensForBreakfast($restaurant->opening_hours) ? 'B' : 'N');
                $n = $dealt[$group] ?? 0;
                $dealt[$group] = $n + 1;
                $profile = self::SEQUENCE[$n % count(self::SEQUENCE)];
            }

            $states = [];
            foreach (self::PROFILES[$profile] as $attribute => $code) {
                $states[$attribute] = ['support' => $code === 'S' ? Record::SUPPORTED : Record::NOT_SUPPORTED, 'origin' => Record::DEMONSTRATION];
            }

            if (! in_array($profile, ['unknown', 'partial_info', 'meat_house'], true)) {
                foreach (self::ADDONS as $attribute) {
                    if (! isset($states[$attribute]) && crc32($restaurant->id.'|'.$attribute) % 100 < self::ADDON_SHARE) {
                        $states[$attribute] = ['support' => Record::SUPPORTED, 'origin' => Record::DEMONSTRATION];
                    }
                }
            }

            $result[(int) $restaurant->id] = ['profile' => $profile, 'states' => $states];
        }

        return self::$cache = $result;
    }

    /** Coverage figures for reports and tests: restaurants, those with a profile, and how many support each attribute. */
    public static function summary(): array
    {
        $all = self::all();
        $count = fn (string $attribute, string $code) => count(array_filter($all, fn ($e) => ($e['states'][$attribute]['support'] ?? null) === $code));
        $attributes = array_keys(Record::attributes());

        return [
            'restaurants' => count($all),
            'profiled' => count($all),
            'profiles' => array_count_values(array_column($all, 'profile')),
            'supported' => array_combine($attributes, array_map(fn ($a) => $count($a, Record::SUPPORTED), $attributes)),
            'not_supported' => array_combine($attributes, array_map(fn ($a) => $count($a, Record::NOT_SUPPORTED), $attributes)),
            'unknown_fixtures' => count(array_filter($all, fn ($e) => $e['states'] === [])),
        ];
    }

    /** A cuisine that states a diet decides the profile, so the demonstration never contradicts what the restaurant is. */
    private static function forcedProfile(string $cuisine): ?string
    {
        $c = mb_strtolower($cuisine);

        return match (true) {
            str_contains($c, 'vegan'), str_contains($c, 'plant-based') => 'vegan',
            str_contains($c, 'halal') => 'halal_veg',
            str_contains($c, 'vegetarian') => 'vegetarian',
            str_contains($c, 'seafood'), str_contains($c, 'steak'), str_contains($c, 'bar & grill'), str_contains($c, 'bar and grill') => 'seafood_house',
            default => null,
        };
    }

    /** Open at 8:00 AM for half an hour. Hours that cannot be read count as open (the planner does the same). */
    private static function opensForBreakfast(?string $hours): bool
    {
        $windows = OpeningHours::windows($hours);

        if ($windows === null) {
            return true;
        }

        foreach ($windows as [$open, $close]) {
            if (480 >= $open && 510 <= $close) {
                return true;
            }
        }

        return false;
    }
}
