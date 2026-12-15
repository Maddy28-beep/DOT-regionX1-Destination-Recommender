<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Services\Recommendation\RestaurantMealGuard;
use App\Support\Features;
use App\Support\OpeningHours;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Made-up hours exist only in demonstration mode, always say so, and never replace or become a restaurant's real hours. */
class SimulatedRestaurantHoursTest extends TestCase
{
    use RefreshDatabase;

    private function restaurant(array $attributes = []): Restaurant
    {
        return Restaurant::create($attributes + ['slug' => 'no-hours-diner', 'name' => 'No Hours Diner', 'location' => 'Davao City', 'is_accredited' => true]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['simulated_restaurant_hours' => ['no-hours-diner' => '7:00 AM–9:00 PM']]);
    }

    public function test_they_are_used_and_labelled_only_while_demonstration_mode_is_on(): void
    {
        $r = $this->restaurant();

        config(['food_restrictions.demo_mode' => false]);
        $this->assertNull($r->effectiveHours());
        $this->assertSame(RestaurantMealGuard::HOURS_UNKNOWN, RestaurantMealGuard::hoursNote($r));

        config(['food_restrictions.demo_mode' => true]);
        $this->assertSame('7:00 AM–9:00 PM', $r->effectiveHours());
        $this->assertStringContainsString('Simulated opening hours', RestaurantMealGuard::hoursNote($r));
        $this->assertNull($r->fresh()->opening_hours, 'never written to the restaurant');
    }

    public function test_hours_on_record_always_win(): void
    {
        config(['food_restrictions.demo_mode' => true]);
        $r = $this->restaurant(['opening_hours' => '10:00 AM–8:00 PM']);

        $this->assertSame('10:00 AM–8:00 PM', $r->effectiveHours());
        $this->assertFalse($r->hasSimulatedHours());
        $this->assertSame('', RestaurantMealGuard::hoursNote($r));
    }

    public function test_the_restaurant_page_labels_them_and_goes_back_when_the_mode_is_off(): void
    {
        $this->restaurant();
        Features::set(Features::GLOBAL_DEMO_MODE, true);
        $this->get('/restaurants/no-hours-diner')->assertOk()->assertSee('7:00 AM–9:00 PM (simulated, for demonstration only)');

        Features::set(Features::GLOBAL_DEMO_MODE, false);
        $this->get('/restaurants/no-hours-diner')->assertOk()->assertDontSee('simulated, for demonstration only')->assertDontSee('7:00 AM–9:00 PM');
    }

    public function test_every_listed_time_can_be_read(): void
    {
        $hours = require config_path('simulated_restaurant_hours.php');
        $this->assertCount(129, $hours);
        foreach ($hours as $slug => $text) {
            $this->assertNotEmpty(OpeningHours::windows($text), $slug);
        }
    }
}
