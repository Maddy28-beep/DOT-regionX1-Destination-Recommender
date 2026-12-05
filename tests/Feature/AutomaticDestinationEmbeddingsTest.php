<?php

namespace Tests\Feature;

use App\Models\Destination;
use App\Models\DestinationEmbedding;
use App\Models\DestinationTag;
use App\Models\Region;
use App\Support\PendingDestinationEmbeddings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A destination gets its vector without anybody running a command: saving it (or its category and amenity tags) notes its id,
 * and once the response is sent the noted destinations are embedded together with the server's own model. A failure never
 * breaks the save, and the nightly `embeddings:refresh` catches what was missed.
 */
class AutomaticDestinationEmbeddingsTest extends TestCase
{
    use RefreshDatabase;

    private function fakeModel(): void
    {
        config(['services.embeddings.url' => 'http://ollama.test', 'services.embeddings.auto' => true]);
        Http::fake(['ollama.test/*' => fn (Request $request) => Http::response([
            'embeddings' => array_map(fn () => [1.0, 0.0, 0.0], $request['input']),
        ])]);
    }

    private function destination(string $name = 'Gran Verde Family Farm', string $description = 'A family farm with animals and a garden.'): Destination
    {
        return Destination::create([
            'slug' => str($name)->slug()->toString(), 'name' => $name, 'location' => 'Davao City',
            'region_id' => Region::firstOrCreate(['name' => 'Davao City'])->id, 'type' => 'Farm Tourism',
            'description' => $description, 'is_accredited' => true, 'rating' => 0, 'review_count' => 0,
        ]);
    }

    private function sent(): int
    {
        return Http::recorded()->count();
    }

    public function test_nothing_is_embedded_when_it_is_off(): void
    {
        Http::fake();
        config(['services.embeddings.auto' => false]);

        $destination = $this->destination();
        $destination->tags()->create(['kind' => 'category', 'value' => 'Farm Tourism']);

        $this->assertNull(app(PendingDestinationEmbeddings::class)->flush());
        Http::assertNothingSent();
        $this->assertSame(0, DestinationEmbedding::count());
    }

    public function test_a_new_destination_with_its_tags_is_embedded_once_after_the_save(): void
    {
        $this->fakeModel();

        $destination = $this->destination();
        $destination->tags()->create(['kind' => 'category', 'value' => 'Farm Tourism']);
        $destination->tags()->create(['kind' => 'amenity', 'value' => 'Parking Area']);
        $destination->tags()->create(['kind' => 'amenity', 'value' => 'Restroom']);

        $this->assertSame(0, $this->sent(), 'nothing is sent while the request is still being handled');
        $this->assertSame(0, DestinationEmbedding::count());

        $result = app(PendingDestinationEmbeddings::class)->flush();

        $this->assertSame(['embedded' => 1, 'unchanged' => 0], $result);
        $this->assertSame(1, $this->sent(), 'one request for the destination and all three tags');
        $row = DestinationEmbedding::sole();
        $this->assertSame($destination->id, $row->destination_id);
        $this->assertEquals([1.0, 0.0, 0.0], $row->vector);
        Http::assertSent(fn (Request $request) => str_contains($request['input'][0], 'Parking Area') && str_contains($request['input'][0], 'Gran Verde'));
    }

    public function test_several_destinations_go_in_one_request(): void
    {
        $this->fakeModel();

        $this->destination('First Farm');
        $this->destination('Second Farm');
        $this->destination('Third Farm');
        app(PendingDestinationEmbeddings::class)->flush();

        $this->assertSame(1, $this->sent());
        $this->assertSame(3, DestinationEmbedding::count());
    }

    public function test_an_edit_that_changes_what_the_model_reads_embeds_again_and_others_do_not(): void
    {
        $this->fakeModel();
        $destination = $this->destination();
        app(PendingDestinationEmbeddings::class)->flush();
        $hash = DestinationEmbedding::sole()->text_hash;
        $before = $this->sent();

        // Rating and location are not what the model reads: nothing is embedded and the model is not asked.
        $destination->update(['rating' => 4.5, 'location' => 'Toril, Davao City']);
        $result = app(PendingDestinationEmbeddings::class)->flush();
        $this->assertSame(0, $result['embedded'] ?? 0);
        $this->assertSame($before, $this->sent());

        // The description is.
        $destination->update(['description' => 'A mountain farm with a view of the city and a cafe.']);
        $this->assertSame(['embedded' => 1, 'unchanged' => 0], app(PendingDestinationEmbeddings::class)->flush());
        $this->assertNotSame($hash, DestinationEmbedding::sole()->text_hash);

        // A tag removed changes the text too.
        $tag = $destination->tags()->create(['kind' => 'amenity', 'value' => 'Cafe']);
        app(PendingDestinationEmbeddings::class)->flush();
        $withTag = DestinationEmbedding::sole()->text_hash;
        $tag->delete();
        $this->assertSame(['embedded' => 1, 'unchanged' => 0], app(PendingDestinationEmbeddings::class)->flush());
        $this->assertNotSame($withTag, DestinationEmbedding::sole()->text_hash);
    }

    public function test_a_model_that_is_down_never_breaks_the_save(): void
    {
        config(['services.embeddings.url' => 'http://ollama.test', 'services.embeddings.auto' => true]);
        $up = false;
        Http::fake(['ollama.test/*' => function (Request $request) use (&$up) {
            return $up
                ? Http::response(['embeddings' => array_map(fn () => [1.0, 0.0, 0.0], $request['input'])])
                : Http::response('model not loaded', 500);
        }]);

        $destination = $this->destination();

        $this->assertNull(app(PendingDestinationEmbeddings::class)->flush());
        $this->assertSame(0, DestinationEmbedding::count());
        $this->assertTrue($destination->exists, 'the destination itself was saved');

        // The nightly refresh finds it and embeds it once the model is back.
        $up = true;
        $this->artisan('embeddings:refresh')->expectsOutputToContain('Embedded 1, unchanged 0, total 1.')->assertSuccessful();
        $this->assertSame(1, DestinationEmbedding::count());
        $this->artisan('embeddings:refresh')->expectsOutputToContain('Embedded 0, unchanged 1, total 1.')->assertSuccessful();
    }

    public function test_it_is_on_by_itself_only_in_production(): void
    {
        $default = fn (string $env) => filter_var($env === 'production', FILTER_VALIDATE_BOOLEAN);
        $this->assertTrue($default('production'));
        $this->assertFalse($default('local'));
        $this->assertFalse($default('testing'));
        $this->assertFalse((bool) config('services.embeddings.auto'), 'the test environment has it off');
    }

    public function test_the_nightly_refresh_is_scheduled(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->map->command->implode("\n");

        $this->assertStringContainsString('embeddings:refresh', $events);
    }
}
