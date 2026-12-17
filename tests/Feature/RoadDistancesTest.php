<?php

namespace Tests\Feature;

use App\Services\Recommendation\Travel\TravelTimeEstimator;
use App\Support\Geo\RoadDistances;
use App\Support\Geo\SamalCrossing;
use Tests\TestCase;

/** Planning distances follow the roads (checked against an independent road router on 17 December 2026). */
class RoadDistancesTest extends TestCase
{
    private const DAVAO = [7.0647, 125.6095];

    public function test_known_journeys_have_their_road_length(): void
    {
        foreach ([['Digos', [6.7496, 125.3572], 57], ['Mati', [6.95, 126.2168], 157], ['Tagum', [7.4475, 125.8078], 58]] as [$town, $at, $km]) {
            $this->assertEqualsWithDelta($km, RoadDistances::km(...self::DAVAO, ...$at), $km * 0.1, $town);
            $this->assertEqualsWithDelta(RoadDistances::km(...self::DAVAO, ...$at), RoadDistances::km(...$at, ...self::DAVAO), 0.001);
        }
    }

    public function test_a_gulf_in_between_is_driven_around(): void
    {
        // Pantukan to Davao City is some 33 km over the gulf and twice that or more by road
        $this->assertGreaterThan(70, RoadDistances::km(7.1280, 125.8967, ...self::DAVAO));
    }

    public function test_it_is_never_shorter_than_a_straight_line_and_short_hops_stay_short(): void
    {
        mt_srand(7);
        for ($i = 0; $i < 300; $i++) {
            [$a, $b, $c, $d] = [6.2 + mt_rand(0, 1500) / 1000, 125.3 + mt_rand(0, 1000) / 1000, 6.2 + mt_rand(0, 1500) / 1000, 125.3 + mt_rand(0, 1000) / 1000];
            $straight = 6371 * 2 * asin(sqrt(sin(deg2rad($c - $a) / 2) ** 2 + cos(deg2rad($a)) * cos(deg2rad($c)) * sin(deg2rad($d - $b) / 2) ** 2));
            $this->assertGreaterThanOrEqual($straight - 0.001, RoadDistances::km($a, $b, $c, $d));
        }
        $this->assertEqualsWithDelta(0.0, RoadDistances::km(...self::DAVAO, ...self::DAVAO), 0.001);
        $this->assertLessThan(2.0, RoadDistances::km(7.0647, 125.6095, 7.0720, 125.6130));
    }

    public function test_the_estimate_shows_road_kilometres_and_a_highway_pace(): void
    {
        $leg = (new TravelTimeEstimator)->estimate(SamalCrossing::km(...self::DAVAO, ...[6.95, 126.2168]));
        $this->assertEqualsWithDelta(157, $leg['distance_km'], 10);
        $this->assertSame([240, 300], [$leg['min_minutes'], $leg['max_minutes']]);

        config(['travel.road_distances' => false]);
        $this->assertNull(RoadDistances::km(...self::DAVAO, ...[6.95, 126.2168]));
        $this->assertLessThan(95, (new TravelTimeEstimator)->estimate(SamalCrossing::km(...self::DAVAO, ...[6.95, 126.2168]))['distance_km']);
    }

    public function test_every_corrected_position_is_in_the_region_and_names_its_source(): void
    {
        $updates = json_decode((string) file_get_contents(base_path('database/data/listing-location-corrections-2026-12-17.json')), true)['updates'];
        $this->assertGreaterThan(100, count($updates));
        $this->assertCount(count($updates), array_unique(array_map(fn (array $u) => $u['kind'].$u['slug'], $updates)));
        foreach ($updates as $u) {
            $this->assertNotSame('', $u['source'], $u['slug']);
            $this->assertNotSame($u['before'], $u['after'], $u['slug']);
            $this->assertTrue($u['after']['latitude'] > 5.3 && $u['after']['latitude'] < 8.1 && $u['after']['longitude'] > 125 && $u['after']['longitude'] < 126.7, $u['slug']);
        }
    }
}
