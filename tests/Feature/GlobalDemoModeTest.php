<?php

namespace Tests\Feature;

use App\Http\Middleware\FoodDemoSession;
use App\Models\AdminUser;
use App\Models\Destination;
use App\Models\FoodDemoLink;
use App\Models\Itinerary;
use App\Models\Region;
use App\Models\Restaurant;
use App\Models\TouristPreference;
use App\Support\Features;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Global Demonstration Mode: one server-side switch, changed only by a DOT administrator, that puts every visitor on every device in
 * demonstration mode, and that nothing a visitor holds (an old session flag, an old link) can override.
 */
class GlobalDemoModeTest extends TestCase
{
    use RefreshDatabase;

    private const BANNER = 'simulated records for academic demonstration';

    protected function setUp(): void
    {
        parent::setUp();
        $region = Region::firstOrCreate(['name' => 'Davao City']);
        foreach ([false, true] as $demo) {
            $tag = $demo ? 'demo' : 'real';
            Destination::create(['slug' => "$tag-falls", 'name' => ucfirst($tag).' Falls', 'location' => 'Davao City', 'region_id' => $region->id,
                'type' => 'Nature & Adventure', 'is_accredited' => true, 'rating' => 0, 'review_count' => 0, 'latitude' => 7.1, 'longitude' => 125.5,
                'is_demonstration' => $demo]);
            Restaurant::create(['slug' => "$tag-kusina", 'name' => ucfirst($tag).' Kusina', 'location' => 'Davao City', 'region_id' => $region->id,
                'cuisine_type' => 'Filipino', 'is_accredited' => true, 'rating' => 0, 'review_count' => 0, 'latitude' => 7.07, 'longitude' => 125.61,
                'opening_hours' => '8:00 AM–8:00 PM', 'is_demonstration' => $demo]);
        }
    }

    private function admin(): AdminUser
    {
        return AdminUser::firstOrCreate(['email' => 'global-admin@x.test'], ['email' => 'global-admin@x.test', 'password_hash' => Hash::make('x'), 'full_name' => 'Admin', 'role' => 'super_admin']);
    }

    /** A fresh browser: no session, no sign-in. */
    private function newDevice(): void
    {
        $this->flushSession();
        $this->app['auth']->guard('admin')->logout();
    }

    private function switchTo(bool $on): void
    {
        $this->actingAs($this->admin(), 'admin')->post('/portal/admin/food-demo', ['enable' => $on ? 1 : 0])->assertRedirect(route('admin.food-demo'));
        $this->newDevice();
    }

    public function test_only_a_signed_in_administrator_can_change_it_and_it_is_stored_on_the_server(): void
    {
        $this->post('/portal/admin/food-demo', ['enable' => 1])->assertRedirect('/portal/login');
        $this->assertFalse(Features::on(Features::GLOBAL_DEMO_MODE));

        $this->switchTo(true);
        $this->assertDatabaseHas('feature_flags', ['name' => Features::GLOBAL_DEMO_MODE, 'enabled' => true]);

        $this->actingAs($this->admin(), 'admin')->get('/portal/admin/food-demo')->assertOk()->assertSee('data-demo-status="on"', false);
        $this->get('/portal/admin')->assertOk()->assertSee('Global demonstration mode');
    }

    public function test_every_device_without_any_link_or_sign_in_sees_the_expanded_catalogue_with_the_disclosure(): void
    {
        $this->switchTo(true);

        foreach (range(1, 5) as $device) {
            $this->newDevice();
            $home = $this->get('/')->assertOk()->assertSee(self::BANNER);
            $this->assertStringContainsString('1 simulated destinations', $home->getContent());
            $this->get('/destinations')->assertOk()->assertSee('Demo Falls');
            $this->get('/restaurants')->assertOk()->assertSee('Demo Kusina');
            $this->get('/destinations/demo-falls')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
            $this->assertTrue(config('food_restrictions.demo_mode'), "device $device");
        }
    }

    public function test_turning_it_off_returns_every_device_to_ordinary_mode_on_its_next_request_and_deletes_nothing(): void
    {
        $this->switchTo(true);
        // The very first request of a fresh process: the mode is decided before the page's record is looked up.
        config(['food_restrictions.demo_mode' => false]);
        $this->get('/destinations/demo-falls')->assertOk();

        $this->switchTo(false);
        $this->get('/')->assertOk()->assertDontSee(self::BANNER);
        $this->get('/destinations')->assertOk()->assertDontSee('Demo Falls')->assertSee('Real Falls');
        $this->get('/restaurants')->assertOk()->assertDontSee('Demo Kusina');
        $this->get('/destinations/demo-falls')->assertNotFound();
        $this->assertFalse(config('food_restrictions.demo_mode'));

        config(['food_restrictions.demo_mode' => true]);
        $this->assertSame(2, Destination::count(), 'nothing deleted');
        $this->assertSame(2, Restaurant::count());
    }

    public function test_homepage_counts_follow_the_mode_and_are_counted_not_typed(): void
    {
        // Order on the page: destinations, areas covered, accommodations (the restaurants counter was removed on 13 December).
        $count = function (): array {
            preg_match_all('/class="stat-num"[^>]*>\s*([0-9]+)\s*</', $this->get('/')->getContent(), $m);

            return array_slice(array_map('intval', $m[1]), 0, 2);
        };

        $this->assertSame([1, 1], $count(), 'off: real records only');
        $this->switchTo(true);
        $this->assertSame([2, 1], $count(), 'on: real and simulated');
    }

    public function test_an_old_session_flag_or_demonstration_link_can_neither_turn_it_on_nor_keep_it_on(): void
    {
        $link = FoodDemoLink::issue(60, null, null);

        // The old link now only opens the home page and grants nothing.
        $this->get($link->url())->assertRedirect(route('home'));
        $this->get('/')->assertDontSee(self::BANNER);

        // Leftovers of the retired mechanisms, even for a signed-in administrator, do nothing while the switch is off.
        $this->withSession([FoodDemoSession::LINK_KEY => $link->id, FoodDemoSession::KEY => true])->get('/')->assertDontSee(self::BANNER);
        $this->actingAs($this->admin(), 'admin')->withSession([FoodDemoSession::KEY => true])->get('/destinations')->assertDontSee('Demo Falls');
        $this->assertFalse(config('food_restrictions.demo_mode'));

        // Nor can a visitor ask for it.
        $this->newDevice();
        $this->get('/destinations?food_demo_mode=1&demo=1')->assertDontSee('Demo Falls');
    }

    public function test_search_engines_never_get_a_demonstration_record_even_while_it_is_on(): void
    {
        $this->switchTo(true);

        $this->withHeader('User-Agent', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)')
            ->get('/destinations')->assertOk()->assertDontSee('Demo Falls')->assertDontSee(self::BANNER);

        // The sitemap is cached for everyone: even when a demonstration-mode visitor builds it, it lists real records only.
        $this->flushHeaders();   // back to an ordinary browser, which is in demonstration mode
        Cache::forget('sitemap.xml');
        $xml = $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertStringContainsString('real-falls', $xml);
        $this->assertStringNotContainsString('demo-falls', $xml);
        $this->assertStringNotContainsString('demo-kusina', $xml);
        $this->assertTrue(config('food_restrictions.demo_mode'), 'the request mode is restored after the sitemap');
    }

    public function test_a_plan_made_in_demonstration_mode_is_marked_and_hidden_once_it_is_off(): void
    {
        $preference = TouristPreference::create(['travel_days' => 1, 'travel_type' => 'Solo', 'budget' => 'Mid-range', 'accommodation_pref' => 'Hotel', 'distance_pref' => 'near']);

        config(['food_restrictions.demo_mode' => false]);
        $real = Itinerary::create(['preference_id' => $preference->id, 'total_days' => 1]);
        config(['food_restrictions.demo_mode' => true]);
        $demo = Itinerary::create(['preference_id' => $preference->id, 'total_days' => 1]);

        $this->assertFalse($real->fresh()->is_demonstration);
        $this->assertTrue($demo->fresh()->is_demonstration);

        config(['food_restrictions.demo_mode' => false]);
        $this->assertNull(Itinerary::find($demo->id), 'not shown or counted as a real recommendation');
        $this->assertNotNull(Itinerary::find($real->id));
        $this->assertSame(2, Itinerary::withoutGlobalScope('demonstration')->count(), 'nothing deleted');
    }

    public function test_saved_and_shared_links_to_a_demonstration_plan_stop_working_when_it_is_off(): void
    {
        $preference = TouristPreference::create(['travel_days' => 1, 'travel_type' => 'Solo', 'budget' => 'Mid-range', 'accommodation_pref' => 'Hotel', 'distance_pref' => 'near']);
        config(['food_restrictions.demo_mode' => true]);
        $plan = Itinerary::create(['preference_id' => $preference->id, 'total_days' => 1]);
        $keep = app(\App\Services\Itineraries\ItineraryKeep::class);
        $secret = $keep->issue($plan);

        $this->switchTo(false);
        $this->get(route('plan.kept.open', $secret))->assertNotFound();
        $this->get(route('plan.kept.shared', $keep->shareSecret($secret)))->assertNotFound();
        $this->get('/plan/itinerary/calendar.ics')->assertRedirect(route('plan.edit'));
    }

    public function test_an_explicit_off_wins_over_the_servers_own_setting_and_an_unset_switch_falls_back_to_it(): void
    {
        $this->app->instance('food_demo.server', true);   // FOOD_DEMO_MODE=true on this server
        $this->get('/')->assertSee(self::BANNER);

        \App\Support\Features::set(Features::GLOBAL_DEMO_MODE, false);
        $this->get('/')->assertDontSee(self::BANNER);
        $this->assertFalse(FoodDemoSession::currentlyOn());

        \Illuminate\Support\Facades\DB::table('feature_flags')->where('name', Features::GLOBAL_DEMO_MODE)->delete();
        $this->app->instance('food_demo.server', false);
        $this->assertFalse(FoodDemoSession::currentlyOn(), 'no stored switch and the live default: ordinary');
        \App\Support\Features::set(Features::GLOBAL_DEMO_MODE, true);
        $this->assertTrue(FoodDemoSession::currentlyOn(), 'read afresh, so a change during a request is visible');
    }

    public function test_the_banner_sits_inside_the_fixed_topbar_so_it_is_never_covered(): void
    {
        $this->switchTo(true);

        foreach (['/plan', '/'] as $path) {
            $html = $this->get($path)->assertOk()->getContent();
            $bar = strpos($html, 'class="site-topbar"');
            $banner = strpos($html, 'food-demo-banner');
            $header = strpos($html, '<header class="site-header"');
            $this->assertTrue($bar !== false && $banner !== false && $header !== false && $bar < $banner && $banner < $header, "banner inside the topbar on $path");
        }
    }
}
