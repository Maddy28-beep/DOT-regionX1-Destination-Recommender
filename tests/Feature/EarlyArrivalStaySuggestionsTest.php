<?php

namespace Tests\Feature;

use App\Http\Controllers\TripPlannerController;
use App\Models\Accommodation;
use App\Models\AccreditationRecord;
use App\Models\Advisory;
use App\Models\Destination;
use App\Models\Itinerary;
use App\Models\Region;
use App\Models\TouristPreference;
use App\Services\Recommendation\Suggestions\EarlyArrivalStaySuggestions;
use App\Services\Recommendation\Itinerary\ItineraryGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class EarlyArrivalStaySuggestionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-27 10:00:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function preference(array $extra = []): TouristPreference
    {
        return TouristPreference::create($extra + ['travel_days' => 2, 'travel_type' => 'Solo', 'budget' => 'Mid-range',
            'accommodation_pref' => 'Any', 'distance_pref' => 'moderate', 'start_date' => '2026-12-01',
            'arrival_time' => '02:00', 'origin_lat' => 7.13, 'origin_lng' => 125.645]);
    }

    private function stay(array $extra = []): Accommodation
    {
        return Accommodation::create($extra + ['slug' => 'red-planet-davao', 'name' => 'Red Planet Davao',
            'location' => 'Bajada, Davao City', 'region_id' => Region::firstOrCreate(['name' => 'Davao City'])->id,
            'type' => 'Hotel', 'is_accredited' => true, 'operating_status' => 'open',
            'latitude' => 7.0988201, 'longitude' => 125.6229812, 'price_tier' => 'Mid-range']);
    }

    public function test_the_nearest_hotels_are_suggested_and_only_a_recorded_24_hour_desk_is_marked_as_one(): void
    {
        $pref = $this->preference();   // starts at 7.13, 125.645
        $recorded = $this->stay();     // Red Planet: the 24-hour desk is on record, about 4 km away
        $nearest = $this->stay(['slug' => 'unknown-desk', 'name' => 'Unknown Desk Hotel', 'latitude' => 7.131, 'longitude' => 125.646]);
        $next = $this->stay(['slug' => 'second-unknown', 'name' => 'Second Unknown Inn', 'latitude' => 7.14, 'longitude' => 125.65]);
        $this->stay(['slug' => 'too-far', 'name' => 'Too Far Resort', 'latitude' => 6.6, 'longitude' => 125.4]);
        $before = Accommodation::all()->toArray();

        $result = app(EarlyArrivalStaySuggestions::class)->forPreference($pref);

        // The recorded desk first, then the nearest others, nearest first; nothing beyond the short ride.
        $this->assertSame([$recorded->id, $nearest->id, $next->id], $result['stays']->pluck('stay.id')->all());
        $this->assertNotNull($result['stays'][0]['evidence']);
        $this->assertNull($result['stays'][1]['evidence']);
        $this->assertNull($result['stays'][2]['evidence']);
        $this->assertSame('Mon, 30 Nov 2026', $result['previous_night']);
        $this->assertSame('Tue, 1 Dec 2026', $result['arrival_date']);
        $this->assertGreaterThan(0, $result['stays'][0]['km']);
        $this->assertSame($before, Accommodation::all()->toArray());
    }

    public function test_previous_night_covers_year_boundary_and_unknown_date_is_not_invented(): void
    {
        $service = app(EarlyArrivalStaySuggestions::class);
        $result = $service->forPreference($this->preference(['start_date' => '2027-01-01']));
        $this->assertSame('Thu, 31 Dec 2026', $result['previous_night']);
        $result = $service->forPreference($this->preference(['start_date' => null]));
        $this->assertNull($result['previous_night']);
    }

    public function test_daytime_arrival_or_missing_location_does_not_invent_suggestions(): void
    {
        $this->stay();
        $service = app(EarlyArrivalStaySuggestions::class);
        foreach (['06:00', '09:00', null] as $time) {
            $this->assertNull($service->forPreference($this->preference(['arrival_time' => $time])));
        }
        // An unreadable time cannot be saved in a TIME column (PostgreSQL refuses it), so it is given as the scheduled arrival.
        $this->assertNull($service->forPreference($this->preference(), '99:00'));
        $result = $service->forPreference($this->preference(['origin_lat' => null, 'origin_lng' => null]));
        $this->assertFalse($result['origin_known']);
        $this->assertCount(0, $result['stays']);
    }

    public function test_a_saved_itinerary_uses_its_scheduled_arrival_clock(): void
    {
        $pref = $this->preference(['arrival_time' => '09:00']);
        $result = app(EarlyArrivalStaySuggestions::class)->forPreference($pref, '02:15:00');
        $this->assertSame('2:15 AM', $result['arrival']);
        $this->assertNull(app(EarlyArrivalStaySuggestions::class)->forPreference($pref, '08:00:00'));
    }

    public function test_closed_archived_unpublished_distant_or_renamed_properties_are_excluded(): void
    {
        $pref = $this->preference();
        $stay = $this->stay();
        foreach ([['operating_status' => 'closed'], ['archived_at' => now()], ['is_accredited' => false],
            ['latitude' => 6.1, 'longitude' => 125.2], ['latitude' => null],
            ['price_per_night' => null, 'price_per_day' => 400]] as $changes) {
            $snapshot = $stay->getAttributes();
            $stay->forceFill($changes)->save();
            $this->assertCount(0, app(EarlyArrivalStaySuggestions::class)->forPreference($pref)['stays']);
            $stay->setRawAttributes($snapshot)->save();
            $stay->refresh();
        }
    }

    public function test_a_closing_advisory_on_the_previous_night_excludes_the_hotel(): void
    {
        $pref = $this->preference();
        $stay = $this->stay();
        Advisory::create(['title' => 'Night closure', 'message' => 'Closed for repairs', 'severity' => 'danger',
            'listing_kind' => $stay->advisoryKind(), 'listing_id' => $stay->id,
            'starts_at' => '2026-11-30', 'ends_at' => '2026-11-30']);
        $this->assertCount(0, app(EarlyArrivalStaySuggestions::class)->forPreference($pref)['stays']);
    }

    public function test_stale_or_unconfirmed_reception_facts_are_never_promoted(): void
    {
        $pref = $this->preference();
        $this->stay();
        $facts = json_decode(file_get_contents(database_path('data/early-arrival-accommodation-evidence.json')), true);
        foreach ([['checked_on' => '2025-01-01'], ['checked_on' => '2027-01-01'], ['reception' => 'not_confirmed'], ['sources' => []]] as $bad) {
            $service = new EarlyArrivalStaySuggestions([array_replace($facts[0], $bad)]);
            $stays = $service->forPreference($pref)['stays'];
            // The hotel is still near and accredited, so it is listed; what it never gets is the 24-hour claim.
            $this->assertCount(1, $stays);
            $this->assertNull($stays[0]['evidence']);
        }
    }

    public function test_a_renamed_property_keeps_its_place_in_the_list_without_the_recorded_fact(): void
    {
        $pref = $this->preference();
        $this->stay(['name' => 'Different Property']);

        $stays = app(EarlyArrivalStaySuggestions::class)->forPreference($pref)['stays'];

        $this->assertCount(1, $stays);
        $this->assertNull($stays[0]['evidence'], 'the fact was checked for another name');
    }

    public function test_a_resort_across_the_water_is_not_suggested_for_an_arrival_before_dawn(): void
    {
        $samal = Region::create(['name' => 'Island Garden City of Samal']);
        $ashore = $this->stay(['slug' => 'city-hotel', 'name' => 'City Hotel', 'latitude' => 7.14, 'longitude' => 125.65]);
        // Straight-line it is nearer than the city hotel, but it is a ferry away.
        $island = $this->stay(['slug' => 'island-resort', 'name' => 'Island Resort', 'region_id' => $samal->id, 'latitude' => 7.1301, 'longitude' => 125.70]);
        $kaputian = $this->stay(['slug' => 'kaputian-resort', 'name' => 'Kaputian Resort', 'region_id' => $samal->id, 'latitude' => 7.01, 'longitude' => 125.78]);

        $fromTheAirport = app(EarlyArrivalStaySuggestions::class)->forPreference($this->preference());
        $this->assertNotContains($island->id, $fromTheAirport['stays']->pluck('stay.id')->all());
        $this->assertContains($ashore->id, $fromTheAirport['stays']->pluck('stay.id')->all());

        // A traveller who starts on the island can be offered its hotels.
        $fromTheIsland = app(EarlyArrivalStaySuggestions::class)->forPreference($this->preference(['origin_lat' => 7.0, 'origin_lng' => 125.78]));
        $this->assertContains($kaputian->id, $fromTheIsland['stays']->pluck('stay.id')->all());
    }

    public function test_the_panel_leads_with_what_to_do_and_lists_at_most_three_hotels_with_a_way_to_ask(): void
    {
        $pref = $this->preference();
        $this->stay();
        foreach ([['a-inn', 'A Inn', 7.131], ['b-inn', 'B Inn', 7.132], ['c-inn', 'C Inn', 7.133], ['d-inn', 'D Inn', 7.134]] as [$slug, $name, $lat]) {
            $this->stay(['slug' => $slug, 'name' => $name, 'latitude' => $lat, 'longitude' => 125.646, 'website_url' => 'https://'.$slug.'.example.com/']);
        }
        $trip = Itinerary::create(['preference_id' => $pref->id, 'total_days' => 2]);
        $trip->items()->create(['day_number' => 1, 'sort_order' => 1, 'slot' => 'Morning', 'kind' => 'baseline', 'title' => 'Arrival', 'starts_at' => '02:00:00']);
        $trip->items()->create(['day_number' => 1, 'sort_order' => 2, 'slot' => 'Morning', 'kind' => 'free', 'title' => 'Free time until 8:00 AM', 'starts_at' => '02:00:00', 'ends_at' => '08:00:00']);

        $html = $this->withSession([TripPlannerController::PREFERENCE_KEY => $pref->id, TripPlannerController::ITINERARY_KEY => $trip->id])
            ->get(route('plan.itinerary'))->assertOk()->getContent();

        // The advice to book the night before comes before the first hotel.
        $this->assertLessThan(strpos($html, 'early-arrival-stays__hotel'), strpos($html, 'Book the previous night'));
        // The recorded 24-hour desk first, then the nearest others: three in all, not four.
        $this->assertSame(3, substr_count($html, 'class="early-arrival-stays__hotel"'));
        $this->assertStringContainsString('3 hotels near your starting point', $html);
        $this->assertStringNotContainsString('D Inn', $html);
        // A hotel with a page of its own can be asked directly; one whose desk is on record says "Contact".
        $this->assertStringContainsString('Ask the hotel', $html);
        $this->assertStringContainsString('href="https://a-inn.example.com/"', $html);
        $this->assertStringContainsString('>Contact<', $html);
    }

    public function test_the_park_inn_listing_is_not_used_as_evidence_until_the_hotel_confirms(): void
    {
        $facts = json_decode(file_get_contents(database_path('data/early-arrival-accommodation-evidence.json')), true);
        $parkInn = collect($facts)->firstWhere('slug', 'park-inn-by-radisson-davao');

        $this->assertNotNull($parkInn);
        $this->assertNotSame('24_hour_front_desk', $parkInn['reception'], 'only a third-party listing says so');
    }

    public function test_the_hotel_the_planner_picks_for_the_night_does_not_depend_on_the_arrival_hour(): void
    {
        $region = Region::firstOrCreate(['name' => 'Davao City'])->id;
        foreach ([0, 0.012, 0.024, 0.036, 0.048, 0.06] as $i => $dl) {
            Destination::create(['slug' => 'stop-'.$i, 'name' => 'Stop '.$i, 'location' => 'Davao City', 'region_id' => $region,
                'type' => 'Nature & Leisure', 'is_accredited' => true, 'rating' => 4.8 - $i * 0.1, 'review_count' => 20,
                'price_tier' => 'Mid-range', 'latitude' => 7.17 + $dl, 'longitude' => 125.66]);
        }
        foreach ([['close-hotel', 'Close Hotel', 7.2, 125.662], ['red-planet-davao', 'Red Planet Davao', 7.0988201, 125.6229812]] as [$slug, $name, $lat, $lng]) {
            $stay = $this->stay(['slug' => $slug, 'name' => $name, 'latitude' => $lat, 'longitude' => $lng, 'rating' => 4.0, 'review_count' => 10]);
            AccreditationRecord::create(['listing_kind' => 'accommodation', 'listing_id' => $stay->id, 'accreditation_number' => 'DOT-T-'.$stay->id,
                'issue_date' => '2024-01-01', 'expiration_date' => '2028-01-01', 'status' => 'Active']);
        }

        $nights = function (string $arrival) {
            $pref = $this->preference(['travel_days' => 3, 'arrival_time' => $arrival, 'purpose' => null, 'travel_purpose' => 'Leisure',
                'visitor_type' => 'First-time Visitor', 'place_of_origin' => 'Davao City', 'origin_label' => 'Airport']);
            $trip = app(ItineraryGenerationService::class)->generate($pref->load('activities', 'amenities'));

            return $trip->items()->where('kind', 'overnight')->whereNotNull('accommodation_id')->orderBy('day_number')->pluck('accommodation_id')->all();
        };

        // The advice is advice: a 2 AM arrival sleeps where a 9 AM arrival would, even though Red Planet is the one on record.
        $this->assertSame($nights('09:00'), $nights('02:00'));
    }

    public function test_the_page_says_where_the_first_night_is_when_it_is_not_one_of_the_suggested_hotels(): void
    {
        $pref = $this->preference();
        $this->stay();
        $other = $this->stay(['slug' => 'beach-resort', 'name' => 'Island Beach Resort', 'latitude' => 7.4, 'longitude' => 125.9]);
        $trip = Itinerary::create(['preference_id' => $pref->id, 'total_days' => 2]);
        $trip->items()->create(['day_number' => 1, 'sort_order' => 1, 'slot' => 'Morning', 'kind' => 'baseline', 'title' => 'Arrival', 'starts_at' => '02:00:00']);
        $trip->items()->create(['day_number' => 1, 'sort_order' => 2, 'slot' => 'Morning', 'kind' => 'free', 'title' => 'Free time until 8:00 AM', 'starts_at' => '02:00:00', 'ends_at' => '08:00:00']);
        $trip->items()->create(['day_number' => 1, 'sort_order' => 3, 'slot' => 'Evening', 'kind' => 'overnight', 'title' => 'Overnight stay', 'accommodation_id' => $other->id, 'starts_at' => '20:00:00']);

        $this->withSession([TripPlannerController::PREFERENCE_KEY => $pref->id, TripPlannerController::ITINERARY_KEY => $trip->id])
            ->get(route('plan.itinerary'))->assertOk()
            ->assertSee('Your stay for the night of Day 1 is Island Beach Resort.')
            ->assertDontSee('Also your stay tonight');
    }

    public function test_page_explains_previous_night_and_preserves_the_saved_plan(): void
    {
        $pref = $this->preference();
        $this->stay();
        $trip = Itinerary::create(['preference_id' => $pref->id, 'total_days' => 2]);
        $trip->items()->create(['day_number' => 1, 'sort_order' => 1, 'slot' => 'Morning', 'kind' => 'baseline',
            'title' => 'Arrival', 'starts_at' => '02:00:00']);
        $trip->items()->create(['day_number' => 1, 'sort_order' => 2, 'slot' => 'Morning', 'kind' => 'free',
            'title' => 'Free time until 8:00 AM', 'starts_at' => '02:00:00', 'ends_at' => '08:00:00']);
        $before = $trip->items()->get()->toArray();
        $page = $this->withSession([TripPlannerController::PREFERENCE_KEY => $pref->id, TripPlannerController::ITINERARY_KEY => $trip->id])
            ->get(route('plan.itinerary'))->assertOk();
        $page->assertSee('Rest before exploring')->assertSee('Mon, 30 Nov 2026')
            ->assertSee('24-hour front desk does not guarantee early room access')
            ->assertSee('nothing is booked or added to your itinerary')
            ->assertSee('Hotel&#039;s own booking site', false);
        $dom = new \DOMDocument();
        @$dom->loadHTML($page->getContent());
        $xpath = new \DOMXPath($dom);
        $this->assertSame(1, $xpath->query('//*[contains(concat(" ",normalize-space(@class)," ")," tl-row--free ")]//*[@data-early-arrival-stays]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-hotel-panel]')->length, 'One copy of the sourced options, moved rather than duplicated on phones.');
        $this->assertSame(1, $xpath->query('//dialog[@data-hotel-sheet]')->length);
        $this->assertSame($before, $trip->items()->get()->toArray());
        $this->assertSame('02:00:00', $trip->items()->first()->starts_at);
    }

    public function test_hotels_do_not_create_a_rest_row_or_attach_to_evening_free_time(): void
    {
        $pref = $this->preference();
        $this->stay();
        $trip = Itinerary::create(['preference_id' => $pref->id, 'total_days' => 2]);
        $trip->items()->create(['day_number' => 1, 'sort_order' => 1, 'slot' => 'Morning', 'kind' => 'baseline',
            'title' => 'Arrival', 'starts_at' => '02:00:00']);
        $trip->items()->create(['day_number' => 1, 'sort_order' => 2, 'slot' => 'Evening', 'kind' => 'free',
            'title' => 'Free time before dinner', 'starts_at' => '17:00:00', 'ends_at' => '18:00:00']);
        $before = $trip->items()->get()->toArray();
        $this->withSession([TripPlannerController::PREFERENCE_KEY => $pref->id, TripPlannerController::ITINERARY_KEY => $trip->id])
            ->get(route('plan.itinerary'))->assertOk()->assertDontSee('data-early-arrival-stays', false);
        $this->assertSame($before, $trip->items()->get()->toArray());
    }
}
