<?php

namespace Tests\Feature;

use App\Console\Commands\ImportRestaurantsOutsideDavao;
use App\Models\AccreditationRecord;
use App\Models\Region;
use App\Models\Restaurant;
use App\Support\OpeningHours;
use App\Support\SampleData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RestaurantsOutsideDavaoImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['Davao City', 'Island Garden City of Samal', 'Davao del Norte', 'Davao de Oro', 'Davao Occidental', 'Davao Oriental', 'Davao del Sur'] as $name) {
            Region::firstOrCreate(['name' => $name]);
        }
    }

    private function entries(): array
    {
        return json_decode(file_get_contents(base_path(ImportRestaurantsOutsideDavao::FILE)), true)['restaurants'];
    }

    public function test_it_adds_the_places_once_without_claiming_accreditation_and_undo_only_archives_them(): void
    {
        $other = Restaurant::create(['slug' => 'other', 'name' => 'Other', 'location' => 'Digos City', 'is_accredited' => true]);

        $this->artisan('restaurants:import-outside-davao')->expectsOutputToContain('29 to add')->assertSuccessful();
        $this->assertSame(1, Restaurant::count());

        $this->artisan('restaurants:import-outside-davao', ['--apply' => true])->assertSuccessful();
        $this->artisan('restaurants:import-outside-davao', ['--apply' => true])->expectsOutputToContain('0 to add, 0 to restore')->assertSuccessful();
        $this->assertSame(30, Restaurant::publiclyVisible()->count());
        $this->assertSame(0, AccreditationRecord::count());
        $added = Restaurant::where('slug', 'nanay-soting-resto-santa-cruz')->firstOrFail();
        $this->assertSame(SampleData::UNVERIFIED, app(SampleData::class)->status($added));
        $this->get(route('restaurants.show', $added))->assertOk()->assertSee('Nanay Soting Resto');

        $this->artisan('restaurants:import-outside-davao', ['--undo' => true, '--apply' => true])->expectsOutputToContain('29 to archive')->assertSuccessful();
        $this->assertSame([$other->id], Restaurant::publiclyVisible()->pluck('id')->all());
        $this->artisan('restaurants:import-outside-davao', ['--apply' => true])->expectsOutputToContain('0 to add, 29 to restore')->assertSuccessful();
        $this->assertSame(30, Restaurant::publiclyVisible()->count());
    }

    public function test_a_place_already_listed_is_left_alone(): void
    {
        $entry = $this->entries()[0];
        Restaurant::create(['slug' => 'mine', 'name' => mb_strtoupper($entry['name']), 'location' => 'Digos City', 'latitude' => $entry['latitude'], 'longitude' => $entry['longitude']]);

        $this->artisan('restaurants:import-outside-davao', ['--apply' => true])->expectsOutputToContain('28 to add')->assertSuccessful();
        $this->assertNull(Restaurant::where('slug', 'mine')->value('opening_hours'));
    }

    public function test_every_entry_has_a_source_and_hours_are_readable_or_absent(): void
    {
        foreach ($this->entries() as $entry) {
            $this->assertStringStartsWith('https://www.openstreetmap.org/', $entry['source_url']);
            $this->assertSame($entry['source_hours'] === null, $entry['opening_hours'] === null, $entry['name']);
            if ($entry['opening_hours'] !== null) {
                $this->assertNotNull(OpeningHours::windowsOn($entry['opening_hours'], now()->next('Monday')), $entry['name']);
            }
        }
    }
}
