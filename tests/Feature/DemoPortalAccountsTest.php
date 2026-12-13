<?php

namespace Tests\Feature;

use App\Models\AccreditationRecord;
use App\Models\AdminUser;
use App\Models\EstablishmentAccount;
use App\Models\ListingSubmission;
use App\Models\Package;
use App\Models\Region;
use App\Models\Restaurant;
use App\Models\Review;
use App\Models\SupportRequest;
use App\Models\TourOperator;
use App\Support\SampleData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** demo:portal-accounts: accounts to try the two portals with, only ever on sample listings, and fully reversible. */
class DemoPortalAccountsTest extends TestCase
{
    use RefreshDatabase;

    private function listing(string $class, string $kind, string $slug, bool $sample = true)
    {
        $listing = $class::create(['slug' => $slug, 'name' => ucwords(str_replace('-', ' ', $slug)), 'location' => 'Davao City', 'region_id' => Region::firstOrCreate(['name' => 'Davao City'])->id, 'description' => 'Old words.', 'is_accredited' => true, 'rating' => 0, 'review_count' => 0]);
        AccreditationRecord::create(['listing_kind' => $kind, 'listing_id' => $listing->id, 'accreditation_number' => 'T-'.$slug, 'status' => 'Active', 'issue_date' => now()->subYear(), 'expiration_date' => now()->addYear(), 'is_placeholder' => $sample]);
        app(SampleData::class)->flush();

        return $listing;
    }

    private function seedListings(): void
    {
        $this->listing(Restaurant::class, 'restaurant', 'marina-tuna-restaurant');
        $this->listing(TourOperator::class, 'tour_operator', 'davao-island-explorers');
    }

    public function test_it_only_reports_unless_told_to_apply(): void
    {
        $this->seedListings();
        $this->artisan('demo:portal-accounts')->expectsOutputToContain('Dry run')->assertSuccessful();
        $this->assertSame(0, AdminUser::count() + EstablishmentAccount::count() + Package::count() + SupportRequest::count() + ListingSubmission::count());
    }

    public function test_it_makes_accounts_that_can_sign_in_and_one_item_per_queue(): void
    {
        $this->seedListings();
        Artisan::call('demo:portal-accounts', ['--apply' => true]);
        preg_match('/copy it\): (\S+)/', Artisan::output(), $m);

        $this->assertSame(1, AdminUser::count());
        $this->assertSame(2, EstablishmentAccount::where('status', 'approved')->count());
        $this->assertSame(1, EstablishmentAccount::where('status', 'pending')->count());
        $this->assertSame(1, ListingSubmission::where('status', 'pending')->count());
        $this->assertSame('in_review', Package::firstOrFail()->status);
        $this->assertSame(0, Review::count());
        $this->assertSame('Old words.', Restaurant::firstOrFail()->description);

        $this->post('/portal/login', ['identifier' => 'tours@demo.exploredvo.test', 'password' => $m[1]])->assertRedirect(route('establishment.overview'));
        $this->get('/portal/establishment/packages')->assertOk()->assertSee('Talikud Island Day Tour');
    }

    public function test_running_it_again_changes_nothing_and_a_real_listing_is_never_used(): void
    {
        $this->listing(Restaurant::class, 'restaurant', 'marina-tuna-restaurant', sample: false);
        $this->listing(TourOperator::class, 'tour_operator', 'davao-island-explorers');
        Artisan::call('demo:portal-accounts', ['--apply' => true]);
        $hash = AdminUser::firstOrFail()->password_hash;
        Artisan::call('demo:portal-accounts', ['--apply' => true]);

        $this->assertFalse(EstablishmentAccount::where('listing_kind', 'restaurant')->exists());
        $this->assertSame($hash, AdminUser::firstOrFail()->password_hash);
        $this->assertSame(2, EstablishmentAccount::count());

        Artisan::call('demo:portal-accounts', ['--apply' => true, '--new-password' => true]);
        $this->assertNotSame($hash, AdminUser::firstOrFail()->password_hash);
    }

    public function test_undo_takes_everything_back(): void
    {
        $this->seedListings();
        $real = AdminUser::create(['email' => 'real@test.example.com', 'password_hash' => Hash::make('x'), 'full_name' => 'Ana Reyes', 'role' => 'super_admin']);
        Artisan::call('demo:portal-accounts', ['--apply' => true]);
        Artisan::call('demo:portal-accounts', ['--undo' => true, '--apply' => true]);

        $this->assertSame([$real->id], AdminUser::pluck('id')->all());
        $this->assertSame(0, EstablishmentAccount::count() + Package::count() + SupportRequest::count() + ListingSubmission::count());
        $this->assertSame(1, Restaurant::count());
    }
}
