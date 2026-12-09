<?php

namespace Tests\Unit;

use App\Services\Recommendation\Itinerary\RestaurantScore as R;
use Tests\TestCase;

/** The restaurant recommendation score and its adaptive thresholds (docs/FOOD_RESTRICTIONS.md has the worked examples). */
class RestaurantScoreTest extends TestCase
{
    public function test_the_defaults_are_the_documented_thresholds_and_weights(): void
    {
        $this->assertSame([0.75, 0.60, 0.45], R::thresholds());
        $this->assertSame(['proximity' => 50, 'cuisine' => 25, 'budget' => 25], R::weights());
        $this->assertSame(100, array_sum(R::weights()));
    }

    public function test_proximity_alone_when_no_cuisine_was_named_and_no_price_is_recorded(): void
    {
        $this->assertSame(0.7, R::score(3.0, 10.0, null, null, 'Mid-range')['score']);
        $this->assertSame(1.0, R::score(0.0, 10.0, null, null, null)['score']);
        $this->assertSame(0.0, R::score(12.0, 10.0, null, null, null)['score'], 'beyond the radius is clamped, never negative');
    }

    public function test_worked_example_all_three_components(): void
    {
        // 2 km of 10 (0.8), right cuisine (1), price one step off (0.5): (50*0.8 + 25*1 + 25*0.5) / 100 = 0.775.
        $r = R::score(2.0, 10.0, true, 'Premium', 'Mid-range');
        $this->assertSame(0.775, $r['score']);
        $this->assertSame(0, R::level($r['score']));
        $this->assertContains('its prices are above the budget you chose', $r['gaps']);
    }

    public function test_a_component_that_does_not_apply_is_left_out_not_scored_zero(): void
    {
        $with = R::score(2.0, 10.0, null, 'Mid-range', 'Mid-range')['score'];   // proximity 0.8, budget 1 -> (40 + 25) / 75
        $this->assertSame(round(65 / 75, 4), $with);
        $this->assertNotSame(round(65 / 100, 4), $with);
    }

    public function test_levels_follow_the_thresholds_and_the_last_resort_is_one_past_them(): void
    {
        $this->assertSame(0, R::level(0.75));
        $this->assertSame(1, R::level(0.7499));
        $this->assertSame(1, R::level(0.60));
        $this->assertSame(2, R::level(0.45));
        $this->assertSame(3, R::level(0.4499));
        $this->assertSame(3, R::level(0.0));
    }

    public function test_the_thresholds_and_weights_are_configurable(): void
    {
        config(['food_restrictions.restaurant.thresholds' => [0.5, 0.9], 'food_restrictions.restaurant.weights.proximity' => 100]);

        $this->assertSame([0.9, 0.5], R::thresholds(), 'always ordered strictest first');
        $this->assertSame(1, R::level(0.6));
        $this->assertSame(round(80 / 150, 4), R::score(2.0, 10.0, false, 'Premium', 'Budget-Friendly')['score'], 'proximity 0.8 x 100, cuisine 0, budget two tiers off 0');
    }
}
