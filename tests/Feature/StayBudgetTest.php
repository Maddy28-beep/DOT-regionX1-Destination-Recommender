<?php

namespace Tests\Feature;

use App\Models\Accommodation;
use App\Models\Destination;
use App\Models\Region;
use App\Models\TouristPreference;
use App\Services\Recommendation\Itinerary\ItineraryGenerationService;
use App\Support\StayBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The spending style (Budget-Friendly, Mid-range, Premium) is the price band of where the traveller is put to sleep.
 * Found in a panel trial: a Budget-Friendly plan was given a stay of about 7,000 pesos a night, and a Premium plan was
 * given the nearest cheap inn.
 */
class StayBudgetTest extends TestCase
{
    use RefreshDatabase;

    private function stay(string $name, float $lat, float $lng, ?float $nightly, string $type = 'Hotel'): Accommodation
    {
        return Accommodation::create([
            'slug' => str($name)->slug()->toString(), 'name' => $name, 'location' => 'Davao',
            'region_id' => Region::firstOrCreate(['name' => 'Davao City'])->id, 'type' => $type, 'is_accredited' => true,
            'rating' => 0, 'review_count' => 0, 'price_tier' => null, 'price_per_night' => $nightly, 'latitude' => $lat, 'longitude' => $lng,
        ]);
    }

    private function stop(string $name, float $lat, float $lng): array
    {
        $d = Destination::create([
            'slug' => str($name)->slug()->toString(), 'name' => $name, 'location' => 'Davao',
            'region_id' => Region::firstOrCreate(['name' => 'Davao City'])->id, 'type' => 'Nature', 'is_accredited' => true,
            'rating' => 4, 'review_count' => 1, 'price_tier' => 'Mid-range', 'latitude' => $lat, 'longitude' => $lng,
        ]);

        return ['row' => ['destination' => $d], 'distance_km' => null];
    }

    private function preference(string $budget, string $stay = 'Any'): TouristPreference
    {
        return TouristPreference::create([
            'travel_days' => 3, 'travel_type' => 'Solo', 'travel_purpose' => 'Leisure', 'visitor_type' => 'First-time visitor',
            'budget' => $budget, 'accommodation_pref' => $stay, 'distance_pref' => 'moderate',
        ]);
    }

    private function invokePrivate(string $method, array $args)
    {
        $m = new \ReflectionMethod(ItineraryGenerationService::class, $method);
        $m->setAccessible(true);

        return $m->invokeArgs(app(ItineraryGenerationService::class), $args);
    }

    public function test_each_spending_style_has_the_ceiling_the_stay_bands_use(): void
    {
        $this->assertSame(2500.0, StayBudget::ceiling('Budget-Friendly'));
        $this->assertSame(7000.0, StayBudget::ceiling('Mid-range'));
        $this->assertNull(StayBudget::ceiling('Premium'));
        $this->assertNull(StayBudget::ceiling('something else'));
        $this->assertNull(StayBudget::ceiling(null));
    }

    public function test_a_stay_fits_when_its_lowest_rate_is_under_the_ceiling(): void
    {
        $this->assertTrue(StayBudget::fits(new Accommodation(['type' => 'Hotel', 'price_per_night' => 2499]), 2500.0));
        $this->assertFalse(StayBudget::fits(new Accommodation(['type' => 'Hotel', 'price_per_night' => 2500]), 2500.0));
        $this->assertFalse(StayBudget::fits(new Accommodation(['type' => 'Hotel', 'price_per_night' => 7000]), 2500.0));
        $this->assertTrue(StayBudget::fits(new Accommodation(['type' => 'Hotel', 'price_per_night' => 90000]), null), 'No ceiling, no limit.');
        // No rate on file: the recorded tier's range decides, so a Premium-tier stay is not passed off as a Budget one.
        $this->assertFalse(StayBudget::fits(new Accommodation(['type' => 'Hotel', 'price_tier' => 'Premium']), 2500.0));
        $this->assertTrue(StayBudget::fits(new Accommodation(['type' => 'Hotel', 'price_tier' => 'Budget-Friendly']), 2500.0));
    }

    public function test_only_stays_within_budget_are_kept_when_some_fit(): void
    {
        $cheap = new Accommodation(['name' => 'Cheap', 'type' => 'Hotel', 'price_per_night' => 1800]);
        $dear = new Accommodation(['name' => 'Dear', 'type' => 'Hotel', 'price_per_night' => 7000]);

        $result = StayBudget::apply(collect([$dear, $cheap]), 'Budget-Friendly');

        $this->assertSame(['Cheap'], $result['stays']->pluck('name')->all());
        $this->assertFalse($result['over_budget']);
    }

    public function test_the_cheapest_stays_are_kept_and_flagged_when_none_fits(): void
    {
        $a = new Accommodation(['name' => 'A', 'type' => 'Hotel', 'price_per_night' => 7000]);
        $b = new Accommodation(['name' => 'B', 'type' => 'Hotel', 'price_per_night' => 7500]);
        $c = new Accommodation(['name' => 'C', 'type' => 'Hotel', 'price_per_night' => 9500]);

        $result = StayBudget::apply(collect([$c, $b, $a]), 'Budget-Friendly');

        $this->assertEqualsCanonicalizing(['A', 'B'], $result['stays']->pluck('name')->all(), 'Never none, and never the dearest.');
        $this->assertTrue($result['over_budget']);
    }

    public function test_each_spending_style_keeps_only_its_own_price_band(): void
    {
        $stays = collect([
            new Accommodation(['name' => 'Inn', 'type' => 'Hotel', 'price_per_night' => 1800]),
            new Accommodation(['name' => 'Hotel', 'type' => 'Hotel', 'price_per_night' => 4500]),
            new Accommodation(['name' => 'Grand', 'type' => 'Hotel', 'price_per_night' => 12000]),
        ]);

        $this->assertSame(['Inn'], StayBudget::apply($stays, 'Budget-Friendly')['stays']->pluck('name')->all());
        $this->assertSame(['Hotel'], StayBudget::apply($stays, 'Mid-range')['stays']->pluck('name')->all());
        $this->assertSame(['Grand'], StayBudget::apply($stays, 'Premium')['stays']->pluck('name')->all(), 'Premium is a band, not "anything goes".');
        $this->assertCount(3, StayBudget::apply($stays, null)['stays'], 'No answer, no band.');
    }

    public function test_the_band_edges_follow_the_stay_price_labels(): void
    {
        $this->assertTrue(StayBudget::inBand(new Accommodation(['type' => 'Hotel', 'price_per_night' => 2500]), 'Mid-range'));
        $this->assertFalse(StayBudget::inBand(new Accommodation(['type' => 'Hotel', 'price_per_night' => 2499]), 'Mid-range'));
        $this->assertTrue(StayBudget::inBand(new Accommodation(['type' => 'Hotel', 'price_per_night' => 7000]), 'Premium'));
        $this->assertFalse(StayBudget::inBand(new Accommodation(['type' => 'Hotel', 'price_per_night' => 7000]), 'Mid-range'));
        // No rate on file: the recorded tier's estimated range decides, so a Budget-tier stay is not passed off as Mid-range.
        $this->assertFalse(StayBudget::inBand(new Accommodation(['type' => 'Hotel', 'price_tier' => 'Budget-Friendly']), 'Mid-range'));
        $this->assertTrue(StayBudget::inBand(new Accommodation(['type' => 'Hotel', 'price_tier' => 'Mid-range']), 'Mid-range'));
        $this->assertTrue(StayBudget::inBand(new Accommodation(['type' => 'Hotel', 'price_tier' => 'Premium']), 'Premium'));
    }

    public function test_without_a_stay_of_the_band_the_next_band_down_is_kept_and_flagged_never_a_dearer_one(): void
    {
        $inn = new Accommodation(['name' => 'Inn', 'type' => 'Hotel', 'price_per_night' => 1800]);
        $hotel = new Accommodation(['name' => 'Hotel', 'type' => 'Hotel', 'price_per_night' => 4500]);
        $grand = new Accommodation(['name' => 'Grand', 'type' => 'Hotel', 'price_per_night' => 12000]);

        $premium = StayBudget::apply(collect([$inn, $hotel]), 'Premium');
        $this->assertSame(['Hotel'], $premium['stays']->pluck('name')->all(), 'Mid-range before Budget-Friendly');
        $this->assertTrue($premium['below_band']);
        $this->assertFalse($premium['over_budget']);

        $mid = StayBudget::apply(collect([$inn, $grand]), 'Mid-range');
        $this->assertSame(['Inn'], $mid['stays']->pluck('name')->all(), 'cheaper than asked, not dearer');
        $this->assertTrue($mid['below_band']);
    }

    public function test_a_budget_friendly_traveller_is_not_given_the_nearer_expensive_hotel(): void
    {
        $stops = [$this->stop('Stop A', 7.07, 125.60), $this->stop('Stop B', 7.08, 125.61)];
        $near = $this->stay('Near Premium Hotel', 7.075, 125.605, 7200);
        $far = $this->stay('Farther Budget Inn', 7.12, 125.64, 1900);

        $this->assertSame($far->id, $this->invokePrivate('pickAccommodation', [$stops, $this->preference('Budget-Friendly')])['listing']->id);
        $this->assertSame($near->id, $this->invokePrivate('pickAccommodation', [$stops, $this->preference('Premium')])['listing']->id, 'the nearest Premium stay wins for Premium');
    }

    public function test_a_premium_traveller_is_given_a_premium_stay_not_the_nearer_cheap_inn(): void
    {
        $stops = [$this->stop('Stop A', 7.07, 125.60), $this->stop('Stop B', 7.08, 125.61)];
        $inn = $this->stay('Nearer Budget Inn', 7.075, 125.605, 1500);
        $hotel = $this->stay('Mid Hotel', 7.09, 125.62, 4000);
        $grand = $this->stay('Farther Grand Hotel', 7.12, 125.64, 9000);

        $this->assertSame($grand->id, $this->invokePrivate('pickAccommodation', [$stops, $this->preference('Premium')])['listing']->id);
        $this->assertSame($hotel->id, $this->invokePrivate('pickAccommodation', [$stops, $this->preference('Mid-range')])['listing']->id);
        $this->assertSame($inn->id, $this->invokePrivate('pickAccommodation', [$stops, $this->preference('Budget-Friendly')])['listing']->id);
    }

    public function test_when_nothing_fits_the_cheapest_stay_is_offered_instead_of_none(): void
    {
        $stops = [$this->stop('Stop A', 7.07, 125.60)];
        $this->stay('Pricey', 7.071, 125.601, 9000);
        $cheaper = $this->stay('Less Pricey', 7.2, 125.7, 7100);

        $pick = $this->invokePrivate('pickAccommodation', [$stops, $this->preference('Budget-Friendly')]);

        $this->assertSame($cheaper->id, $pick['listing']->id);
    }

    public function test_the_nights_of_a_trip_are_offered_only_stays_that_fit(): void
    {
        $cheap = $this->stay('Budget Inn', 7.07, 125.60, 1700);
        $this->stay('Grand Hotel', 7.071, 125.601, 7000);

        $byNight = $this->invokePrivate('eligibleStays', [$this->preference('Budget-Friendly'), 2]);

        foreach ([1, 2] as $night) {
            $this->assertSame([$cheap->id], $byNight[$night]->pluck('id')->all());
        }
    }

    public function test_the_plan_says_so_when_a_night_is_above_the_budget(): void
    {
        $dear = $this->stay('Grand Hotel', 7.07, 125.60, 7000);
        $final = ['stays' => [1 => $dear->id], 'placed' => []];

        $notices = $this->invokePrivate('stayNotices', [$final, [], 2, 'near', null, $this->preference('Budget-Friendly')]);

        $this->assertContains('stay_over_budget', array_column($notices, 'type'));
        $over = collect($notices)->firstWhere('type', 'stay_over_budget');
        $this->assertSame(1, $over['night']);
        $this->assertSame('Grand Hotel', $over['name']);
        $this->assertSame(2500, $over['limit']);
        $this->assertSame(7000, $over['nightly_from']);

        $premium = $this->invokePrivate('stayNotices', [$final, [], 2, 'near', null, $this->preference('Premium')]);
        $this->assertNotContains('stay_over_budget', array_column($premium, 'type'));
        $this->assertNotContains('stay_below_budget', array_column($premium, 'type'), '7,000 a night is Premium');
    }

    public function test_the_plan_says_so_when_a_night_is_below_the_chosen_band(): void
    {
        $mid = $this->stay('Mid Hotel', 7.07, 125.60, 4000);
        $final = ['stays' => [1 => $mid->id, 2 => $mid->id], 'placed' => []];

        $notices = collect($this->invokePrivate('stayNotices', [$final, [], 3, 'near', null, $this->preference('Premium')]));

        $below = $notices->where('type', 'stay_below_budget')->values();
        $this->assertCount(2, $below);
        $this->assertSame('Mid Hotel', $below[0]['name']);
        $this->assertSame('₱7,000 and up', $below[0]['band']);
        $this->assertSame(4000, $below[0]['nightly_from']);
        $this->assertNotContains('stay_over_budget', $notices->pluck('type')->all());

        $this->assertSame([], $this->invokePrivate('stayNotices', [$final, [], 3, 'near', null, $this->preference('Mid-range')]), 'in band: nothing to say');
    }
}
