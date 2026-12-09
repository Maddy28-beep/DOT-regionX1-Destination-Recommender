<?php

namespace Tests\Feature;

use App\Models\Destination;
use App\Models\Region;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** A list page with no exact match offers the closest available places, says what it set aside, and never shows a place the page would not list. */
class ClosestAlternativesTest extends TestCase
{
    use RefreshDatabase;

    private ?Region $region = null;

    private function place(string $slug, string $type, float $rating, array $extra = []): Destination
    {
        $this->region ??= Region::create(['name' => 'Davao City']);

        return Destination::create(array_merge([
            'slug' => $slug, 'name' => ucfirst($slug), 'location' => 'Davao', 'region_id' => $this->region->id, 'type' => $type,
            'is_accredited' => true, 'rating' => $rating, 'review_count' => 0, 'price_tier' => 'Mid-range', 'operating_status' => 'open',
        ], $extra));
    }

    public function test_a_category_with_no_places_shows_the_closest_available_with_a_notice(): void
    {
        $this->place('green-park', 'Nature & Adventure', 4.0);
        $this->place('old-church', 'Cultural Heritage', 3.0);

        $response = $this->get('/destinations?type=Wildlife');

        $response->assertOk();
        $response->assertSee('id="closest-alternatives"', false);
        $response->assertSee('Nothing matches everything you chose.');
        $response->assertSee('They do not match your category');
        $response->assertSee('Green-park');
        $response->assertSee('Old-church');
        $response->assertDontSee('No destinations match your filters');
    }

    public function test_the_closest_alternatives_give_up_the_least_essential_filter_first(): void
    {
        $this->place('green-park', 'Nature & Adventure', 3.0);

        // The rating choice alone is what excludes it: the notice must name that and not the category.
        $response = $this->get('/destinations?type=Nature%20%26%20Adventure&rating_min=4.5');

        $response->assertSee('id="closest-alternatives"', false);
        $response->assertSee('They do not match your rating, opening and amenity choices');
        $response->assertDontSee('your rating, opening and amenity choices, budget');
        $response->assertDontSee('category.');
    }

    public function test_search_words_that_match_nothing_say_so_plainly(): void
    {
        $this->place('green-park', 'Nature & Adventure', 4.0);

        $response = $this->get('/destinations?q=zzzzqqqq');

        $response->assertSee('id="closest-alternatives"', false);
        $response->assertSee('Nothing matched your search');
        $response->assertSee('do not match what you typed');
    }

    public function test_a_place_the_page_would_not_list_is_never_offered(): void
    {
        $this->place('green-park', 'Nature & Adventure', 4.0);
        $this->place('hidden-park', 'Nature & Adventure', 5.0, ['archived_at' => now()]);
        $this->place('unaccredited-park', 'Nature & Adventure', 5.0, ['is_accredited' => false]);

        $response = $this->get('/destinations?type=Wildlife');

        $response->assertSee('Green-park');
        $response->assertDontSee('Hidden-park');
        $response->assertDontSee('Unaccredited-park');
    }

    public function test_exact_matches_are_shown_without_any_alternatives_block(): void
    {
        $this->place('green-park', 'Nature & Adventure', 4.0);

        $response = $this->get('/destinations?type=Nature%20%26%20Adventure');

        $response->assertOk();
        $response->assertSee('Green-park');
        $response->assertDontSee('id="closest-alternatives"', false);
    }

    public function test_an_empty_catalogue_keeps_the_ordinary_empty_state(): void
    {
        $response = $this->get('/destinations?type=Wildlife');

        $response->assertOk();
        $response->assertSee('No destinations match your filters');
        $response->assertDontSee('id="closest-alternatives"', false);
    }

    #[DataProvider('listPages')]
    public function test_every_list_page_still_loads_with_filters_and_nothing_to_show(string $url): void
    {
        $this->get($url)->assertOk();
    }

    public static function listPages(): array
    {
        return [
            'destinations' => ['/destinations?rating_min=4.5&q=zzz'],
            'accommodations' => ['/accommodations?rating_min=4.5&price_max=1000'],
            'restaurants' => ['/restaurants?cuisine_type=Nope&rating_min=4'],
            'packages' => ['/packages?type=Nope&duration=1'],
            'souvenir centers' => ['/souvenir-centers?rating_min=4.5'],
            'tour operators' => ['/tour-operators?specialization=Nope'],
        ];
    }
}
