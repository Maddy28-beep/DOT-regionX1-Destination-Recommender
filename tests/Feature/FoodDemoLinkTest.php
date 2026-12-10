<?php

namespace Tests\Feature;

use App\Http\Middleware\FoodDemoSession;
use App\Models\AdminUser;
use App\Models\FoodDemoLink;
use App\Models\Region;
use App\Models\Restaurant;
use App\Models\RestaurantFoodPreference as Record;
use App\Support\DemoDietaryDataset;
use App\Support\DietaryInformation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The shareable demonstration link: any device, no account, no administrative rights, ends on expiry or revoke, and never touches a
 * stored record or an ordinary visitor.
 */
class FoodDemoLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DemoDietaryDataset::flush();
        $region = Region::firstOrCreate(['name' => 'Davao City']);
        foreach (range(1, 4) as $i) {
            Restaurant::create(['slug' => "p-$i", 'name' => "Place $i", 'location' => 'Davao City', 'region_id' => $region->id, 'cuisine_type' => 'Filipino',
                'is_accredited' => true, 'rating' => 0, 'review_count' => 0, 'latitude' => 7.0 + $i / 100, 'longitude' => 125.5, 'opening_hours' => '8:00 AM–8:00 PM']);
        }
    }

    private function admin(): AdminUser
    {
        return AdminUser::create(['email' => 'link-admin@x.test', 'password_hash' => Hash::make('x'), 'full_name' => 'Admin', 'role' => 'super_admin']);
    }

    private function secretOf(FoodDemoLink $link): string
    {
        return substr($link->url(), strrpos($link->url(), '/') + 1);
    }

    public function test_only_an_administrator_can_create_or_revoke_a_link(): void
    {
        $link = FoodDemoLink::issue(60, null, null);

        $this->post('/portal/admin/food-demo/links', ['minutes' => 60])->assertRedirect('/portal/login');
        $this->post("/portal/admin/food-demo/links/{$link->id}/revoke")->assertRedirect('/portal/login');
        $this->assertNull($link->fresh()->revoked_at);
        $this->assertSame(1, FoodDemoLink::count());
    }

    public function test_the_administrator_creates_a_link_with_a_chosen_expiry_and_it_is_shown_to_copy(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')->post('/portal/admin/food-demo/links', ['minutes' => 240, 'label' => 'Panel'])->assertRedirect(route('admin.food-demo'));

        $link = FoodDemoLink::firstOrFail();
        $this->assertTrue($link->isActive());
        $this->assertEqualsWithDelta(240 * 60, now()->diffInSeconds($link->expires_at, false), 5);
        $this->assertSame((string) $admin->getKey(), $link->created_by);
        $this->get('/portal/admin/food-demo')->assertOk()->assertSee('Generate Demo Link')->assertSee('Copy Demo Link')->assertSee('Revoke Demo Access')
            ->assertSee('Access expiration')->assertSee($link->url(), false)->assertSee('Active');
    }

    public function test_an_expiry_outside_the_offered_choices_is_refused(): void
    {
        $this->actingAs($this->admin(), 'admin')->post('/portal/admin/food-demo/links', ['minutes' => 99999999])->assertSessionHasErrors('minutes');
        $this->assertSame(0, FoodDemoLink::count());
    }

    public function test_the_secret_is_never_stored_in_the_clear(): void
    {
        $link = FoodDemoLink::issue(60, null, null);
        $secret = $this->secretOf($link);

        $this->assertNotSame($secret, $link->token_hash);
        $this->assertSame(hash('sha256', $secret), $link->token_hash);
        $this->assertStringNotContainsString($secret, (string) $link->token_encrypted);
        $this->assertStringNotContainsString($secret, json_encode(\DB::table('food_demo_links')->get()));
    }

    public function test_a_visitor_with_the_link_gets_demonstration_mode_without_any_account_and_without_admin_rights(): void
    {
        $link = FoodDemoLink::issue(60, null, null);

        $this->get($link->url())->assertRedirect(route('plan.choose'))->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertSame($link->id, session(FoodDemoSession::LINK_KEY));

        $this->get('/plan')->assertOk()->assertSee('made-up sample data')->assertSee('simulated')->assertSee('Exit demonstration')->assertDontSee('Turn off');
        $this->assertTrue(config('food_restrictions.demo_mode'));
        $this->assertNotEmpty(DietaryInformation::statesFor(), 'the demonstration answers are in play');
        $this->assertGuest('admin');
        $this->assertSame(1, $link->fresh()->uses);

        // No administrative page opens for this visitor.
        foreach (['/portal/admin/food-demo', '/portal/admin', '/portal/admin/audit-log'] as $path) {
            $this->get($path)->assertRedirect('/portal/login');
        }
        $this->post('/portal/admin/food-demo', ['enable' => 1])->assertRedirect('/portal/login');
        $this->post('/portal/admin/food-demo/links', ['minutes' => 60])->assertRedirect('/portal/login');
    }

    public function test_demonstration_mode_stays_on_across_the_planning_pages(): void
    {
        $link = FoodDemoLink::issue(60, null, null);
        $this->get($link->url());

        foreach (['/plan/start', '/plan', '/destinations'] as $path) {
            $this->get($path)->assertOk()->assertSee('made-up sample data');
        }
    }

    public function test_each_device_has_its_own_session_and_an_ordinary_visitor_is_untouched(): void
    {
        $link = FoodDemoLink::issue(60, null, null);
        $this->get($link->url());
        $this->get('/plan')->assertSee('made-up sample data');

        // Another device with no link: a fresh session.
        $this->flushSession();
        $this->get('/plan')->assertOk()->assertDontSee('made-up sample data');
        $this->assertFalse(config('food_restrictions.demo_mode'));
        $this->assertSame([], DietaryInformation::statesFor());

        // A second device opening the same link gets it too, independently.
        $this->flushSession();
        $this->get($link->url());
        $this->get('/plan')->assertSee('made-up sample data');
        $this->assertSame(2, $link->fresh()->uses);
    }

    public function test_an_expired_link_is_refused_and_a_session_that_used_it_loses_the_mode(): void
    {
        $link = FoodDemoLink::issue(60, null, null);
        $this->get($link->url());
        $this->get('/plan')->assertSee('made-up sample data');

        $this->travel(61)->minutes();
        $this->get('/plan')->assertOk()->assertDontSee('made-up sample data');
        $this->assertFalse(config('food_restrictions.demo_mode'));
        $this->assertNull(session(FoodDemoSession::LINK_KEY));

        $this->flushSession();
        $this->get($link->url())->assertStatus(410)->assertSee('no longer valid');
        $this->assertSame('expired', $link->fresh()->status());
    }

    public function test_revoking_ends_it_at_once_for_everyone_using_it(): void
    {
        $link = FoodDemoLink::issue(1440, null, null);
        $this->get($link->url());
        $this->get('/plan')->assertSee('made-up sample data');

        $this->actingAs($this->admin(), 'admin')->post("/portal/admin/food-demo/links/{$link->id}/revoke")->assertRedirect(route('admin.food-demo'));
        $this->assertSame('revoked', $link->fresh()->status());
        $this->app['auth']->guard('admin')->logout();

        $this->get('/plan')->assertOk()->assertDontSee('made-up sample data');
        $this->assertFalse(config('food_restrictions.demo_mode'));
        $this->flushSession();
        $this->get($link->url())->assertStatus(410);
    }

    public function test_guessed_unknown_or_malformed_links_all_look_the_same(): void
    {
        $this->get('/demo/'.str_repeat('a', 48))->assertStatus(410)->assertSee('no longer valid');
        $this->get('/demo/short')->assertNotFound();
        $this->get('/demo/'.str_repeat('a', 48).'x%27')->assertStatus(404);
        $this->assertFalse(config('food_restrictions.demo_mode'));
    }

    public function test_a_forged_session_or_request_value_does_nothing(): void
    {
        $link = FoodDemoLink::issue(60, null, null);
        $link->revoke();

        $this->withSession([FoodDemoSession::LINK_KEY => $link->id])->get('/plan')->assertOk()->assertDontSee('made-up sample data');
        $this->withSession([FoodDemoSession::LINK_KEY => 999999])->get('/plan')->assertOk()->assertDontSee('made-up sample data');
        $this->get('/plan?food_demo_link=1&token='.$this->secretOf($link))->assertOk()->assertDontSee('made-up sample data');
        $this->assertFalse(config('food_restrictions.demo_mode'));
    }

    public function test_exiting_returns_that_browser_to_the_normal_planner(): void
    {
        $link = FoodDemoLink::issue(60, null, null);
        $this->get($link->url());

        $this->post('/demo-exit')->assertRedirect(route('home'));
        $this->get('/plan')->assertOk()->assertDontSee('made-up sample data');
        $this->assertNull(session(FoodDemoSession::LINK_KEY));
    }

    public function test_nothing_simulated_is_stored_as_a_genuine_record(): void
    {
        $rows = Record::count();
        $link = FoodDemoLink::issue(60, null, null);

        $this->get($link->url());
        $this->get('/plan')->assertOk();
        DemoDietaryDataset::all();

        $this->assertSame($rows, Record::count());
        $this->assertSame(0, Record::where('data_origin', 'demonstration')->count());
    }

    public function test_the_link_view_never_reveals_the_secret_of_other_links_to_visitors(): void
    {
        $link = FoodDemoLink::issue(60, null, null);
        $this->get($link->url());

        $this->get('/plan')->assertDontSee($this->secretOf($link), false);
    }

    public function test_the_banner_sits_inside_the_fixed_topbar_so_it_is_never_covered(): void
    {
        $link = FoodDemoLink::issue(60, null, null);
        $this->get($link->url());

        foreach (['/plan', '/'] as $path) {
            $html = $this->get($path)->assertOk()->getContent();
            $bar = strpos($html, 'class="site-topbar"');
            $banner = strpos($html, 'food-demo-banner');
            $header = strpos($html, '<header class="site-header"');
            $this->assertTrue($bar !== false && $banner !== false && $header !== false && $bar < $banner && $banner < $header, "banner inside the topbar on $path");
        }
    }
}
