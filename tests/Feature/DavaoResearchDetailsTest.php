<?php

namespace Tests\Feature;

use App\Console\Commands\ApplyDavaoResearchDetails;
use App\Console\Commands\ImportDavaoResearchDestinations;
use App\Models\{AccreditationRecord, Destination, ListingPhoto, Region};
use App\Models\TouristPreference;
use App\Services\Recommendation\ContentBased\ContentBasedRecommendationService;
use App\Support\{ListingPhotoManifest, OpeningHours, SampleData};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DavaoResearchDetailsTest extends TestCase
{
    use RefreshDatabase;

    private function catalogue(): void
    {
        Storage::fake('public');
        $manifest = new ListingPhotoManifest(base_path(ImportDavaoResearchDestinations::DIRECTORY));
        foreach (array_unique(array_column($manifest->entries(), 'region')) as $name) Region::create(['name' => $name]);
        $this->artisan('destinations:import-davao-research', ['--apply' => true])->assertSuccessful();
    }

    public function test_applies_reviewed_facts_without_inventing_duration_or_changing_photos_accreditation_and_coordinates(): void
    {
        $this->catalogue();
        $photos = ListingPhoto::orderBy('id')->get()->toJson();
        $coordinates = Destination::orderBy('id')->get(['id', 'latitude', 'longitude'])->toJson();
        $this->artisan('destinations:apply-davao-details')->expectsOutputToContain('"eligible":11')->assertSuccessful();
        $this->assertSame(42, Destination::where('itinerary_role', 'excluded')->count());
        $this->artisan('destinations:apply-davao-details', ['--apply' => true])->assertSuccessful();
        $this->assertSame(31, Destination::where('itinerary_role', 'excluded')->count());
        $this->assertSame(11, Destination::where('itinerary_role', '!=', 'excluded')->count());
        $this->assertSame($photos, ListingPhoto::orderBy('id')->get()->toJson());
        $this->assertSame($coordinates, Destination::orderBy('id')->get(['id', 'latitude', 'longitude'])->toJson());
        $this->assertSame(0, AccreditationRecord::count());
        foreach (Destination::all() as $d) {
            $this->assertNull($d->visit_duration);
            $this->assertNull($d->best_time);
            $this->assertNull($d->planner_verified_at);
            $this->assertSame(SampleData::UNVERIFIED, app(SampleData::class)->status($d));
        }
        foreach (Destination::where('itinerary_role', '!=', 'excluded')->get() as $d) {
            foreach (range(0, 6) as $day) $this->assertNotNull(OpeningHours::windowsOn($d->hours, Carbon::parse('2026-11-30')->addDays($day)));
        }
        $before = Destination::orderBy('id')->get()->toJson();
        $this->artisan('destinations:apply-davao-details', ['--apply' => true])
            ->expectsOutputToContain('"destinations_changed":0,"values":0,"amenities":0')->assertSuccessful();
        $this->assertSame($before, Destination::orderBy('id')->get()->toJson());
        $this->assertSame('excluded', Destination::where('slug', 'honea-bee-farm')->first()->itinerary_role);
        $this->assertSame('excluded', Destination::where('slug', 'davao-butterfly-house')->first()->itinerary_role);
        $this->assertNull(Destination::where('slug', 'davao-butterfly-house')->first()->hours);
        $preference = TouristPreference::create([
            'travel_days' => 3, 'travel_type' => 'Solo', 'budget' => 'Mid-range',
            'accommodation_pref' => 'Any', 'distance_pref' => 'near',
            'travel_purpose' => 'Leisure', 'visitor_type' => 'First-time Visitor',
        ]);
        $preference->activities()->create(['activity' => 'Cultural Heritage']);
        $ranked = app(ContentBasedRecommendationService::class)->rank($preference);
        $this->assertContains('Rizal Park Davao City', $ranked->map(fn ($r) => $r['destination']->name)->all());
        $this->assertFalse($ranked->contains(fn ($r) => $r['destination']->itinerary_role === 'excluded'));
    }

    public function test_changed_existing_value_aborts_the_entire_batch(): void
    {
        $this->catalogue();
        Destination::where('slug', 'lantaw-bukid-farm-resort')->update(['hours' => 'Owner supplied hours']);
        $before = Destination::orderBy('id')->get()->toJson();
        $this->artisan('destinations:apply-davao-details', ['--apply' => true])->assertFailed();
        $this->assertSame($before, Destination::orderBy('id')->get()->toJson());
    }

    public function test_unknown_duration_is_presented_as_unconfirmed(): void
    {
        $this->catalogue();
        $destination = Destination::where('slug', 'monument-of-eternal-peace')->first();
        $html = view('partials.plan-visit-card', ['destination' => $destination, 'mapUrl' => 'https://example.com/map'])->render();
        $this->assertStringContainsString('Not confirmed', $html);
        $this->assertStringNotContainsString('Half day', $html);
        $this->assertStringNotContainsString('Year-round', $html);
    }

    public function test_a_live_server_needs_the_flag_and_still_previews_without_apply(): void
    {
        $this->catalogue();
        $before = Destination::orderBy('id')->get()->toJson();
        $this->app['env'] = 'production';

        $this->artisan('destinations:apply-davao-details', ['--apply' => true])->expectsOutputToContain('--allow-production')->assertFailed();
        $this->artisan('destinations:apply-davao-details', ['--allow-production' => true])->expectsOutputToContain('Preview:')->assertSuccessful();
        $this->assertSame($before, Destination::orderBy('id')->get()->toJson());
    }
}
