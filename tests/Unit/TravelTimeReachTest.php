<?php

namespace Tests\Unit;

use App\Services\Recommendation\Travel\TravelTimeEstimator;
use PHPUnit\Framework\TestCase;

/**
 * reachKm() lets the far-trip neighbourhood search compare places by distance instead of estimating every pair:
 * it must be exactly the boundary of the estimate, for every way of travelling, with and without a ferry.
 */
class TravelTimeReachTest extends TestCase
{
    public function test_reach_is_the_exact_boundary_of_the_estimate(): void
    {
        $estimator = new TravelTimeEstimator();
        $samal = 'Island Garden City of Samal';

        foreach ([null, 'tour_operator', 'jeep', 'taxi', 'personal_car', 'rental_car'] as $mode) {
            foreach ([30, 90, 150, 240] as $minutes) {
                foreach ([false, true] as $ferry) {
                    $reach = $estimator->reachKm($minutes, $ferry, $mode);
                    $from = $ferry ? $samal : null;
                    if ($reach < 0) {
                        $this->assertGreaterThan($minutes, $estimator->estimate(0.0, $from, null, $mode)['max_minutes']);

                        continue;
                    }
                    $this->assertLessThanOrEqual($minutes, $estimator->estimate($reach, $from, null, $mode)['max_minutes'], "$mode $minutes $ferry");
                    $this->assertGreaterThan($minutes, $estimator->estimate($reach + 1e-6, $from, null, $mode)['max_minutes'], "$mode $minutes $ferry");
                    // and below the boundary every distance is within it
                    foreach ([0.0, $reach / 3, $reach / 2, $reach * 0.99] as $km) {
                        $this->assertLessThanOrEqual($minutes, $estimator->estimate($km, $from, null, $mode)['max_minutes']);
                    }
                }
            }
        }
    }

    public function test_a_ferry_leg_is_one_that_starts_or_ends_on_the_island(): void
    {
        $estimator = new TravelTimeEstimator();
        $samal = 'Island Garden City of Samal';

        $this->assertTrue($estimator->isFerryLeg($samal, 'Davao City'));
        $this->assertTrue($estimator->isFerryLeg(null, $samal));
        $this->assertFalse($estimator->isFerryLeg($samal, $samal));
        $this->assertFalse($estimator->isFerryLeg('Davao City', 'Davao del Norte'));
        $this->assertLessThan($estimator->reachKm(150, false), $estimator->reachKm(150, true));
    }
}
