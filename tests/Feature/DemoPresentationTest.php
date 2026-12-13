<?php

namespace Tests\Feature;

use App\Models\AccreditationRecord;
use App\Models\Destination;
use App\Support\DemoPresentation;
use App\Support\Features;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The defense view: the picture's mark says where a listing comes from, and no other sample wording is shown. */
class DemoPresentationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->place('sample-western-bay-sample', 'Sample Western Bay Beach [SAMPLE]', true, 'Sample Beach & Leisure venue in Santa Maria for testing ExploreDVO recommendations. Synthetic sample record with invented attributes for beta testing, not a verified establishment.');
        $this->place('official-park', 'Official Park', false, 'A park.');
        DemoPresentation::flush();
    }

    private function place(string $slug, string $name, bool $placeholder, string $description): void
    {
        $d = Destination::create(['slug' => $slug, 'name' => $name, 'location' => 'Santa Maria', 'type' => 'Beach & Leisure', 'description' => $description,
            'is_accredited' => true, 'latitude' => 6.55, 'longitude' => 125.47]);
        AccreditationRecord::create(['listing_kind' => $d->getMorphClass(), 'listing_id' => $d->id, 'accreditation_number' => $placeholder ? 'SAMPLE-0001' : 'R11-123',
            'is_placeholder' => $placeholder, 'issued_at' => now()->subYear(), 'expires_at' => now()->addYear(), 'status' => 'Active']);
    }

    private function demo(bool $on): void
    {
        config(['demo_presentation.hide_labels' => true]);
        Features::set(Features::GLOBAL_DEMO_MODE, $on);
    }

    public function test_the_demonstration_shows_only_the_mark_on_the_picture(): void
    {
        $this->demo(true);
        $html = $this->get('/destinations/sample-western-bay-sample')->assertOk()->getContent();

        $this->assertStringContainsString('is-mark is-sample', $html);
        $this->assertStringContainsString('Western Bay Beach', $html);
        $this->assertStringContainsString('Beach &amp; Leisure venue in Santa Maria.', $html);
        foreach (['Sample Western', '[SAMPLE]', 'food-demo-banner"', 'Synthetic', 'for testing'] as $word) {
            $this->assertStringNotContainsString($word, $html);
        }
        $this->get('/destinations/official-park')->assertOk()->assertSee('is-official', false)->assertDontSee('is-mark is-sample', false);
    }

    public function test_every_label_is_back_when_demonstration_mode_is_off_and_for_search_engines(): void
    {
        $this->demo(false);
        $this->get('/destinations/sample-western-bay-sample')->assertOk()->assertSee('not a verified establishment');

        $this->demo(true);
        $this->get('/destinations/sample-western-bay-sample', ['User-Agent' => 'Googlebot/2.1'])->assertOk()->assertSee('not a verified establishment');
    }

    public function test_stored_notes_are_cleaned_but_made_up_dietary_matches_are_never_confirmed(): void
    {
        $this->assertSame('Arvie\'s Cafe is listed as meeting halal.', DemoPresentation::clean("Demonstration data, not verified: Arvie's Cafe is listed as meeting halal."));
        $this->assertSame('Meets halal. Please confirm with the restaurant. Tell them about your allergy.', DemoPresentation::clean('Meets halal (synthetic data). Tell them about your allergy.'));
        $this->assertSame('a milking demonstration and a coffee sample', DemoPresentation::clean('a milking demonstration and a coffee sample'));
        $this->assertSame('/destinations/sample-western-bay-sample', DemoPresentation::clean('/destinations/sample-western-bay-sample'));
    }

    public function test_a_form_still_holds_the_stored_name(): void
    {
        $this->demo(true);
        \Illuminate\Support\Facades\Route::middleware('web')->get('/_form', fn () => '<h1>Sample Western Bay Beach [SAMPLE]</h1><input value="Sample Western Bay Beach [SAMPLE]"><textarea>X [SAMPLE]</textarea>');

        $this->get('/_form')->assertSee('<h1>Western Bay Beach</h1><input value="Sample Western Bay Beach [SAMPLE]"><textarea>X [SAMPLE]</textarea>', false);
    }
}
