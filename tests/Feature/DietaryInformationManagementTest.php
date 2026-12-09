<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Accommodation;
use App\Models\EstablishmentAccount;
use App\Models\Region;
use App\Models\Restaurant;
use App\Models\RestaurantFoodPreference as Record;
use App\Support\DietaryInformation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Dietary information of a restaurant: Unknown until said, declared by the owner (reviewed by DOT before it is live), verified only
 * by DOT with proof, locked once verified, hidden for places that do not serve food, and read live by the planner.
 */
class DietaryInformationManagementTest extends TestCase
{
    use \Tests\Concerns\ApprovesListingDrafts;
    use RefreshDatabase;

    private function region(): Region
    {
        return Region::firstOrCreate(['name' => 'Davao City']);
    }

    private function restaurant(string $name = 'Owner Cafe'): Restaurant
    {
        return Restaurant::create([
            'slug' => Str::slug($name), 'name' => $name, 'location' => 'Davao City', 'region_id' => $this->region()->id, 'cuisine_type' => 'Cafe',
            'is_accredited' => true, 'rating' => 0, 'review_count' => 0, 'price_tier' => 'Mid-range', 'latitude' => 7.07, 'longitude' => 125.6,
        ]);
    }

    private function owner(string $kind, object $listing): EstablishmentAccount
    {
        return EstablishmentAccount::create([
            'business_name' => $listing->name, 'listing_kind' => $kind, 'matched_listing_id' => $listing->id, 'portal_key' => (string) Str::uuid(),
            'email' => 'owner-'.$kind.'@test.example.com', 'password_hash' => Hash::make('x'), 'contact_person' => 'Owner', 'contact_number' => '09170000000',
            'status' => 'approved', 'submitted_at' => now(),
        ]);
    }

    private ?AdminUser $admin = null;

    private function admin(): AdminUser
    {
        return $this->admin ??= AdminUser::create(['email' => 'dot@test.example.com', 'password_hash' => Hash::make('x'), 'full_name' => 'Ana Reyes', 'role' => 'super_admin']);
    }

    private function adminPayload(Restaurant $restaurant, array $dietary): array
    {
        return ['name' => $restaurant->name, 'location' => 'Davao City', 'region_id' => $this->region()->id, 'cuisine_type' => 'Cafe', 'dietary_form' => 1, 'dietary' => $dietary];
    }

    public function test_a_new_restaurant_starts_with_every_attribute_unknown(): void
    {
        $restaurant = $this->restaurant();

        foreach (DietaryInformation::current($restaurant) as $row) {
            $this->assertSame('unknown', $row['support']);
        }
        $this->assertSame([], DietaryInformation::statesFor([$restaurant->id]));
        $this->get(route('restaurants.show', $restaurant))->assertOk()->assertSee('Unknown. This restaurant has not told us');
    }

    public function test_the_owner_form_lists_the_six_attributes_and_the_allergens_in_three_states(): void
    {
        $restaurant = $this->restaurant();
        $html = $this->actingAs($this->owner('restaurant', $restaurant), 'establishment')->get('/portal/establishment/listing/dietary?modal=1')->assertOk()->getContent();

        foreach (['Halal', 'Vegan', 'Vegetarian', 'Gluten-free', 'Dairy-free', 'Pork-free'] as $label) {
            $this->assertStringContainsString($label, $html);
        }
        foreach (['Supported', 'Not supported', 'Unknown'] as $state) {
            $this->assertStringContainsString($state, $html);
        }
        $this->assertStringContainsString('name="dietary[allergen_peanut][support]"', $html);
        $this->assertStringContainsString('name="dietary_description"', $html);
    }

    public function test_it_is_hidden_for_places_that_do_not_serve_food(): void
    {
        $region = $this->region();
        $stay = Accommodation::create(['slug' => 'a-hotel', 'name' => 'A Hotel', 'location' => 'Davao City', 'region_id' => $region->id, 'type' => 'Hotel', 'is_accredited' => true, 'rating' => 0, 'review_count' => 0, 'price_tier' => 'Mid-range']);
        $owner = $this->owner('accommodation', $stay);

        $this->actingAs($owner, 'establishment')->get('/portal/establishment/listing/dietary')->assertNotFound();
        $this->actingAs($owner, 'establishment')->putJson('/portal/establishment/listing', ['section' => 'dietary', 'dietary' => ['vegan' => ['support' => 'supported']]])->assertNotFound();
        $this->actingAs($owner, 'establishment')->get('/portal/establishment/listing')->assertOk()->assertDontSee('id="dietary"', false);
    }

    public function test_an_owner_declaration_waits_for_dot_and_then_counts_as_declared_not_verified(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->owner('restaurant', $restaurant);

        $this->actingAs($owner, 'establishment')->putJson('/portal/establishment/listing', [
            'section' => 'dietary', 'dietary' => ['vegan' => ['support' => 'supported', 'evidence' => 'Plant-based menu'], 'halal_certified' => ['support' => 'not_supported']],
            'dietary_description' => 'Vegan menu every day.',
        ])->assertOk();

        $this->assertSame([], DietaryInformation::statesFor([$restaurant->id]), 'nothing is live before DOT approves');
        $this->assertNull($restaurant->fresh()->dietary_description);

        $this->approveDraftOf($owner);

        $states = DietaryInformation::statesFor([$restaurant->id])[$restaurant->id];
        $this->assertSame(['support' => 'supported', 'origin' => 'declared'], $states['vegan']);
        $this->assertSame(['support' => 'not_supported', 'origin' => 'declared'], $states['halal_certified']);
        $this->assertSame('Vegan menu every day.', $restaurant->fresh()->dietary_description);
        $this->get(route('restaurants.show', $restaurant))->assertSee('Declared by the establishment, not independently verified');
    }

    public function test_the_pages_still_render_with_a_dietary_draft_waiting_and_the_reviewer_sees_it(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->owner('restaurant', $restaurant);
        $this->actingAs($owner, 'establishment')->putJson('/portal/establishment/listing', ['section' => 'dietary', 'dietary' => ['vegan' => ['support' => 'supported']], 'dietary_description' => 'Plant-based.'])->assertOk();

        $this->actingAs($owner, 'establishment')->get('/portal/establishment/listing')->assertOk()->assertSee('Dietary information');
        $this->actingAs($owner, 'establishment')->get('/portal/establishment')->assertOk();
        $this->actingAs($owner, 'establishment')->post('/portal/establishment/listing/submit')->assertRedirect();

        $submission = \App\Models\ListingSubmission::first();
        $page = $this->actingAs($this->admin(), 'admin')->get('/portal/admin/listing-approvals');
        $page->assertOk()->assertSee('Dietary: Vegan')->assertSee('declared by the establishment, not verified');
    }

    public function test_an_owner_cannot_mark_anything_verified_or_overwrite_a_verification(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->owner('restaurant', $restaurant);
        DietaryInformation::applyVerification($restaurant, ['attributes' => ['vegan' => [
            'support' => 'supported', 'source_name' => 'DOT inspection', 'source_url' => 'https://example.test/inspection', 'evidence' => 'Inspected kitchen', 'checked_on' => '2026-10-01',
        ]]]);

        // an owner tries to claim "verified" evidence fields and to flip the verified attribute
        $this->actingAs($owner, 'establishment')->putJson('/portal/establishment/listing', [
            'section' => 'dietary', 'dietary' => ['vegan' => ['support' => 'not_supported', 'source_name' => 'Me', 'source_url' => 'https://example.test/me'], 'vegetarian' => ['support' => 'supported', 'source_name' => 'Me']],
        ])->assertOk();
        $this->approveDraftOf($owner);

        $vegan = Record::where('restaurant_id', $restaurant->id)->where('preference', 'vegan')->first();
        $this->assertSame('supported', $vegan->support, 'a verified attribute is locked for the owner');
        $this->assertSame('verified', $vegan->data_origin);

        $vegetarian = Record::where('restaurant_id', $restaurant->id)->where('preference', 'vegetarian')->first();
        $this->assertSame('declared', $vegetarian->data_origin, 'whatever an owner enters is a declaration');
        $this->assertNull($vegetarian->source_url);
        $this->assertSame('Declared by the establishment', $vegetarian->source_name);
    }

    public function test_dot_verification_needs_a_source_evidence_and_a_date(): void
    {
        $restaurant = $this->restaurant();
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')->putJson("/portal/admin/listings/restaurants/{$restaurant->id}", $this->adminPayload($restaurant, ['vegan' => ['support' => 'supported']]))
            ->assertStatus(422);
        $this->assertSame(0, Record::count());

        $this->actingAs($admin, 'admin')->putJson("/portal/admin/listings/restaurants/{$restaurant->id}", $this->adminPayload($restaurant, ['vegan' => [
            'support' => 'supported', 'source_name' => 'DOT inspection', 'source_url' => 'https://example.test/inspection', 'evidence' => 'Inspected kitchen', 'checked_on' => '2026-10-01',
        ]]))->assertOk();

        $this->assertSame(['support' => 'supported', 'origin' => 'verified'], DietaryInformation::statesFor([$restaurant->id])[$restaurant->id]['vegan']);
        $this->assertSame('verified', DietaryInformation::current($restaurant)['vegan']['origin']);
    }

    public function test_verified_halal_needs_certificate_details_and_a_valid_certificate(): void
    {
        $restaurant = $this->restaurant();
        $base = ['support' => 'supported', 'source_name' => 'Certifier', 'source_url' => 'https://example.test/c', 'evidence' => 'Certificate seen', 'checked_on' => '2026-10-01'];

        $this->actingAs($this->admin(), 'admin')->putJson("/portal/admin/listings/restaurants/{$restaurant->id}", $this->adminPayload($restaurant, ['halal_certified' => $base]))->assertStatus(422);

        $this->actingAs($this->admin(), 'admin')->putJson("/portal/admin/listings/restaurants/{$restaurant->id}", $this->adminPayload($restaurant, ['halal_certified' => $base + [
            'certifier' => 'IDCP', 'certificate_reference' => 'H-1', 'coverage' => 'Whole restaurant', 'valid_from' => '2025-01-01', 'expires_on' => '2020-01-01',
        ]]))->assertStatus(422);

        $this->actingAs($this->admin(), 'admin')->putJson("/portal/admin/listings/restaurants/{$restaurant->id}", $this->adminPayload($restaurant, ['halal_certified' => $base + [
            'certifier' => 'IDCP', 'certificate_reference' => 'H-1', 'coverage' => 'Whole restaurant', 'valid_from' => '2025-01-01', 'expires_on' => '2099-01-01',
        ]]))->assertOk();
        $this->assertSame('verified', DietaryInformation::statesFor([$restaurant->id])[$restaurant->id]['halal_certified']['origin']);
    }

    public function test_saving_other_listing_details_does_not_demand_fresh_proof_for_unchanged_answers(): void
    {
        $restaurant = $this->restaurant();
        $proof = ['support' => 'supported', 'source_name' => 'DOT inspection', 'source_url' => 'https://example.test/i', 'evidence' => 'Inspected', 'checked_on' => '2026-10-01'];
        DietaryInformation::applyVerification($restaurant, ['attributes' => ['vegan' => $proof]]);
        DietaryInformation::applyDeclaration($restaurant, ['attributes' => ['vegetarian' => ['support' => 'supported']]]);

        // the form re-sends what it was showing: the verified row with its proof, and the declared row without any
        $this->actingAs($this->admin(), 'admin')->putJson("/portal/admin/listings/restaurants/{$restaurant->id}", $this->adminPayload($restaurant, [
            'vegan' => $proof, 'vegetarian' => ['support' => 'supported'], 'dairy_free' => ['support' => 'unknown'],
        ]))->assertOk();

        $this->assertSame('declared', Record::where('restaurant_id', $restaurant->id)->where('preference', 'vegetarian')->value('data_origin'), 'an unchanged declaration stays a declaration');
    }

    public function test_the_admin_form_has_the_section_only_for_restaurants(): void
    {
        $restaurant = $this->restaurant();
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')->get("/portal/admin/listings/restaurants/{$restaurant->id}/edit?modal=1")->assertOk()->assertSee('Dietary information (verified)');
        $stay = Accommodation::create(['slug' => 'inn', 'name' => 'Inn', 'location' => 'Davao City', 'region_id' => $this->region()->id, 'type' => 'Hotel', 'is_accredited' => true, 'rating' => 0, 'review_count' => 0, 'price_tier' => 'Mid-range']);
        $this->actingAs($admin, 'admin')->get("/portal/admin/listings/accommodations/{$stay->id}/edit?modal=1")->assertOk()->assertDontSee('Dietary information (verified)');
    }

    public function test_a_change_made_here_reaches_the_next_itinerary_without_any_code_change(): void
    {
        $restaurant = $this->restaurant();
        $before = DietaryInformation::statesFor();
        $this->assertSame([], $before);

        DietaryInformation::applyVerification($restaurant, ['attributes' => ['halal_certified' => [
            'support' => 'supported', 'source_name' => 'IDCP', 'source_url' => 'https://example.test/h', 'evidence' => 'Seen', 'checked_on' => '2026-10-01',
            'certifier' => 'IDCP', 'certificate_reference' => 'H-1', 'coverage' => 'All', 'valid_from' => '2025-01-01', 'expires_on' => '2099-01-01',
        ]]]);

        $fit = \App\Support\FoodRestrictions::fit($restaurant, \App\Support\FoodRestrictions::combine(['halal'], null), DietaryInformation::statesFor()[$restaurant->id]);
        $this->assertTrue($fit['full']);
    }

    public function test_the_demo_command_refuses_production_and_writes_nothing_without_apply(): void
    {
        $this->restaurant('Plain Sample [SAMPLE]');

        $this->artisan('restaurants:dietary-demo')->assertSuccessful();
        $this->assertSame(0, Record::count());
        $this->assertSame(1, Restaurant::count());

        $this->artisan('restaurants:dietary-demo', ['--apply' => true])->assertSuccessful();
        $this->assertGreaterThan(0, Record::where('data_origin', 'demonstration')->count());
        $this->assertSame(0, Record::where('data_origin', '!=', 'demonstration')->count());
        $this->assertSame(1, Restaurant::count(), 'the [DEMO] restaurants are invisible outside demonstration mode');
        $this->assertSame([], DietaryInformation::statesFor(), 'demonstration rows are not read outside demonstration mode');

        config(['food_restrictions.demo_mode' => true]);
        $this->assertSame(13, Restaurant::count());
        $this->assertNotSame([], DietaryInformation::statesFor());

        $this->artisan('restaurants:dietary-demo', ['--remove' => true, '--apply' => true])->assertSuccessful();
        $this->assertSame(0, Record::count());
        $this->assertSame(1, Restaurant::count());
    }

    public function test_the_readiness_checklist_suggests_dietary_information_for_restaurants_only_and_never_requires_it(): void
    {
        $restaurant = $this->restaurant();
        $checks = fn ($kind, $listing) => collect(app(\App\Services\Establishment\ListingReadiness::class)->for($kind, $listing->load('photos'))['checks'])->keyBy('key');

        $this->assertFalse($checks('restaurant', $restaurant)['dietary']['ok']);
        $this->assertSame('Dietary information (optional)', $checks('restaurant', $restaurant)['dietary']['label']);

        Record::create(['restaurant_id' => $restaurant->id, 'preference' => 'vegan', 'support' => 'supported', 'data_origin' => 'declared', 'status' => 'declared']);
        $this->assertTrue($checks('restaurant', $restaurant->fresh())['dietary']['ok']);
        $this->assertArrayNotHasKey('dietary', $checks('destination', \App\Models\Destination::create([
            'slug' => 'a-place', 'name' => 'A Place', 'location' => 'Davao City', 'region_id' => $restaurant->region_id, 'type' => 'Nature & Leisure', 'is_accredited' => true, 'rating' => 0, 'review_count' => 0,
        ])));
    }
}
