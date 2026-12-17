<?php

namespace Tests\Feature;

use App\Console\Commands\DemoHotelDining;
use App\Console\Commands\DemoTownStays;
use App\Models\Accommodation;
use App\Models\AccreditationRecord;
use App\Models\Destination;
use App\Models\Region;
use App\Models\Restaurant;
use App\Support\Geo\RoadDistances;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TownStaysTest extends TestCase
{
    use RefreshDatabase;

    private const AREAS = ['Davao City', 'Davao del Norte', 'Davao del Sur', 'Davao de Oro', 'Davao Occidental', 'Davao Oriental', 'Island Garden City of Samal'];

    private function read(string $file, string $key): array
    {
        return json_decode((string) file_get_contents(base_path($file)), true)[$key];
    }

    public function test_the_sample_stays_are_labelled_priced_in_their_band_and_have_food_close_by(): void
    {
        $stays = $this->read(DemoTownStays::FILE, 'stays');
        $food = array_merge($this->read(DemoHotelDining::TOWN_FILE, 'restaurants'), $this->read(DemoHotelDining::FILE, 'restaurants'));
        $this->assertGreaterThan(150, count($stays));
        $this->assertCount(count($stays), array_unique(array_column($stays, 'slug')));
        $bands = ['Budget-Friendly' => [0, 2500], 'Mid-range' => [2500, 7000], 'Premium' => [7000, 99999]];
        $withFood = 0;
        foreach ($stays as $s) {
            $this->assertStringEndsWith(' [SAMPLE]', $s['name']);
            $this->assertStringContainsString('fictional place to stay, not a real establishment', $s['description']);
            $this->assertContains($s['region'], self::AREAS, $s['name']);
            [$from, $to] = $bands[$s['price_tier']];
            $this->assertTrue($s['price_per_night'] >= $from && $s['price_per_night'] < $to, $s['name']);
            $withFood += (int) collect($food)->contains(fn ($r) => RoadDistances::km($s['latitude'], $s['longitude'], $r['latitude'], $r['longitude']) < 5);
        }
        $this->assertGreaterThan(0.7 * count($stays), $withFood);   // the rest have restaurants that were already in the system
    }

    public function test_the_commands_add_and_remove_exactly_their_own_records(): void
    {
        foreach (self::AREAS as $name) {
            Region::firstOrCreate(['name' => $name]);
        }
        $mine = Accommodation::create(['name' => 'Real Inn', 'slug' => 'real-inn', 'location' => 'Davao City', 'region_id' => Region::value('id'), 'type' => 'Hotel',
            'is_accredited' => true, 'price_tier' => 'Mid-range', 'price_per_night' => 3000]);
        $count = count($this->read(DemoTownStays::FILE, 'stays'));

        $this->artisan('demo:town-stays')->assertSuccessful();
        $this->assertSame(1, Accommodation::count());
        $this->artisan('demo:town-stays', ['--apply' => true])->assertSuccessful();
        $this->artisan('demo:town-stays', ['--apply' => true])->assertSuccessful();
        $this->assertSame($count + 1, Accommodation::count());
        $this->assertSame($count, AccreditationRecord::where('listing_kind', 'accommodation')->where('is_placeholder', true)->count());

        $food = count($this->read(DemoHotelDining::TOWN_FILE, 'restaurants'));
        $this->artisan('demo:hotel-dining', ['--towns' => true, '--apply' => true])->assertSuccessful();
        $this->assertSame($food, Restaurant::withoutGlobalScopes()->count());
        $this->artisan('demo:hotel-dining', ['--towns' => true, '--undo' => true, '--apply' => true])->assertSuccessful();
        $this->assertSame(0, Restaurant::withoutGlobalScopes()->count());

        $this->artisan('demo:town-stays', ['--undo' => true, '--apply' => true])->assertSuccessful();
        $this->assertSame([$mine->id], Accommodation::pluck('id')->all());
        $this->assertSame(0, AccreditationRecord::count());
    }

    public function test_the_pin_corrections_move_a_listing_once_and_can_be_undone(): void
    {
        $file = 'database/data/listing-location-corrections-2026-12-17.json';
        $u = collect($this->read($file, 'updates'))->firstWhere('slug', 'cape-san-agustin-lighthouse')
            ?? collect($this->read($file, 'updates'))->firstWhere('kind', 'destination');
        $region = Region::firstOrCreate(['name' => 'Davao Oriental']);
        $d = Destination::create(['name' => $u['name'], 'slug' => $u['slug'], 'location' => $u['before']['location'], 'region_id' => $region->id, 'type' => 'Nature & Leisure',
            'description' => 'x', 'latitude' => $u['before']['latitude'], 'longitude' => $u['before']['longitude'], 'is_accredited' => true]);

        $this->artisan('listings:correct-locations', ['--file' => $file])->assertSuccessful();
        $this->assertEqualsWithDelta($u['before']['latitude'], (float) $d->fresh()->latitude, 0.00001);
        $this->artisan('listings:correct-locations', ['--file' => $file, '--apply' => true])->assertSuccessful();
        $this->assertEqualsWithDelta($u['after']['latitude'], (float) $d->fresh()->latitude, 0.00001);
        $this->artisan('listings:correct-locations', ['--file' => $file, '--undo' => true, '--apply' => true])->assertSuccessful();
        $this->assertEqualsWithDelta($u['before']['latitude'], (float) $d->fresh()->latitude, 0.00001);
    }
}
