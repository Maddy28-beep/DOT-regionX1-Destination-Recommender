<?php

namespace Tests\Feature;

use App\Models\Destination;
use App\Models\ExitSurvey;
use App\Models\ExitSurveyVisit;
use App\Models\Region;
use App\Models\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Opening a place's page shows the establishments the Apriori rules pair with it, with no filter applied. */
class VisitedTogetherTest extends TestCase
{
    use RefreshDatabase;

    private function place(string $class, string $name, array $extra = [])
    {
        $region = Region::firstOrCreate(['name' => 'Davao City']);

        return $class::create(['slug' => str($name)->slug()->toString(), 'name' => $name, 'location' => 'Davao', 'region_id' => $region->id,
            'is_accredited' => true, 'rating' => 0, 'review_count' => 0, 'price_tier' => 'Mid-range']
            + ($class === Destination::class ? ['type' => 'Nature'] : []) + $extra);
    }

    private function trips(int $times, ...$places): void
    {
        for ($i = 0; $i < $times; $i++) {
            $s = ExitSurvey::create(['overall_rating' => 4, 'would_recommend' => 'Yes', 'data_source' => 'real', 'submitted_at' => now()]);
            foreach ($places as $p) {
                ExitSurveyVisit::create(['exit_survey_id' => $s->id, 'listing_kind' => $p->getMorphClass(), 'listing_id' => $p->id]);
            }
        }
    }

    public function test_a_destination_and_a_restaurant_each_show_the_other_with_the_rule_figures(): void
    {
        $eden = $this->place(Destination::class, 'Eden');
        $cafe = $this->place(Restaurant::class, 'Garden Cafe');
        $this->trips(3, $eden, $cafe);
        $this->trips(1, $eden);

        $this->get(route('destinations.show', $eden))->assertOk()
            ->assertSeeInOrder(['Frequently visited together', 'Garden Cafe', '75% of the trips to this place also included it (3 trips)']);
        $this->get(route('restaurants.show', $cafe))->assertOk()
            ->assertSeeInOrder(['Frequently visited together', 'Eden', '100% of the trips to this place also included it (3 trips)']);
    }

    public function test_a_place_without_a_rule_or_with_only_an_archived_partner_shows_no_section(): void
    {
        $eden = $this->place(Destination::class, 'Eden');
        $gone = $this->place(Restaurant::class, 'Closed Cafe', ['archived_at' => now()]);
        $this->trips(3, $eden, $gone);
        $this->trips(1, $eden, $this->place(Restaurant::class, 'Once Only'));

        $this->get(route('destinations.show', $eden))->assertOk()->assertDontSee('Frequently visited together');
    }
}
