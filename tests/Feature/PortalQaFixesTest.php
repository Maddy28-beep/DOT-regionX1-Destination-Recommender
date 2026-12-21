<?php

namespace Tests\Feature;

use App\Models\Accommodation;
use App\Models\AdminUser;
use App\Models\Destination;
use App\Models\EstablishmentAccount;
use App\Models\ListingPhoto;
use App\Models\ListingSubmission;
use App\Models\Notification;
use App\Models\Package;
use App\Models\Region;
use App\Models\Restaurant;
use App\Models\RestaurantFoodPreference as Record;
use App\Models\TourOperator;
use App\Services\Listings\ListingDraft;
use App\Support\ItineraryText;
use App\Support\ListingSlug;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * What the first full check of the DOT console and the partner portal found (December 2026): saves that failed or quietly
 * changed something else, limits that did not match the database, and access that could not be taken back.
 */
class PortalQaFixesTest extends TestCase
{
    use RefreshDatabase;

    private ?AdminUser $admin = null;

    private function admin(): AdminUser
    {
        return $this->admin ??= AdminUser::create(['email' => 'dot@test.example.com', 'password_hash' => Hash::make('x'), 'full_name' => 'Ana Reyes', 'role' => 'super_admin']);
    }

    private function regionId(): int
    {
        return Region::firstOrCreate(['name' => 'Davao City'])->id;
    }

    private function make(string $class, string $name, array $more = [])
    {
        return $class::create($more + ['slug' => Str::slug($name), 'name' => $name, 'location' => 'Davao City', 'region_id' => $this->regionId(), 'is_accredited' => true, 'rating' => 0, 'review_count' => 0]);
    }

    private function partner(string $kind, $listing, string $email = 'owner@test.example.com', string $status = 'approved'): EstablishmentAccount
    {
        return EstablishmentAccount::create([
            'business_name' => $listing?->name ?? 'New Place', 'listing_kind' => $kind, 'matched_listing_id' => $listing?->id, 'portal_key' => (string) Str::uuid(),
            'email' => $email, 'password_hash' => Hash::make('right-password'), 'contact_person' => 'Owner', 'contact_number' => '09170000000', 'status' => $status, 'submitted_at' => now(),
        ]);
    }

    // ---------- DOT's listing form ----------

    public function test_a_stay_with_no_room_types_can_be_saved(): void
    {
        $stay = $this->make(Accommodation::class, 'Plain Inn');

        $this->actingAs($this->admin(), 'admin')->put("/portal/admin/listings/accommodations/{$stay->id}", ['name' => 'Plain Inn', 'location' => 'Davao City', 'room_types' => ''])->assertRedirect();
        $this->assertSame(0, $stay->roomTypes()->count());
    }

    public function test_room_types_are_checked_line_by_line(): void
    {
        $stay = $this->make(Accommodation::class, 'Plain Inn');
        $send = fn (string $rooms) => $this->actingAs($this->admin(), 'admin')->put("/portal/admin/listings/accommodations/{$stay->id}", ['name' => 'Plain Inn', 'location' => 'Davao City', 'room_types' => $rooms]);

        $send("Standard | 2000 | 3000\nDeluxe | about 5k")->assertSessionHasErrors('room_types');
        $send(str_repeat('r', 101))->assertSessionHasErrors('room_types');
        $send("Standard | 2000 | 3000\nFamily |  | ")->assertSessionHasNoErrors();
        $this->assertSame(['Standard', 'Family'], $stay->roomTypes()->orderBy('id')->pluck('name')->all());
    }

    public function test_a_restaurant_may_list_two_phone_numbers(): void
    {
        $restaurant = $this->make(Restaurant::class, 'Two Phones');
        $two = '(082) 221-0000 / 0917 000 0000';

        $this->actingAs($this->admin(), 'admin')->put("/portal/admin/listings/restaurants/{$restaurant->id}", ['name' => 'Two Phones', 'location' => 'Davao City', 'contact_number' => $two])->assertSessionHasNoErrors();
        $this->assertSame($two, $restaurant->fresh()->contact_number);
    }

    public function test_impossible_values_are_refused_with_a_message_not_an_error_page(): void
    {
        $this->actingAs($this->admin(), 'admin');

        $this->post('/portal/admin/listings/destinations', ['name' => 'No Place'])->assertSessionHasErrors('location');
        $this->post('/portal/admin/listings/destinations', ['name' => '!!!', 'location' => 'x'])->assertSessionHasErrors('name');
        $this->post('/portal/admin/listings/destinations', ['name' => 'Costly', 'location' => 'x', 'entry_fee_min' => 99999999999, 'distance_km' => 1234567])->assertSessionHasErrors(['entry_fee_min', 'distance_km']);
        $this->post('/portal/admin/listings/packages', ['name' => 'Long Line', 'inclusions' => "Lunch\n".str_repeat('x', 151)])->assertSessionHasErrors('inclusions');
        $this->assertSame(0, Destination::count() + Package::count());
    }

    public function test_only_the_highest_fee_may_be_given(): void
    {
        $this->actingAs($this->admin(), 'admin')->post('/portal/admin/listings/destinations', ['name' => 'Fee Park', 'location' => 'x', 'entry_fee_max' => 50])->assertSessionHasNoErrors();
        $this->assertSame('50.00', (string) Destination::firstOrFail()->entry_fee_max);
    }

    public function test_a_long_name_gets_a_web_address_that_fits(): void
    {
        $name = rtrim(str_repeat('Samal Island ', 11));
        $first = ListingSlug::for(Destination::class, $name);
        $this->make(Destination::class, $name, ['slug' => $first]);
        $second = ListingSlug::for(Destination::class, $name);

        $this->assertLessThanOrEqual(ListingSlug::MAX, strlen($first));
        $this->assertLessThanOrEqual(ListingSlug::MAX, strlen($second));
        $this->assertNotSame($first, $second);
    }

    public function test_saving_a_restaurant_never_turns_made_up_dietary_data_into_verified_information(): void
    {
        config(['food_restrictions.synthetic_dietary' => true, 'food_restrictions.demo_mode' => true]);
        $restaurant = $this->make(Restaurant::class, 'Sample Cafe [SAMPLE]');
        $row = ['restaurant_id' => $restaurant->id, 'status' => 'confirmed', 'support' => 'supported', 'source_name' => 'Generated', 'source_url' => 'https://example.com', 'evidence' => 'Made up.', 'checked_on' => today()];
        Record::create($row + ['preference' => 'vegan', 'data_origin' => Record::SYNTHETIC]);
        Record::create($row + ['preference' => 'pork_free', 'data_origin' => Record::DEMONSTRATION]);

        $page = $this->actingAs($this->admin(), 'admin')->get("/portal/admin/listings/restaurants/{$restaurant->id}/edit")->assertOk();
        $page->assertDontSee('Made up.');

        // What the form posts when nothing is touched: Unknown for everything DOT has not verified.
        $dietary = collect(Record::attributes())->map(fn () => ['support' => 'unknown', 'evidence' => null, 'source_name' => null, 'source_url' => null, 'checked_on' => null])->all();
        $this->put("/portal/admin/listings/restaurants/{$restaurant->id}", ['name' => 'Sample Cafe [SAMPLE]', 'location' => 'Davao City', 'dietary_form' => 1, 'dietary' => $dietary])->assertSessionHasNoErrors();

        $this->assertSame([Record::DEMONSTRATION, Record::SYNTHETIC], Record::where('restaurant_id', $restaurant->id)->orderBy('data_origin')->pluck('data_origin')->all());
    }

    // ---------- packages ----------

    private function operatorWithPackage(array $inclusions): array
    {
        $operator = $this->make(TourOperator::class, 'Island Explorers');
        $package = $this->make(Package::class, 'Day Tour', ['tour_operator_id' => $operator->id, 'description' => str_repeat('A good day out. ', 4), 'price_per_pax' => 1500, 'status' => Package::STATUS_LIVE]);
        foreach ($inclusions as $item) {
            $package->inclusions()->create(['item' => $item]);
        }
        $package->replaceDays([['title' => 'Boat and lunch', 'description' => null]]);

        return [$this->partner('tour_operator', $operator), $package];
    }

    private function packageForm(Package $package, array $over = []): array
    {
        return $over + ['intent' => 'save', 'name' => $package->name, 'description' => $package->description, 'price_per_pax' => 1500, 'price_tier' => 'Mid-range', 'itinerary' => 'Boat and lunch', 'inclusions' => $package->inclusionChoices()];
    }

    public function test_an_operators_edit_keeps_inclusions_that_are_not_among_the_usual_ones(): void
    {
        [$account, $package] = $this->operatorWithPackage(['Snorkeling gear', 'Meals']);

        $this->actingAs($account, 'establishment')->get("/portal/establishment/packages/{$package->id}/edit")->assertOk()->assertSee('Snorkeling gear');
        $this->put("/portal/establishment/packages/{$package->id}", $this->packageForm($package, ['inclusions' => ['Snorkeling gear', 'Meals']]))->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing(['Snorkeling gear', 'Meals'], $package->inclusions()->pluck('item')->all());

        $this->put("/portal/establishment/packages/{$package->id}", $this->packageForm($package, ['inclusions' => ['Free helicopter']]))->assertSessionHasErrors('inclusions.0');
    }

    public function test_a_day_that_is_too_long_is_refused_by_name(): void
    {
        [$account, $package] = $this->operatorWithPackage([]);
        $this->actingAs($account, 'establishment');

        $this->put("/portal/establishment/packages/{$package->id}", $this->packageForm($package, ['itinerary' => "Fine day\n".str_repeat('t', 151)]))->assertSessionHasErrors('itinerary');
        $this->put("/portal/establishment/packages/{$package->id}", $this->packageForm($package, ['itinerary' => 'Fine day | '.str_repeat('d', 501)]))->assertSessionHasErrors('itinerary');
        $this->put("/portal/establishment/packages/{$package->id}", $this->packageForm($package, ['price_per_pax' => 999999999999]))->assertSessionHasErrors('price_per_pax');
        $this->assertSame(['Boat and lunch'], $package->itineraryDays()->pluck('title')->all());
    }

    public function test_a_line_break_in_a_saved_detail_does_not_become_another_day(): void
    {
        [, $package] = $this->operatorWithPackage([]);
        $package->itineraryDays()->first()->update(['description' => "Meet at 7.\nBring a towel."]);

        $this->assertSame([['title' => 'Boat and lunch', 'description' => 'Meet at 7. Bring a towel.']], ItineraryText::parse(ItineraryText::of($package->fresh())));
    }

    public function test_only_dot_can_lift_a_pause_dot_made(): void
    {
        [$account, $package] = $this->operatorWithPackage([]);

        $package->transitionTo(Package::STATUS_PAUSED, 'paused', 'admin', 'Ana Reyes');
        $this->actingAs($account, 'establishment')->get("/portal/establishment/packages/{$package->id}")->assertOk()->assertSee('DOT paused this package')->assertDontSee('Make it live again');
        $this->post("/portal/establishment/packages/{$package->id}/resume")->assertRedirect();
        $this->assertSame(Package::STATUS_PAUSED, $package->fresh()->status);

        $package->transitionTo(Package::STATUS_LIVE, 'resumed', 'admin', 'Ana Reyes');
        $package->transitionTo(Package::STATUS_PAUSED, 'paused', 'operator', 'Island Explorers');
        $this->post("/portal/establishment/packages/{$package->id}/resume")->assertRedirect();
        $this->assertSame(Package::STATUS_LIVE, $package->fresh()->status);
    }

    public function test_a_long_note_from_dot_still_reaches_the_operator(): void
    {
        $operator = $this->make(TourOperator::class, 'Island Explorers');
        $account = $this->partner('tour_operator', $operator);
        $package = $this->make(Package::class, str_repeat('Long name ', 14), ['tour_operator_id' => $operator->id, 'status' => Package::STATUS_IN_REVIEW, 'is_accredited' => false, 'submitted_at' => now()]);

        $this->actingAs($this->admin(), 'admin')->post(route('admin.package-approvals.decide', $package), ['decision' => 'changes', 'note' => str_repeat('n', 400)])->assertSessionHasNoErrors();
        $this->assertLessThanOrEqual(500, mb_strlen(Notification::where('user_id', $account->id)->firstOrFail()->message));
    }

    // ---------- access ----------

    public function test_a_partner_whose_access_is_removed_is_signed_out(): void
    {
        $stay = $this->make(Accommodation::class, 'Plain Inn');
        $account = $this->partner('accommodation', $stay);
        $this->actingAs($account, 'establishment')->get('/portal/establishment')->assertOk();

        $account->update(['status' => 'rejected']);
        $this->actingAs($account->fresh(), 'establishment')->get('/portal/establishment/listing')->assertRedirect(route('portal.login'));
        $this->assertGuest('establishment');
    }

    public function test_dot_can_remove_access_and_review_an_account_again(): void
    {
        $account = $this->partner('accommodation', $this->make(Accommodation::class, 'Plain Inn'));
        $this->actingAs($this->admin(), 'admin');

        $this->get('/portal/admin/establishments?status=approved')->assertOk()->assertSee('Remove access');
        $this->post("/portal/admin/establishments/{$account->id}/reject")->assertRedirect();
        $this->assertSame('rejected', $account->fresh()->status);

        $this->get('/portal/admin/establishments?status=rejected')->assertOk()->assertSee('Review again');
        $this->post("/portal/admin/establishments/{$account->id}/reconsider")->assertRedirect();
        $this->assertSame('pending', $account->fresh()->status);
        $this->post("/portal/admin/establishments/{$account->id}/reconsider")->assertStatus(422);
    }

    public function test_one_listing_has_one_partner(): void
    {
        $stay = $this->make(Accommodation::class, 'Plain Inn');
        $this->partner('accommodation', $stay);
        $second = $this->partner('accommodation', null, 'second@test.example.com', 'pending');

        $this->actingAs($this->admin(), 'admin')->post("/portal/admin/establishments/{$second->id}/match", ['matched_listing_id' => $stay->id])->assertRedirect();
        $this->assertNull($second->fresh()->matched_listing_id);
    }

    public function test_waiting_edits_do_not_follow_an_account_to_another_listing(): void
    {
        $account = $this->partner('accommodation', $this->make(Accommodation::class, 'Plain Inn'));
        $other = $this->make(Accommodation::class, 'Other Inn');
        app(ListingDraft::class)->stage($account, 'details', ['attributes' => ['description' => 'About Plain Inn']]);

        $this->actingAs($this->admin(), 'admin')->post("/portal/admin/establishments/{$account->id}/match", ['matched_listing_id' => $other->id])->assertRedirect();
        $this->assertSame(0, ListingSubmission::count());
        $this->assertSame($other->id, (int) $account->fresh()->matched_listing_id);
    }

    public function test_letter_case_does_not_matter_when_signing_in(): void
    {
        $this->partner('accommodation', $this->make(Accommodation::class, 'Plain Inn'), 'Owner@Test.example.com');

        $this->post('/portal/login', ['identifier' => ' owner@test.example.com ', 'password' => 'right-password'])->assertRedirect(route('establishment.overview'));
        $this->assertAuthenticated('establishment');
    }

    public function test_a_rejected_partner_reads_a_clear_message(): void
    {
        $this->partner('accommodation', null, 'no@test.example.com', 'rejected');

        $this->post('/portal/login', ['identifier' => 'no@test.example.com', 'password' => 'right-password'])
            ->assertSessionHasErrors(['identifier' => 'This establishment account was not approved, so it cannot sign in. Contact DOT Region XI if you think this is a mistake.']);
    }

    // ---------- photos ----------

    private function photo($listing, int $order, array $more = []): ListingPhoto
    {
        return ListingPhoto::create($more + ['listing_kind' => 'accommodation', 'listing_id' => $listing->id, 'path' => "listings/p{$order}.jpg", 'category' => 'General', 'sort_order' => $order, 'is_primary' => false]);
    }

    public function test_photos_with_the_same_number_can_still_be_moved(): void
    {
        $stay = $this->make(Accommodation::class, 'Plain Inn');
        $this->actingAs($this->partner('accommodation', $stay), 'establishment');
        [$a, $b, $c] = [$this->photo($stay, 0), $this->photo($stay, 0, ['path' => 'b.jpg']), $this->photo($stay, 1, ['review_status' => 'draft'])];
        $order = fn () => $stay->photosWithDrafts()->pluck('id')->all();

        $last = $order()[1];
        $this->post("/portal/establishment/photos/{$last}/up")->assertRedirect();
        $this->assertSame($last, $order()[0]);

        $this->post("/portal/establishment/photos/{$c->id}/up")->assertRedirect();
        $this->assertSame($c->id, $order()[1]);
    }

    public function test_a_photo_waiting_for_dot_cannot_become_the_cover(): void
    {
        $stay = $this->make(Accommodation::class, 'Plain Inn');
        $live = $this->photo($stay, 0, ['is_primary' => true]);
        $waiting = $this->photo($stay, 1, ['review_status' => 'draft']);

        $this->actingAs($this->partner('accommodation', $stay), 'establishment')->post("/portal/establishment/photos/{$waiting->id}/primary")->assertSessionHasErrors('photo');
        $this->assertTrue($live->fresh()->is_primary);
    }

    public function test_two_uploads_before_approval_leave_one_cover(): void
    {
        Storage::fake('public');
        $stay = $this->make(Accommodation::class, 'Plain Inn');
        $account = $this->partner('accommodation', $stay);
        foreach (['one.jpg', 'two.jpg'] as $name) {
            $this->actingAs($account, 'establishment')->post('/portal/establishment/photos', ['photos' => [UploadedFile::fake()->image($name)], 'category' => 'General', 'own' => 1])->assertSessionHasNoErrors();
        }

        $drafts = app(ListingDraft::class);
        $drafts->submit($account);
        $drafts->approve(ListingSubmission::firstOrFail(), 'Ana Reyes');
        $this->assertSame(1, ListingPhoto::where('listing_id', $stay->id)->where('is_primary', true)->count());
        $this->assertSame(2, ListingPhoto::where('listing_id', $stay->id)->count());
    }

    public function test_removing_a_photo_keeps_a_file_another_listing_shows(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('shared.jpg', 'x');
        $stay = $this->make(Accommodation::class, 'Plain Inn');
        $mine = $this->photo($stay, 0, ['path' => 'shared.jpg']);
        $theirs = $this->photo($this->make(Accommodation::class, 'Other Inn'), 0, ['path' => 'shared.jpg']);
        $this->actingAs($this->partner('accommodation', $stay), 'establishment');

        $this->delete("/portal/establishment/photos/{$mine->id}")->assertRedirect();
        Storage::disk('public')->assertExists('shared.jpg');
        $theirs->deleteWithFile();
        Storage::disk('public')->assertMissing('shared.jpg');
    }

    public function test_taking_down_the_only_waiting_item_leaves_nothing_for_dot_to_review(): void
    {
        $stay = $this->make(Accommodation::class, 'Plain Inn');
        $account = $this->partner('accommodation', $stay);
        $this->actingAs($account, 'establishment')->post('/portal/establishment/promotions', ['title' => 'Weekday rate'])->assertSessionHasNoErrors();
        app(ListingDraft::class)->submit($account);
        $id = \App\Models\Promotion::withoutGlobalScopes()->value('id');

        $this->delete("/portal/establishment/promotions/{$id}")->assertRedirect();
        $this->assertSame(0, ListingSubmission::count());
    }

    public function test_an_address_with_words_where_a_number_belongs_is_not_found(): void
    {
        $this->actingAs($this->partner('accommodation', $this->make(Accommodation::class, 'Plain Inn')), 'establishment');
        $this->get('/portal/establishment/photos/abc/credit')->assertNotFound();
        $this->get('/portal/establishment/reviews/abc/reply')->assertNotFound();
    }

    public function test_a_mistyped_address_shows_the_sites_own_page(): void
    {
        $this->get('/no-such-page')->assertNotFound()->assertSee('ExploreDVO')->assertDontSee('An Error Occurred');
        $this->get('/portal/establishment/no-such-page')->assertNotFound()->assertSee('ExploreDVO');
    }

    public function test_a_strange_filter_in_the_address_never_breaks_a_page(): void
    {
        $this->actingAs($this->admin(), 'admin');

        foreach (['exit-surveys?from=abc&to=2026-13-45', 'exit-surveys?from[]=2', 'search?q[]=x', 'data-completeness?type[]=x',
            'feedback-analysis?establishment[]=1', 'events?show[]=x', 'listing-approvals?tab[]=x&type[]=x&q[]=x', 'package-approvals?tab[]=x&q[]=x'] as $page) {
            $this->assertLessThan(400, $this->get('/portal/admin/'.$page)->getStatusCode(), $page);
        }

        $this->actingAs($this->partner('accommodation', $this->make(Accommodation::class, 'Plain Inn')), 'establishment');
        $this->get('/portal/establishment/notifications?filter[]=x')->assertOk();
    }

    public function test_an_unknown_region_is_refused_not_an_error_page(): void
    {
        $this->actingAs($this->admin(), 'admin');

        foreach (['abc', '999999999999999', ['a' => 'b']] as $region) {
            $this->postJson('/portal/admin/listings/restaurants', ['name' => 'Corner Grill', 'location' => 'Davao City', 'region_id' => $region])
                ->assertUnprocessable()->assertJsonValidationErrors('region_id');
        }
    }
}
