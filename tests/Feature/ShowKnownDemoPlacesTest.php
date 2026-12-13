<?php

namespace Tests\Feature;

use App\Console\Commands\ShowKnownDemoPlaces;
use App\Models\Destination;
use App\Support\SampleData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShowKnownDemoPlacesTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_known_place_becomes_public_without_the_dot_badge_and_can_be_hidden_again(): void
    {
        $c = ShowKnownDemoPlaces::CHANGES['osmena-park'];
        $park = Destination::create(['slug' => 'osmena-park', 'name' => 'Osmeña Park', 'type' => 'Nature & Leisure', 'is_accredited' => false,
            'location' => $c['location'][0], 'description' => $c['description'][0], 'latitude' => 7.0636, 'longitude' => 125.6093]);
        $this->get('/destinations/osmena-park')->assertNotFound();

        $this->artisan('destinations:show-known-places')->assertSuccessful();
        $this->get('/destinations/osmena-park')->assertNotFound();   // a dry run writes nothing

        $this->artisan('destinations:show-known-places', ['--apply' => true])->assertSuccessful();
        $this->get('/destinations/osmena-park')->assertOk()->assertDontSee('is-official', false);
        $this->assertSame(SampleData::UNVERIFIED, app(SampleData::class)->status($park->fresh()));
        $this->artisan('accreditation:sync-status')->assertSuccessful();
        $this->get('/destinations/osmena-park')->assertOk();   // the nightly check leaves it visible

        $this->artisan('destinations:show-known-places', ['--undo' => true, '--apply' => true])->assertSuccessful();
        $this->get('/destinations/osmena-park')->assertNotFound();
        $this->assertSame($c['description'][0], $park->fresh()->description);
    }

    public function test_a_place_an_admin_edited_is_left_alone(): void
    {
        Destination::create(['slug' => 'kaputian-beach', 'name' => 'Kaputian Beach', 'type' => 'Beach & Leisure', 'is_accredited' => false, 'location' => 'X', 'description' => 'Edited by DOT.']);

        $this->artisan('destinations:show-known-places', ['--apply' => true])->assertSuccessful();

        $this->assertFalse((bool) Destination::firstWhere('slug', 'kaputian-beach')->is_accredited);
    }
}
