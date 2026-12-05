<?php

namespace Tests\Feature;

use App\Console\Commands\ImportDavaoResearchDestinations;
use App\Models\{Destination, ListingPhoto, Region};
use App\Support\ListingPhotoManifest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DavaoPendingDetailsFollowupTest extends TestCase
{
    use RefreshDatabase;

    private const FILE = 'database/data/davao-31-followup-2026-11-29.json';

    private function prepareCatalogue(): void
    {
        Storage::fake('public');
        $entries = (new ListingPhotoManifest(base_path(ImportDavaoResearchDestinations::DIRECTORY)))->entries();
        foreach (array_unique(array_column($entries, 'region')) as $name) Region::create(['name' => $name]);
        $this->artisan('destinations:import-davao-research', ['--apply' => true])->assertSuccessful();
        $this->artisan('destinations:apply-davao-details', ['--apply' => true])->assertSuccessful();
    }

    public function test_followup_preserves_unknowns_and_photos_and_is_repeat_safe(): void
    {
        $this->prepareCatalogue();
        $photos = ListingPhoto::orderBy('id')->get()->toJson();
        $protected = Destination::orderBy('id')->get(['id', 'latitude', 'longitude', 'is_accredited', 'planner_verified_at'])->toJson();
        $this->artisan('destinations:apply-davao-details', ['file' => self::FILE])
            ->expectsOutputToContain('"reviewed":31')->assertSuccessful();
        $this->assertSame(11, Destination::where('itinerary_role', '!=', 'excluded')->count());
        $this->artisan('destinations:apply-davao-details', ['file' => self::FILE, '--apply' => true])->assertSuccessful();
        $this->assertSame(17, Destination::where('itinerary_role', '!=', 'excluded')->count());
        $this->assertSame(25, Destination::where('itinerary_role', 'excluded')->count());
        $this->assertSame($photos, ListingPhoto::orderBy('id')->get()->toJson());
        $this->assertSame($protected, Destination::orderBy('id')->get(['id', 'latitude', 'longitude', 'is_accredited', 'planner_verified_at'])->toJson());
        $this->assertSame(40, Destination::whereNull('visit_duration')->count());
        $huni = Destination::where('slug', 'huni-farm')->first();
        $this->assertSame('1.5-3 hours (reported typical visit)', $huni->visit_duration);
        $this->assertNull($huni->entry_fee_min);
        $miso = Destination::where('slug', 'miso-thai-massage-spa')->first();
        $this->assertSame('12:00 PM-12:00 AM', $miso->hours);
        $this->assertNull($miso->visit_duration);
        $this->assertStringContainsString('60, 90 and 120 minutes', $miso->description);
        $this->assertSame('excluded', Destination::where('slug', 'magayon-integrated-farm')->first()->itinerary_role);
        $before = Destination::orderBy('id')->get()->toJson();
        $this->artisan('destinations:apply-davao-details', ['file' => self::FILE, '--apply' => true])
            ->expectsOutputToContain('"destinations_changed":0,"values":0,"amenities":0')->assertSuccessful();
        $this->assertSame($before, Destination::orderBy('id')->get()->toJson());
    }

    public function test_owner_edit_is_not_overwritten_and_nothing_else_is_applied(): void
    {
        $this->prepareCatalogue();
        Destination::where('slug', 'wood-and-coffee-gil-bumanlag-gallery')->update(['hours' => 'Owner supplied hours']);
        $before = Destination::orderBy('id')->get()->toJson();
        $this->artisan('destinations:apply-davao-details', ['file' => self::FILE, '--apply' => true])->assertFailed();
        $this->assertSame($before, Destination::orderBy('id')->get()->toJson());
    }

    public function test_partial_followup_is_refused(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'davao-followup-');
        try {
            $data = json_decode(file_get_contents(base_path(self::FILE)), true);
            array_pop($data['records']);
            file_put_contents($path, json_encode($data));
            $this->artisan('destinations:apply-davao-details', ['file' => $path, '--apply' => true])->assertFailed();
            $this->assertSame(0, Destination::count());
        } finally {
            unlink($path);
        }
    }
}
