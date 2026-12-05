<?php

namespace Tests\Feature;

use App\Console\Commands\ImportDavaoResearchDestinations;
use App\Models\{AccreditationRecord, Accommodation, Destination, ListingPhoto, Region};
use App\Support\{ListingPhotoManifest, SampleData};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DavaoResearchDestinationImportTest extends TestCase
{
    use RefreshDatabase;

    private function regions(): void
    {
        foreach (['Davao City', 'Island Garden City of Samal', 'Davao de Oro', 'Davao del Sur'] as $name) {
            Region::firstOrCreate(['name' => $name]);
        }
    }

    public function test_reviewed_batch_is_repeat_safe_and_leaves_unknowns_and_accreditation_unconfirmed(): void
    {
        Storage::fake('public');
        $this->regions();
        $manifest = new ListingPhotoManifest(base_path(ImportDavaoResearchDestinations::DIRECTORY));
        $this->assertSame([], $manifest->problems());
        $this->assertCount(42, $manifest->entries());
        $this->assertCount(42, array_unique(array_column($manifest->entries(), 'sha256')));
        $this->artisan('destinations:import-davao-research')->assertSuccessful();
        $this->assertSame(0, Destination::count());
        $this->artisan('destinations:import-davao-research', ['--apply' => true])->assertSuccessful();
        $before = Destination::orderBy('id')->get()->toJson();
        $this->artisan('destinations:import-davao-research', ['--apply' => true])
            ->expectsOutputToContain('0 destinations and 0 photos added')->assertSuccessful();
        $this->assertSame($before, Destination::orderBy('id')->get()->toJson());
        $this->assertSame(42, Destination::count());
        $this->assertSame(42, ListingPhoto::count());
        $this->assertSame(0, AccreditationRecord::count());
        foreach (Destination::with('photos')->get() as $destination) {
            $this->assertSame(SampleData::UNVERIFIED, app(SampleData::class)->status($destination));
            $this->assertCount(1, $destination->photos);
            $photo = $destination->coverPhoto();
            $this->assertFalse($photo->isIllustration());
            Storage::disk('public')->assertExists($photo->path);
            $this->assertNotEmpty($photo->creditLine());
            $this->assertNotNull($destination->latitude);
            $this->assertNotNull($destination->longitude);
            $this->assertNull($destination->entry_fee_min);
            $this->assertNull($destination->entry_fee_max);
            $this->assertNull($destination->visit_duration);
            $this->assertNull($destination->hours);
            $this->assertSame('excluded', $destination->itinerary_role);
        }
        $card = view('partials.listing-poster-card', ['listing' => Destination::first()])->render();
        $this->assertStringContainsString('dcard__mark is-unverified', $card);
        $this->assertStringNotContainsString('dot-accredited-badge.webp', $card);
        $this->assertStringNotContainsString('Illustration</span>', $card);
    }

    public function test_existing_alias_and_real_photo_are_preserved(): void
    {
        Storage::fake('public');
        $this->regions();
        $existing = Destination::create(['name' => 'Riverfront Butterfly House', 'slug' => 'existing-butterfly',
            'location' => 'Keep address', 'description' => 'Keep description',
            'region_id' => Region::where('name', 'Davao City')->value('id'), 'entry_fee_min' => 80]);
        $photo = $existing->photos()->create(['path' => 'owner-photo.jpg', 'category' => 'General']);
        $before = $existing->fresh()->getRawOriginal();
        $photoBefore = $photo->fresh()->getRawOriginal();
        $this->artisan('destinations:import-davao-research', ['--apply' => true])
            ->expectsOutputToContain('41 destinations and 41 photos added')->assertSuccessful();
        $this->assertSame(42, Destination::count());
        $this->assertSame($before, $existing->fresh()->getRawOriginal());
        $this->assertSame($photoBefore, $photo->fresh()->getRawOriginal());
        $this->assertSame(1, $existing->photos()->count());
    }

    public function test_cross_catalogue_duplicate_aborts_before_mutation(): void
    {
        Storage::fake('public');
        $this->regions();
        Accommodation::create(['name' => 'Secdea Beach Resort', 'slug' => 'secdea-stay',
            'location' => 'Samal', 'region_id' => Region::where('name', 'Island Garden City of Samal')->value('id')]);
        $this->artisan('destinations:import-davao-research', ['--apply' => true])->assertFailed();
        $this->assertSame(0, Destination::count());
        $this->assertSame(0, ListingPhoto::count());
    }

    public function test_a_live_server_needs_the_flag_and_still_dry_runs_without_apply(): void
    {
        Storage::fake('public');
        foreach (array_unique(array_column((new ListingPhotoManifest(base_path(ImportDavaoResearchDestinations::DIRECTORY)))->entries(), 'region')) as $name) {
            Region::firstOrCreate(['name' => $name]);
        }
        $this->app['env'] = 'production';

        $this->artisan('destinations:import-davao-research', ['--apply' => true])->expectsOutputToContain('--allow-production')->assertFailed();
        $this->artisan('destinations:import-davao-research', ['--allow-production' => true])->expectsOutputToContain('Dry run: nothing changed.')->assertSuccessful();
        $this->assertSame(0, Destination::count());
        $this->assertSame(0, ListingPhoto::count());
    }
}
