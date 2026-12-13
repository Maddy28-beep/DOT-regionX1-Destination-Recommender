<?php

namespace App\Console\Commands;

use App\Models\Accommodation;
use App\Models\AdminUser;
use App\Models\Destination;
use App\Models\EstablishmentAccount;
use App\Models\ListingSubmission;
use App\Models\Notification;
use App\Models\Package;
use App\Models\Restaurant;
use App\Models\SouvenirCenter;
use App\Models\SupportRequest;
use App\Models\TourOperator;
use App\Models\User;
use App\Services\Listings\ListingDraft;
use App\Support\SampleData;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Accounts to try both portals with: one DOT administrator and one partner for each kind of listing, plus one waiting item for each
 * approval queue, so no page is empty in a demonstration.
 *
 *   php artisan demo:portal-accounts                    # look only
 *   php artisan demo:portal-accounts --apply            # create them; one new password for all is shown once
 *   php artisan demo:portal-accounts --apply --new-password   # lost the password: give all of them a new one
 *   php artisan demo:portal-accounts --undo --apply     # take everything back
 *
 * Safe by design: a partner is only ever linked to a listing that is SAMPLE data and has no partner yet; the e-mail addresses end in
 * a domain that cannot exist (.test); no password is written in the code or the log; and no review, rating, check-in or survey is
 * made up, because those change what travelers are shown and what the reports count.
 */
class DemoPortalAccounts extends Command
{
    protected $signature = 'demo:portal-accounts
        {--new-password : give the accounts that already exist a new password too}
        {--password-env= : the NAME of an environment variable that holds the password (never the password itself)}
        {--undo : remove the accounts and the waiting items}
        {--apply : write the changes (default is a report only)}';

    protected $description = 'Create the demonstration administrator and partner accounts (dry run by default)';

    public const DOMAIN = '@demo.exploredvo.test';

    public const ADMIN = 'dot-admin'.self::DOMAIN;

    /** The package and the registration that wait for DOT. */
    private const PACKAGE_SLUG = 'demo-talikud-island-day-tour';

    private const WAITING = 'waiting'.self::DOMAIN;

    /** e-mail name => [listing kind, model, slug of a sample listing] */
    private const PARTNERS = [
        'stay' => ['accommodation', Accommodation::class, 'paradise-island-park-beach-resort'],
        'restaurant' => ['restaurant', Restaurant::class, 'marina-tuna-restaurant'],
        'attraction' => ['destination', Destination::class, 'eden-nature-park'],
        'souvenirs' => ['souvenir_center', SouvenirCenter::class, 'sample-central-pasalubong-centre-sample'],
        'tours' => ['tour_operator', TourOperator::class, 'davao-island-explorers'],
    ];

    public function handle(SampleData $sampleData, ListingDraft $drafts): int
    {
        if ($this->option('undo')) {
            return $this->undo($drafts);
        }

        $shown = null;
        if ($this->option('password-env')) {
            $password = (string) (getenv((string) $this->option('password-env')) ?: '');
            if (mb_strlen($password) < 12) {
                $this->error('That environment variable is empty or shorter than 12 characters. Nothing changed.');

                return self::FAILURE;
            }
        } else {
            $password = $shown = Str::password(16, symbols: false);
        }

        $rows = [];
        $used = false;
        DB::beginTransaction();
        try {
            $admin = AdminUser::where('email', self::ADMIN)->first();
            $rows[] = ['DOT administrator', self::ADMIN, '(whole console)', $this->account($admin, $password, $used, fn () => AdminUser::create([
                'email' => self::ADMIN, 'password_hash' => Hash::make($password), 'full_name' => 'Demo Administrator', 'role' => 'admin',
            ]))];

            foreach (self::PARTNERS as $name => [$kind, $class, $slug]) {
                $email = $name.self::DOMAIN;
                $listing = $class::where('slug', $slug)->first();
                $account = EstablishmentAccount::where('email', $email)->first();

                if (! $listing || $sampleData->status($listing) !== SampleData::SAMPLE) {
                    $rows[] = [$kind, $email, $slug, $listing ? 'skipped: that listing is real DOT data' : 'skipped: not in this database'];

                    continue;
                }
                if (! $account && EstablishmentAccount::where('listing_kind', $kind)->where('matched_listing_id', $listing->id)->exists()) {
                    $rows[] = [$kind, $email, $listing->name, 'skipped: it already has a partner'];

                    continue;
                }

                $rows[] = [$kind, $email, $listing->name, $this->account($account, $password, $used, fn () => EstablishmentAccount::create([
                    'business_name' => mb_substr(SampleData::displayName($listing->name), 0, 150), 'listing_kind' => $kind, 'matched_listing_id' => $listing->id,
                    'portal_key' => (string) Str::uuid(), 'email' => $email, 'password_hash' => Hash::make($password),
                    'contact_person' => 'Demo contact', 'contact_number' => '0900 000 0000', 'status' => 'approved', 'submitted_at' => now(), 'reviewed_at' => now(),
                    'review_note' => 'Demonstration account (demo:portal-accounts).',
                ]))];
            }

            foreach ($this->waitingItems($drafts) as $row) {
                $rows[] = $row;
            }

            $this->option('apply') ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        if (! $this->option('apply')) {
            $rows = array_map(fn (array $row) => [$row[0], $row[1], $row[2], ['created' => 'would be created', 'new password' => 'would get a new password'][$row[3]] ?? $row[3]], $rows);
        }
        $this->table(['what', 'sign-in e-mail', 'linked to', 'result'], $rows);

        if (! $this->option('apply')) {
            $this->info('Dry run: nothing was written. Add --apply to create them.');

            return self::SUCCESS;
        }
        if ($used && $shown !== null) {
            $this->warn("Password for the accounts marked \"created\" or \"new password\" (shown only now, copy it): {$shown}");
        }
        $this->info('Everyone signs in at '.route('portal.login').'.');

        return self::SUCCESS;
    }

    private function account(?User $existing, string $password, bool &$used, callable $create): string
    {
        if (! $existing) {
            $create();
            $used = true;

            return 'created';
        }
        if ($this->option('new-password')) {
            $existing->update(['password_hash' => Hash::make($password)]);
            $used = true;

            return 'new password';
        }

        return 'already there';
    }

    /** One item for each queue an administrator works through. Hidden from travelers until it is approved. */
    private function waitingItems(ListingDraft $drafts): array
    {
        $rows = [];

        if (! EstablishmentAccount::where('email', self::WAITING)->exists()) {
            EstablishmentAccount::create([
                'business_name' => 'Samal Breeze Homestay', 'listing_kind' => 'accommodation', 'portal_key' => (string) Str::uuid(), 'email' => self::WAITING,
                'password_hash' => Hash::make(Str::random(40)), 'contact_person' => 'Demo contact', 'contact_number' => '0900 000 0000', 'status' => 'pending', 'submitted_at' => now()->subDays(2),
            ]);
            $rows[] = ['registration to approve', self::WAITING, 'Samal Breeze Homestay', 'created'];
        }

        $restaurant = EstablishmentAccount::where('email', 'restaurant'.self::DOMAIN)->first();
        if ($restaurant && ! ListingSubmission::where('establishment_account_id', $restaurant->id)->exists()) {
            $listing = $restaurant->matchedListing;
            $drafts->stage($restaurant, 'details', ['attributes' => [
                'description' => 'Grilled tuna, seafood and Davao favorites for families and groups, with a quiet corner for small celebrations.',
                'price_tier' => $listing->price_tier, 'website_url' => $listing->website_url, 'facebook_url' => $listing->facebook_url,
                'instagram_url' => $listing->instagram_url, 'tiktok_url' => $listing->tiktok_url,
            ]]);
            $drafts->submit($restaurant);
            $rows[] = ['listing change to review', '', $listing->name, 'created'];
        }

        $tours = EstablishmentAccount::where('email', 'tours'.self::DOMAIN)->first();
        $operator = $tours?->matchedListing;
        if ($operator && ! Package::where('slug', self::PACKAGE_SLUG)->exists()) {
            $package = Package::create([
                'slug' => self::PACKAGE_SLUG, 'name' => 'Talikud Island Day Tour', 'tour_operator_id' => $operator->id, 'provider_name' => $operator->name,
                'region_id' => $operator->region_id, 'location' => $operator->location, 'status' => Package::STATUS_DRAFT, 'is_accredited' => false,
                'description' => 'A relaxed day on Talikud Island with a boat ride, swimming, snorkeling and a simple beach lunch, back in Davao City before dark.',
                'price_per_pax' => 1800, 'price_tier' => 'Mid-range', 'difficulty' => 'easy', 'meeting_point' => 'Santa Ana Wharf, Davao City',
                'duration_days' => 1, 'duration_label' => '1 day', 'group_min' => 2, 'group_max' => 15,
            ]);
            $package->replaceDays([['title' => 'Boat ride, snorkeling and beach lunch', 'description' => 'Morning boat to Talikud Island, two swimming stops, lunch on the beach and the afternoon boat back.']]);
            foreach (['Boat or van', 'Meals', 'Equipment'] as $item) {
                $package->inclusions()->create(['item' => $item]);
            }
            $package->transitionTo(Package::STATUS_IN_REVIEW, 'submitted', 'operator', $tours->business_name);
            $rows[] = ['package to review', '', $package->name, 'created'];
        }

        if (! SupportRequest::where('email', self::WAITING)->exists()) {
            SupportRequest::create([
                'name' => 'Demo contact', 'email' => self::WAITING, 'business_name' => 'Samal Breeze Homestay', 'topic' => 'account_status',
                'message' => 'Good day. We registered two days ago and would like to know when our account will be approved.', 'status' => 'open',
            ]);
            $rows[] = ['help request to answer', self::WAITING, 'Samal Breeze Homestay', 'created'];
        }

        return $rows;
    }

    private function undo(ListingDraft $drafts): int
    {
        $partners = EstablishmentAccount::where('email', 'like', '%'.self::DOMAIN)->get();
        $admin = AdminUser::where('email', self::ADMIN)->first();
        $package = Package::where('slug', self::PACKAGE_SLUG)->first();
        $help = SupportRequest::where('email', 'like', '%'.self::DOMAIN);

        $this->table(['what', 'how many'], [
            ['partner accounts', $partners->count()], ['administrator account', $admin ? 1 : 0], ['package', $package ? 1 : 0], ['help requests', $help->count()],
        ]);
        if (! $this->option('apply')) {
            $this->info('Dry run: nothing was removed. Add --apply to remove them.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($drafts, $partners, $admin, $package, $help) {
            foreach ($partners as $partner) {
                // Photos and offers that were only waiting go with their submission; what DOT approved stays on the listing.
                ListingSubmission::where('establishment_account_id', $partner->id)->get()->each(fn (ListingSubmission $s) => $drafts->remove($s));
                Notification::where('user_type', 'establishment')->where('user_id', $partner->id)->delete();
                User::whereKey($partner->id)->delete();
            }
            $package?->delete();
            $help->delete();
            if ($admin) {
                // The audit log must keep naming who did what, so an administrator who did something is locked, not deleted.
                $admin->auditLogs()->exists() || $admin->verifiedAccreditations()->exists()
                    ? $admin->update(['password_hash' => Hash::make(Str::random(60))])
                    : User::whereKey($admin->id)->delete();
            }
        });
        $this->info('Removed. An administrator account that appears in the audit log is locked instead of deleted.');

        return self::SUCCESS;
    }
}
