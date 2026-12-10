<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureCurrentFoodDemonstrationMode;
use App\Support\Features;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class FoodModeResponseValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_mode_switch_during_generation_vetoes_stale_response_without_synthetic_body(): void
    {
        Features::set(Features::GLOBAL_DEMO_MODE, true);
        config(['food_restrictions.demo_mode' => true]);
        $request = Request::create('/plan/itinerary', 'GET', server: ['HTTP_ACCEPT' => 'application/json']);
        $response = app(EnsureCurrentFoodDemonstrationMode::class)->handle($request, function () {
            Features::set(Features::GLOBAL_DEMO_MODE, false);

            return response()->json(['synthetic_meal' => 'Must never leak']);
        });
        $this->assertSame(409, $response->getStatusCode());
        $this->assertStringNotContainsString('synthetic_meal', $response->getContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_mode_switch_blocks_an_export_but_does_not_interfere_with_admin_toggle_response(): void
    {
        config(['food_restrictions.demo_mode' => true]);
        Features::set(Features::GLOBAL_DEMO_MODE, false);
        $middleware = app(EnsureCurrentFoodDemonstrationMode::class);
        $this->assertSame(409, $middleware->handle(Request::create('/plan/itinerary/calendar.ics'), fn () => response('SYNTHETIC CALENDAR'))->getStatusCode());
        $this->assertSame(200, $middleware->handle(Request::create('/portal/admin/food-demo'), fn () => response('Mode saved'))->getStatusCode());
    }
}
