<?php

namespace Tests\Feature;

use App\Models\Destination;
use App\Models\Region;
use App\Models\TouristPreference;
use App\Services\Recommendation\Itinerary\ItineraryGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Idle time on a day with room for another stop is filled with the best feasible alternative (staged by Preference Match), without
 * ever placing a closed, too-strenuous, over-budget or unreachable place, and with the match said plainly.
 */
class OpenSlotFillTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-20 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function place(string $name, float $km, float $rating, array $extra = []): Destination
    {
        return Destination::create($extra + [
            'slug' => str($name)->slug()->toString(), 'name' => $name, 'location' => 'Davao City', 'region_id' => Region::firstOrCreate(['name' => 'Davao City'])->id,
            'type' => 'Nature & Leisure', 'is_accredited' => true, 'rating' => $rating, 'review_count' => 20, 'price_tier' => 'Mid-range',
            'latitude' => 7.07 + $km / 111.2, 'longitude' => 125.61, 'distance_km' => $km,
        ]);
    }

    private function plan(string $budget = 'Mid-range', int $days = 2)
    {
        $preference = TouristPreference::create([
            'travel_days' => $days, 'travel_type' => 'Family', 'budget' => $budget, 'accommodation_pref' => 'Any', 'distance_pref' => 'moderate',
            'travel_purpose' => 'Leisure', 'visitor_type' => 'First-time Visitor', 'place_of_origin' => 'Davao City', 'start_date' => '2026-10-28',
            'arrival_time' => '08:00', 'origin_lat' => 7.07, 'origin_lng' => 125.61, 'origin_label' => 'Start',
        ]);

        return app(ItineraryGenerationService::class)->generate($preference->load('activities', 'amenities'), 7.07, 125.61);
    }

    private function stops($itinerary): array
    {
        return $itinerary->items()->where('kind', 'activity')->whereNotNull('destination_id')->with('destination')->orderBy('day_number')->orderBy('sort_order')->get()
            ->groupBy('day_number')->map(fn ($rows) => $rows->map(fn ($r) => $r->destination->name)->all())->all();
    }

    private function notices($itinerary, string $type): array
    {
        return array_values(array_filter($itinerary->fresh()->stay_plan['notices'] ?? [], fn ($n) => ($n['type'] ?? null) === $type));
    }

    // ---- the staging, the guards and the acceptance rule, with a schedule stand-in so each can be pinned exactly ----

    /**
     * Runs fillOpenSlots() with a simple stand-in for the schedule builder: it puts two stops on a day, in order, and gives a day with one stop
     * a two-hour "Free time" block. $unplaceable names places the stand-in refuses to schedule (closed, too far), like the real builder would.
     *
     * @return array{0: array, 1: array, 2: \App\Models\Itinerary}
     */
    private function fill(array $built, array $poolRows, array $unplaceable = [], string $budget = 'Mid-range'): array
    {
        $itinerary = \App\Models\Itinerary::create([
            'preference_id' => TouristPreference::create([
                'travel_days' => 2, 'travel_type' => 'Family', 'budget' => $budget, 'accommodation_pref' => 'Any', 'distance_pref' => 'moderate',
                'travel_purpose' => 'Leisure', 'visitor_type' => 'First-time Visitor', 'place_of_origin' => 'Davao City',
            ])->id,
            'total_days' => 2, 'generated_at' => now(),
        ]);
        $preference = $itinerary->preference;
        $build = function (array $sequence) use ($itinerary, $unplaceable) {
            $placed = array_values(array_filter($sequence, fn ($e) => ! in_array($e['row']['destination']->name, $unplaceable, true)));
            foreach (array_chunk($placed, 2) as $d => $chunk) {
                $order = 0;
                foreach ($chunk as $entry) {
                    $itinerary->items()->create(['day_number' => $d + 1, 'sort_order' => $order++, 'slot' => 'Morning', 'kind' => 'activity', 'title' => 'Visit',
                        'destination_id' => $entry['row']['destination']->id, 'starts_at' => '09:00', 'ends_at' => '11:00']);
                }
                if (count($chunk) < 2) {
                    $itinerary->items()->create(['day_number' => $d + 1, 'sort_order' => $order, 'slot' => 'Afternoon', 'kind' => 'free', 'title' => 'Free time until dinner', 'starts_at' => '15:00', 'ends_at' => '17:00']);
                }
            }
        };
        $capacities = [1 => ['Morning', 'Afternoon'], 2 => ['Morning', 'Afternoon']];
        $build($built);
        $notices = [];
        $stays = null;

        $method = new \ReflectionMethod(ItineraryGenerationService::class, 'fillOpenSlots');
        $method->setAccessible(true);
        $result = $method->invokeArgs(app(ItineraryGenerationService::class), [$itinerary, $build, $built, collect($poolRows), $capacities, ['lat' => 7.07, 'lng' => 125.61], $preference, &$stays, &$notices]);

        return [$result, $notices, $itinerary];
    }

    private function entry(string $name, float $km, float $pm, array $extra = [], bool $strenuous = false): array
    {
        return ['row' => ['destination' => $this->place($name, $km, 3.0, $extra), 'pm' => $pm, 'strenuous' => $strenuous, 'drs' => 3.0], 'distance_km' => null];
    }

    public function test_a_higher_match_wins_over_a_nearer_lower_one_and_the_stage_and_match_are_recorded(): void
    {
        $a = $this->entry('Stop A', 3, 4.2);
        $b = $this->entry('Stop B', 4, 4.2);
        $c = $this->entry('Stop C', 5, 4.2);
        $nearLow = $this->entry('Near Low Match', 6, 2.5);   // 50%
        $farHigh = $this->entry('Far High Match', 30, 4.1);  // 82%

        [$built, $notices] = $this->fill([$a, $b, $c], [$nearLow['row'], $farHigh['row']]);

        $added = array_values(array_filter($notices, fn ($n) => $n['type'] === 'suggested_alternative'));
        $this->assertCount(1, $added);
        $this->assertSame('Far High Match', $added[0]['name'], 'the 75% stage is tried before 60%, 45% and the rest, even though the other place is nearer');
        $this->assertSame(0, $added[0]['stage']);
        $this->assertSame(75, $added[0]['threshold']);
        $this->assertSame(82, $added[0]['match_pct']);
        $this->assertCount(4, $built);
        $this->assertSame([], array_filter($notices, fn ($n) => $n['type'] === 'open_time'));
    }

    public function test_lower_stages_are_used_in_order_when_nothing_reaches_75(): void
    {
        $base = [$this->entry('Stop A', 3, 4.2), $this->entry('Stop B', 4, 4.2), $this->entry('Stop C', 5, 4.2)];
        $fortyFive = $this->entry('Forty Five', 3, 2.4);   // 48%
        $sixty = $this->entry('Sixty Plus', 20, 3.3);      // 66%

        [, $notices] = $this->fill($base, [$fortyFive['row'], $sixty['row']]);

        $added = array_values(array_filter($notices, fn ($n) => $n['type'] === 'suggested_alternative'));
        $this->assertSame('Sixty Plus', $added[0]['name'], '60% is tried before 45%');
        $this->assertSame(1, $added[0]['stage']);
        $this->assertSame(60, $added[0]['threshold']);
    }

    public function test_the_best_remaining_place_is_used_when_nothing_reaches_45_and_its_low_match_is_stated(): void
    {
        $base = [$this->entry('Stop A', 3, 4.2), $this->entry('Stop B', 4, 4.2), $this->entry('Stop C', 5, 4.2)];
        $weak = $this->entry('Weak Match', 5, 1.8);        // 36%

        [, $notices] = $this->fill($base, [$weak['row']]);

        $added = array_values(array_filter($notices, fn ($n) => $n['type'] === 'suggested_alternative'));
        $this->assertSame(3, $added[0]['stage']);
        $this->assertNull($added[0]['threshold']);
        $this->assertSame(36, $added[0]['match_pct'], 'the real match is stated, never rounded up to look like a fit');
    }

    public function test_strenuous_over_budget_and_unpositioned_places_are_never_offered(): void
    {
        $base = [$this->entry('Stop A', 3, 4.2), $this->entry('Stop B', 4, 4.2), $this->entry('Stop C', 5, 4.2)];
        $strenuous = $this->entry('Steep Trek', 4, 4.5, [], true);
        $premium = $this->entry('Premium Spa', 4, 4.5, ['price_tier' => 'Premium']);
        $unpositioned = ['row' => ['destination' => Destination::create(['slug' => 'nowhere', 'name' => 'Nowhere', 'location' => 'Davao City', 'type' => 'Nature & Leisure', 'is_accredited' => true, 'price_tier' => 'Mid-range']), 'pm' => 4.5, 'strenuous' => false, 'drs' => 3.0], 'distance_km' => null];

        [$built, $notices] = $this->fill($base, [$strenuous['row'], $premium['row'], $unpositioned['row']], [], 'Budget-Friendly');

        $this->assertCount(3, $built, 'nothing was added');
        $this->assertSame([], array_filter($notices, fn ($n) => $n['type'] === 'suggested_alternative'));
        $open = array_values(array_filter($notices, fn ($n) => $n['type'] === 'open_time'));
        $this->assertCount(1, $open, 'and the idle time is explained instead');
        $this->assertSame('no_other_destination_in_reach', $open[0]['reason']);
    }

    public function test_a_place_the_schedule_cannot_place_is_not_added_and_the_plan_is_put_back(): void
    {
        $base = [$this->entry('Stop A', 3, 4.2), $this->entry('Stop B', 4, 4.2), $this->entry('Stop C', 5, 4.2)];
        $closed = $this->entry('Closed Place', 4, 4.5);

        [$built, $notices, $itinerary] = $this->fill($base, [$closed['row']], ['Closed Place']);

        $this->assertCount(3, $built);
        $this->assertSame(3, $itinerary->items()->where('kind', 'activity')->count(), 'the saved plan is exactly what it was');
        $this->assertSame(1, $itinerary->items()->where('kind', 'free')->count());
        $open = array_values(array_filter($notices, fn ($n) => $n['type'] === 'open_time'));
        $this->assertSame('none_fits', $open[0]['reason']);
        $this->assertSame(1, $open[0]['candidates_tried']);
        $this->assertSame(120, $open[0]['minutes']);
    }

    public function test_a_trip_without_idle_time_is_left_exactly_alone(): void
    {
        $full = [$this->entry('Stop A', 3, 4.2), $this->entry('Stop B', 4, 4.2), $this->entry('Stop C', 5, 4.2), $this->entry('Stop D', 6, 4.2)];
        $extra = $this->entry('Spare', 4, 4.5);

        [$built, $notices] = $this->fill($full, [$extra['row']]);

        $this->assertCount(4, $built);
        $this->assertSame([], $notices);
    }

    public function test_no_place_already_in_the_trip_is_offered_again(): void
    {
        $a = $this->entry('Stop A', 3, 4.2);
        $base = [$a, $this->entry('Stop B', 4, 4.2), $this->entry('Stop C', 5, 4.2)];

        [$built] = $this->fill($base, [$a['row']]);

        $this->assertCount(3, $built, 'the same destination is never added twice for variety');
    }

    public function test_the_open_time_and_alternative_notices_render_on_the_plan_page_with_the_match(): void
    {
        $itinerary = \App\Models\Itinerary::create([
            'preference_id' => TouristPreference::create(['travel_days' => 1, 'travel_type' => 'Family', 'budget' => 'Mid-range', 'accommodation_pref' => 'Any', 'distance_pref' => 'moderate', 'travel_purpose' => 'Leisure', 'visitor_type' => 'First-time Visitor', 'place_of_origin' => 'Davao City'])->id,
            'total_days' => 1, 'generated_at' => now(),
            'stay_plan' => ['version' => 1, 'mode' => 'moderate', 'continuity' => ['nights' => 0, 'distinct_stays' => 0, 'transfers' => 0], 'guard' => null, 'notices' => [
                ['type' => 'open_time', 'day' => 1, 'minutes' => 135, 'candidates_considered' => 9, 'candidates_tried' => 6, 'reason' => 'none_fits'],
            ]],
        ]);

        $html = view('partials.itinerary-stay-notices', ['itinerary' => $itinerary, 'hasOvernight' => false])->render();

        $this->assertStringContainsString('Some free time could not be filled', $html);
        $this->assertStringContainsString('Day 1', $html);
        $this->assertStringContainsString('2 h 15 min', $html);
        $this->assertStringContainsString('we tried the 6 nearest', $html);
    }
}
