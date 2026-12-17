<?php

namespace Tests\Feature;

use App\Models\Destination;
use App\Services\Recommendation\RestaurantMealGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CorrectListingLocationsTest extends TestCase
{
    use RefreshDatabase;

    private const FILE = 'database/data/listing-location-corrections-2026-12-13.json';

    private function entry(string $slug): array
    {
        return collect(json_decode(file_get_contents(base_path(self::FILE)), true)['updates'])->firstWhere('slug', $slug);
    }

    private function place(array $entry, array $attributes = []): Destination
    {
        return Destination::create($attributes + $entry['before'] + ['slug' => $entry['slug'], 'name' => $entry['name'], 'type' => 'Beach & Leisure', 'is_accredited' => true]);
    }

    public function test_it_moves_a_place_only_with_apply_and_undo_puts_it_back(): void
    {
        $e = $this->entry('sample-western-white-beach-sample');
        $d = $this->place($e);

        $this->artisan('listings:correct-locations')->assertSuccessful();
        $this->assertEqualsWithDelta($e['before']['latitude'], (float) $d->fresh()->latitude, 0.00001, 'a dry run writes nothing');

        $this->artisan('listings:correct-locations', ['--apply' => true])->assertSuccessful();
        $this->assertEqualsWithDelta($e['after']['latitude'], (float) $d->fresh()->latitude, 0.00001);
        $this->assertSame($e['after']['location'], $d->fresh()->location);

        $this->artisan('listings:correct-locations', ['--undo' => true, '--apply' => true])->assertSuccessful();
        $this->assertEqualsWithDelta($e['before']['latitude'], (float) $d->fresh()->latitude, 0.00001);
        $this->assertSame($e['before']['location'], $d->fresh()->location);
    }

    public function test_a_place_someone_already_corrected_is_left_alone(): void
    {
        $d = $this->place($this->entry('sample-western-white-beach-sample'), ['latitude' => 6.6, 'longitude' => 125.4]);
        $this->artisan('listings:correct-locations', ['--apply' => true])->assertSuccessful();
        $this->assertEqualsWithDelta(6.6, (float) $d->fresh()->latitude, 0.00001);
    }

    public function test_an_island_reached_only_by_boat_leaves_the_automatic_itineraries(): void
    {
        $d = $this->place($this->entry('kopiat-island-sample'));
        $this->artisan('listings:correct-locations', ['--apply' => true])->assertSuccessful();
        $this->assertSame('excluded', $d->fresh()->itinerary_role);
        $this->artisan('listings:correct-locations', ['--undo' => true, '--apply' => true])->assertSuccessful();
        $this->assertSame('sightseeing', $d->fresh()->itinerary_role);
    }

    public function test_a_fictional_stays_rate_and_rooms_follow_its_price_label(): void
    {
        $stay = \App\Models\Accommodation::create(['slug' => 'sample-bay-city-hotel-east-sample', 'name' => 'Sample Bay City Hotel East [SAMPLE]', 'location' => 'Mati City',
            'type' => 'Hotel', 'is_accredited' => true, 'price_tier' => 'Mid-range', 'price_per_night' => 1700]);
        $this->assertFalse(\App\Support\StayBudget::inBand($stay, 'Mid-range'));

        $this->artisan('listings:correct-locations', ['--apply' => true])->assertSuccessful();
        $this->assertSame('Budget-Friendly', $stay->fresh()->price_tier);
        $this->assertTrue(\App\Support\StayBudget::inBand($stay->fresh(), 'Budget-Friendly'));

        $this->artisan('listings:correct-locations', ['--undo' => true, '--apply' => true])->assertSuccessful();
        $this->assertSame(['Mid-range', 1700.0], [$stay->fresh()->price_tier, (float) $stay->fresh()->price_per_night]);
    }

    public function test_a_partner_managed_place_moves_only_when_that_is_asked_for(): void
    {
        $file = 'database/data/listing-location-corrections-partner-managed-2026-12-17.json';
        $updates = json_decode(file_get_contents(base_path($file)), true)['updates'];
        $this->assertCount(3, $updates);
        $e = collect($updates)->firstWhere('kind', 'destination');
        $d = $this->place($e);
        \App\Models\EstablishmentAccount::create(['business_name' => $e['name'], 'listing_kind' => 'destination', 'matched_listing_id' => $d->id,
            'portal_key' => (string) \Illuminate\Support\Str::uuid(), 'email' => 'partner@test.example.com', 'password_hash' => 'x',
            'contact_person' => 'P', 'contact_number' => '09170000000', 'status' => 'approved', 'submitted_at' => now()]);

        $this->artisan('listings:correct-locations', ['--file' => $file, '--apply' => true])->assertSuccessful();
        $this->assertEqualsWithDelta($e['before']['latitude'], (float) $d->fresh()->latitude, 0.00001);

        $this->artisan('listings:correct-locations', ['--file' => $file, '--apply' => true, '--include-managed' => true])->assertSuccessful();
        $this->assertEqualsWithDelta($e['after']['latitude'], (float) $d->fresh()->latitude, 0.00001);

        $this->artisan('listings:correct-locations', ['--file' => $file, '--undo' => true, '--apply' => true, '--include-managed' => true])->assertSuccessful();
        $this->assertEqualsWithDelta($e['before']['latitude'], (float) $d->fresh()->latitude, 0.00001);
    }

    public function test_the_second_pass_gives_every_place_its_own_spot_with_a_known_road(): void
    {
        $updates = json_decode(file_get_contents(base_path('database/data/listing-location-corrections-second-pass-2026-12-17.json')), true)['updates'];
        $this->assertCount(32, $updates);
        $spots = [];
        foreach ($updates as $u) {
            ['latitude' => $lat, 'longitude' => $lng] = $u['after'];
            $spots[] = "$lat,$lng";
            $this->assertSame($u['before']['location'], $u['after']['location'], 'an address is not invented');
            $this->assertNotNull(\App\Support\Geo\RoadDistances::km(7.0731, 125.6128, $lat, $lng), $u['name']);
        }
        $this->assertSame($spots, array_values(array_unique($spots)));

        $e = collect($updates)->firstWhere('slug', 'kepiya-falls');
        $d = $this->place($e);
        $migration = require database_path('migrations/2026_12_21_120000_give_approximate_listings_better_positions.php');
        $migration->up();
        $this->assertEqualsWithDelta($e['after']['latitude'], (float) $d->fresh()->latitude, 0.00001);
        $migration->down();
        $this->assertEqualsWithDelta($e['before']['latitude'], (float) $d->fresh()->latitude, 0.00001);
    }

    public function test_the_meal_note_says_its_hour_includes_the_travel(): void
    {
        $this->assertSame('This time includes up to 15 min of travel each way, with at least 30 min to eat. ', RestaurantMealGuard::travelNote(30));
        $this->assertSame('No extra travel. ', RestaurantMealGuard::travelNote(0));
    }
}
