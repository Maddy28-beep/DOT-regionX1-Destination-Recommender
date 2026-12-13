<?php

namespace Tests\Feature;

use App\Models\AccreditationRecord;
use App\Models\Accommodation;
use App\Models\Destination;
use App\Models\Itinerary;
use App\Models\ListingPhoto;
use App\Models\Package;
use App\Models\Region;
use App\Models\Restaurant;
use App\Models\TourOperator;
use App\Models\TouristPreference;
use App\Services\Packages\PackageTimeline;
use App\Support\SampleData;
use App\Support\TourPackageCatalogue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Tour packages with timed stops: the page, the date and group form, the itinerary it makes, comparing, and the command that
 * completes the five sample packages and adds ten more.
 */
class TourPackageTripTest extends TestCase
{
    use RefreshDatabase;

    private function region(string $name = 'Davao City'): Region
    {
        return Region::firstOrCreate(['name' => $name]);
    }

    private function place(string $slug, float $lat, float $lng, array $extra = []): Destination
    {
        return Destination::create($extra + [
            'slug' => $slug, 'name' => str($slug)->replace('-', ' ')->title()->toString(), 'location' => 'Davao City', 'region_id' => $this->region()->id,
            'type' => 'Nature & Leisure', 'is_accredited' => true, 'rating' => 0, 'review_count' => 0, 'latitude' => $lat, 'longitude' => $lng, 'hours' => '8:00 AM-5:00 PM',
        ]);
    }

    private function package(array $extra = []): Package
    {
        return Package::create($extra + [
            'slug' => 'two-stop-trip', 'name' => 'Two Stop Trip', 'location' => 'Davao City', 'region_id' => $this->region()->id, 'is_accredited' => true,
            'rating' => 0, 'review_count' => 0, 'price_tier' => 'Mid-range', 'price_per_pax' => 1500, 'duration_days' => 1, 'duration_label' => '1 Day',
            'meeting_point' => 'City Hall', 'latitude' => 7.06, 'longitude' => 125.60, 'group_min' => 2, 'group_max' => 6,
            'not_included' => ['Dinner'], 'what_to_bring' => ['Umbrella'],
        ]);
    }

    private function packageWithStops(): Package
    {
        $package = $this->package();
        $day = $package->itineraryDays()->create(['day_number' => 1, 'title' => 'Two parks', 'description' => null]);
        $first = $this->place('first-park', 7.10, 125.60);
        $second = $this->place('second-park', 7.20, 125.60);
        $day->stops()->create(['sort_order' => 0, 'kind' => 'baseline', 'starts_at' => '08:00', 'ends_at' => '08:15', 'title' => 'Meet at City Hall']);
        $day->stops()->create(['sort_order' => 1, 'kind' => 'activity', 'starts_at' => '09:00', 'ends_at' => '10:00', 'title' => 'Garden walk', 'destination_id' => $first->id]);
        $day->stops()->create(['sort_order' => 2, 'kind' => 'activity', 'starts_at' => '11:00', 'ends_at' => '12:00', 'title' => 'Picnic', 'destination_id' => $second->id]);
        $day->stops()->create(['sort_order' => 3, 'kind' => 'departure', 'starts_at' => '13:00', 'title' => 'Back at City Hall']);

        return $package;
    }

    private function go(Package $package, array $data = [])
    {
        return $this->post(route('packages.plan-with', $package), $data + ['start_date' => now('Asia/Manila')->addWeek()->toDateString(), 'people' => 2]);
    }

    public function test_the_page_shows_the_times_the_places_and_what_to_know_before_going(): void
    {
        $this->get(route('packages.show', $this->packageWithStops()))->assertOk()
            ->assertSee('9:00 AM')->assertSee('Garden walk')->assertSee(route('destinations.show', 'first-park'), false)
            ->assertSee('Not included')->assertSee('Dinner')->assertSee('What to bring')->assertSee('Umbrella')
            ->assertSee('City Hall')->assertSee('2 to 6 people')
            ->assertSee('data-package-map', false)->assertSee('name="start_date"', false)->assertSee('&#8369;3,000', false);
    }

    public function test_the_trip_has_the_chosen_date_the_group_total_and_the_timed_places(): void
    {
        $date = now('Asia/Manila')->addDays(10)->toDateString();
        $this->go($this->packageWithStops(), ['start_date' => $date, 'people' => 4])->assertRedirect(route('plan.itinerary'));

        $itinerary = Itinerary::sole();
        $this->assertSame('6000.00', (string) $itinerary->est_budget_total);
        $this->assertSame(4, (int) $itinerary->est_party_size);
        $this->assertSame($date, TouristPreference::sole()->start_date->toDateString());

        $this->assertSame(['baseline', 'travel', 'activity', 'travel', 'activity', 'travel', 'departure'], $itinerary->items()->orderBy('sort_order')->pluck('kind')->all());
        $walk = $itinerary->items()->where('title', 'Garden walk')->sole();
        $this->assertSame('first-park', $walk->destination->slug);
        $this->assertStringStartsWith('09:00', (string) $walk->starts_at);
        $this->assertGreaterThan(0, (float) $itinerary->items()->where('kind', 'travel')->first()->distance_km);

        $this->get(route('plan.itinerary'))->assertOk()
            ->assertSee('Meet at City Hall')->assertSee('First Park')->assertSee('Second Park')->assertSee('4 people')->assertSee('&#8369;6,000', false)
            ->assertSee('itinDayMap', false)->assertDontSee('Why this pick?');
        $this->get(route('plan.itinerary.calendar'))->assertOk()->assertSee('First Park')->assertSee('SUMMARY:Meet at City Hall');
    }

    private function operator(string $name, float $lat, bool $sample): TourOperator
    {
        $operator = TourOperator::create(['slug' => str($name)->slug(), 'name' => $name, 'location' => 'Davao City', 'region_id' => $this->region()->id, 'is_accredited' => true,
            'rating' => 0, 'review_count' => 0, 'latitude' => $lat, 'longitude' => 125.60, 'contact_number' => '0917 000 0000 / 082 111']);
        AccreditationRecord::create(['listing_kind' => 'tour_operator', 'listing_id' => $operator->id, 'accreditation_number' => 'N-'.$operator->id, 'status' => 'Active',
            'issue_date' => now()->subMonth(), 'expiration_date' => now()->addYear(), 'is_placeholder' => $sample]);

        return $operator;
    }

    public function test_the_trip_names_its_operator_and_lists_only_real_ones_to_call(): void
    {
        $package = $this->packageWithStops();
        $package->update(['tour_operator_id' => $this->operator('Package Owner Tours', 7.06, true)->id]);
        $this->operator('Another Sample Tours', 7.061, true);
        $this->operator('Far Real Tours', 7.50, false);
        $this->operator('Near Real Tours', 7.07, false);
        $this->operator('Boat Rides', 7.063, false)->update(['specialization' => 'Island Cruises']);
        $this->operator('Other Province Tours', 7.064, false)->update(['region_id' => $this->region('Davao del Norte')->id]);
        $this->operator('No Number Tours', 7.062, false)->update(['contact_number' => null]);

        $this->go($package);
        $page = $this->get(route('plan.itinerary'))->assertOk()
            ->assertSee('by Package Owner Tours')->assertSee('Your tour operator')->assertSeeInOrder(['Meet at', 'City Hall', '8:00 AM'])
            ->assertSee('They do not sell this package')->assertSeeInOrder(['Near Real Tours', '1.1 km from your meeting point', 'Far Real Tours', 'Other Province Tours'])->assertDontSee('Boat Rides')->assertSee('tel:09170000000', false)
            ->assertDontSee('Another Sample Tours')->assertDontSee('No Number Tours');
        $this->assertSame(1, substr_count($page->getContent(), 'tour-operators/package-owner-tours"'));
    }

    public function test_a_sample_operators_number_is_shown_but_cannot_be_tapped_and_can_be_taken_back(): void
    {
        $own = $this->operator('Highland Trails Davao', 7.06, true);
        $kept = $this->operator('Mati Surf Co', 7.06, true);
        $own->update(['contact_number' => null]);
        $package = $this->packageWithStops();
        $package->update(['tour_operator_id' => $own->id]);
        $file = 'database/data/demo-operator-numbers-2026-12-14.json';

        $this->artisan('listings:fill-demo-gaps', ['--file' => $file, '--apply' => true])->assertSuccessful();
        $number = $own->fresh()->contact_number;
        $this->assertMatchesRegularExpression('/^0902 555 \d{4}$/', $number);
        $this->assertSame('0917 000 0000 / 082 111', $kept->fresh()->contact_number, 'a number on record wins');

        $this->get(route('tour-operators.show', $own))->assertOk()->assertSee($number)->assertDontSee('tel:0902', false);
        $this->go($package);
        $this->get(route('plan.itinerary'))->assertOk()->assertSee($number)->assertDontSee('tel:0902', false);

        $this->artisan('listings:fill-demo-gaps', ['--file' => $file, '--undo' => true, '--apply' => true])->assertSuccessful();
        $this->assertNull($own->fresh()->contact_number);
    }

    public function test_a_sample_operators_empty_price_tier_is_filled_and_can_be_taken_back(): void
    {
        $file = 'database/data/demo-operator-tiers-2026-12-14.json';
        $tiers = ['Budget-Friendly', 'Mid-range', 'Premium'];
        $catalogue = json_decode(file_get_contents(base_path($file)), true)['updates'];
        $this->assertCount(5, $catalogue);
        foreach ($catalogue as $row) {
            $this->assertContains($row['fill']['price_tier'], $tiers);
        }

        $empty = $this->operator('Davao Heritage Walks', 7.06, true);
        $kept = $this->operator('Highland Trails Davao', 7.06, true);
        $kept->update(['price_tier' => 'Premium']);

        $this->artisan('listings:fill-demo-gaps', ['--file' => $file, '--apply' => true])->assertSuccessful();
        $this->assertSame('Budget-Friendly', $empty->fresh()->price_tier);
        $this->assertSame('Premium', $kept->fresh()->price_tier, 'a tier on record wins');

        $this->artisan('listings:fill-demo-gaps', ['--file' => $file, '--undo' => true, '--apply' => true])->assertSuccessful();
        $this->assertNull($empty->fresh()->price_tier);
        $this->assertSame('Premium', $kept->fresh()->price_tier);
    }

    public function test_with_no_real_operator_the_list_to_call_is_left_out(): void
    {
        $package = $this->packageWithStops();
        $package->update(['tour_operator_id' => $this->operator('Package Owner Tours', 7.06, true)->id]);

        $this->go($package);
        $this->get(route('plan.itinerary'))->assertOk()->assertSee('Your tour operator')->assertDontSee('They do not sell this package');
    }

    public function test_a_missing_past_or_far_date_and_a_wrong_group_size_are_refused(): void
    {
        $package = $this->packageWithStops();

        $this->post(route('packages.plan-with', $package))->assertSessionHasErrors(['start_date', 'people']);
        $this->go($package, ['start_date' => now('Asia/Manila')->toDateString()])->assertSessionHasErrors('start_date');
        $this->go($package, ['start_date' => now('Asia/Manila')->addYears(2)->toDateString()])->assertSessionHasErrors('start_date');
        $this->go($package, ['start_date' => 'tomorrow'])->assertSessionHasErrors('start_date');
        $this->go($package, ['people' => 1])->assertSessionHasErrors('people');
        $this->go($package, ['people' => 7])->assertSessionHasErrors('people');
        $this->assertSame(0, Itinerary::count());
    }

    public function test_a_place_that_is_no_longer_public_keeps_its_time_but_loses_its_link(): void
    {
        $package = $this->packageWithStops();
        Destination::where('slug', 'first-park')->update(['is_accredited' => false]);

        $this->get(route('packages.show', $package))->assertOk()->assertSee('Garden walk')->assertDontSee(route('destinations.show', 'first-park'), false);
        $this->go($package)->assertRedirect(route('plan.itinerary'));
        $this->assertNull(Itinerary::sole()->items()->where('title', 'Garden walk')->sole()->destination_id);
    }

    public function test_the_card_shows_a_real_photo_of_a_stop_and_names_the_place(): void
    {
        $package = $this->packageWithStops();
        ListingPhoto::create(['listing_kind' => 'package', 'listing_id' => $package->id, 'path' => 'listings/samples/packages.webp', 'category' => 'Sample image', 'is_primary' => true, 'sort_order' => 0]);
        ListingPhoto::create(['listing_kind' => 'destination', 'listing_id' => Destination::where('slug', 'first-park')->value('id'), 'path' => 'listings/first.jpg', 'category' => 'General', 'is_primary' => true, 'sort_order' => 0]);

        $this->get(route('packages.index'))->assertOk()->assertSee('listings/first.jpg', false)->assertSee('Stop: First Park')->assertDontSee('samples/packages.webp', false);

        ListingPhoto::create(['listing_kind' => 'package', 'listing_id' => $package->id, 'path' => 'listings/own.jpg', 'category' => 'General', 'is_primary' => true, 'sort_order' => 0]);
        $this->assertSame('listings/own.jpg', $package->fresh()->coverPhoto()->path, 'the operator\'s own photo always wins');
    }

    public function test_two_packages_can_be_compared_and_fewer_goes_back_to_the_list(): void
    {
        $one = $this->packageWithStops();
        $two = $this->package(['slug' => 'other-trip', 'name' => 'Other Trip', 'price_per_pax' => 900]);

        $this->get(route('packages.compare', ['p' => [$one->id, $two->id]]))->assertOk()
            ->assertSeeInOrder(['Two Stop Trip', 'Other Trip', 'Price per person', '₱1,500', '₱900'], false)->assertSee('First Park');
        $this->get(route('packages.compare', ['p' => [$one->id]]))->assertRedirect(route('packages.index'));
        $this->get(route('packages.compare', ['p' => ['x', ['y'], '999999']]))->assertRedirect(route('packages.index'));
        $two->update(['is_accredited' => false]);
        $this->get(route('packages.compare', ['p' => [$one->id, $two->id]]))->assertRedirect(route('packages.index'));
    }

    public function test_the_start_page_counts_the_packages_and_claims_nothing_untrue(): void
    {
        $this->get(route('plan.choose'))->assertOk()->assertSee('Ready-made itineraries');

        $this->package();
        $this->package(['slug' => 'other-trip', 'name' => 'Other Trip', 'price_per_pax' => 900]);

        $this->get(route('plan.choose'))->assertOk()->assertSee('2 ready-made trips')->assertSee('From &#8369;900 per person', false)
            ->assertDontSee('DOT accreditation shown')->assertDontSee('an accredited operator provides the trip');
    }

    public function test_editing_one_day_keeps_the_stops_of_the_days_that_did_not_change(): void
    {
        $package = $this->packageWithStops();
        $package->itineraryDays()->create(['day_number' => 2, 'title' => 'Old day two', 'description' => null]);

        $package->replaceDays([['title' => 'Two parks', 'description' => 'New text'], ['title' => 'New day two', 'description' => null]]);

        $days = $package->itineraryDays()->with('stops')->get();
        $this->assertSame(['Two parks', 'New day two'], $days->pluck('title')->all());
        $this->assertSame('New text', $days[0]->description);
        $this->assertCount(4, $days[0]->stops);
        $this->assertCount(0, $days[1]->stops);
    }

    /** Every place the catalogue names, each a little apart, with the five sample operators and the five packages as they were seeded. */
    private function seedForTheCommand(): void
    {
        $i = 0;
        foreach (TourPackageCatalogue::all() as $slug => $spec) {
            $region = $this->region($spec['region']);
            $operator = TourOperator::firstOrCreate(['slug' => $spec['operator']], ['name' => str($spec['operator'])->replace('-', ' ')->title()->toString(), 'location' => 'Davao City', 'region_id' => $region->id, 'is_accredited' => true, 'rating' => 0, 'review_count' => 0]);
            $this->placeholder('tour_operator', $operator->id);

            foreach (['d:'.$spec['meet'][1], ...collect($spec['days'])->flatMap(fn ($d) => collect($d['stops'])->pluck(1))->filter()] as $ref) {
                [$kind, $key] = explode(':', $ref);
                $class = ['d' => Destination::class, 'r' => Restaurant::class, 'a' => Accommodation::class][$kind];
                if (! $class::where('slug', $key)->exists()) {
                    $i++;
                    $row = ['slug' => $key, 'name' => str($key)->replace('-', ' ')->title()->toString(), 'location' => 'Davao', 'region_id' => $region->id, 'is_accredited' => true, 'rating' => 0, 'review_count' => 0, 'latitude' => 7 + $i / 500, 'longitude' => 125.5];
                    $class::create($kind === 'r' ? $row : $row + ['type' => 'Other']);
                }
            }

            if (isset($spec['before'])) {
                $package = Package::create(['slug' => $slug, 'name' => $slug, 'location' => $region->name, 'region_id' => $region->id, 'is_accredited' => true, 'rating' => 0, 'review_count' => 0, 'tour_operator_id' => $operator->id, 'description' => $spec['before']['description'], 'price_per_pax' => 1000]);
                foreach ($spec['before']['days'] as $n => [$title, $text]) {
                    $package->itineraryDays()->create(['day_number' => $n + 1, 'title' => $title, 'description' => $text]);
                }
                $this->placeholder('package', $package->id);
            }
        }
    }

    private function placeholder(string $kind, int $id): void
    {
        AccreditationRecord::firstOrCreate(['listing_kind' => $kind, 'listing_id' => $id], ['accreditation_number' => "SAMPLE-T-{$kind}-{$id}", 'status' => 'Active', 'issue_date' => '2026-01-01', 'expiration_date' => '2030-01-01', 'is_placeholder' => true]);
    }

    public function test_the_command_fills_fifteen_packages_that_all_read_as_sample_and_can_be_followed(): void
    {
        $this->seedForTheCommand();

        $this->artisan('packages:fill-tours')->assertSuccessful();
        $this->assertSame(5, Package::count(), 'a dry run writes nothing');

        $this->artisan('packages:fill-tours', ['--apply' => true])->assertSuccessful();
        $this->artisan('packages:fill-tours', ['--apply' => true])->assertSuccessful();
        $this->assertSame(15, Package::count(), 'running it again adds nothing');

        $sample = app(SampleData::class);
        $perProvince = Package::with('region')->get()->countBy('region.name');
        foreach (['Davao City', 'Island Garden City of Samal', 'Davao del Norte', 'Davao del Sur', 'Davao de Oro', 'Davao Oriental', 'Davao Occidental'] as $province) {
            $this->assertGreaterThanOrEqual(2, $perProvince[$province] ?? 0, $province);
        }

        foreach (Package::with('itineraryDays.stops', 'tourOperator')->get() as $package) {
            $this->assertTrue($sample->isSample($package), $package->name);
            $this->assertTrue($sample->isSample($package->tourOperator), $package->name);
            $this->assertStringNotContainsString('DOT-accredited', $package->description);
            $this->assertNotEmpty($package->not_included);
            $this->assertNotEmpty($package->what_to_bring);

            foreach ($package->itineraryDays as $day) {
                $free = '00:00:00';
                foreach (app(PackageTimeline::class)->day($package, $day) as $row) {
                    $this->assertGreaterThanOrEqual($free, date('H:i:s', strtotime($row['starts_at'])), "$package->name, day $day->day_number: $row[title]");
                    $free = $row['kind'] === 'travel'
                        ? date('H:i:s', strtotime($row['starts_at']) + $row['travel_max_minutes'] * 60)
                        : date('H:i:s', strtotime($row['ends_at'] ?? $row['starts_at']));
                }
            }
        }
    }

    public function test_the_command_can_be_taken_back_and_leaves_an_edited_package_alone(): void
    {
        $this->seedForTheCommand();
        $edited = Package::where('slug', 'eden-nature-park-day-adventure')->sole();
        $edited->update(['description' => 'The operator wrote this.']);
        $before = Package::where('slug', 'samal-island-hopping-day-tour')->sole()->only(['description', 'meeting_point', 'not_included', 'group_min', 'latitude']);

        $this->artisan('packages:fill-tours', ['--apply' => true]);
        $this->assertSame('The operator wrote this.', $edited->fresh()->description);
        $this->assertFalse($edited->fresh()->hasTimedStops());

        $this->artisan('packages:fill-tours', ['--undo' => true, '--apply' => true]);
        $this->assertSame(5, Package::count());
        $samal = Package::where('slug', 'samal-island-hopping-day-tour')->sole();
        $this->assertSame($before, $samal->only(array_keys($before)));
        $this->assertSame(['Island hopping day'], $samal->itineraryDays->pluck('title')->all());
        $this->assertSame(0, AccreditationRecord::where('accreditation_number', 'like', 'SAMPLE-PKG-%')->count());
    }

    public function test_the_command_never_uses_a_real_operator(): void
    {
        $this->seedForTheCommand();
        AccreditationRecord::where('listing_kind', 'tour_operator')->update(['is_placeholder' => false]);
        app(SampleData::class)->flush();

        $this->artisan('packages:fill-tours', ['--apply' => true]);

        $this->assertSame(5, Package::count());
    }

    public function test_the_catalogue_reads_plainly(): void
    {
        foreach (TourPackageCatalogue::all() as $slug => $spec) {
            $this->assertLessThanOrEqual($spec['group'][1], $spec['group'][0], $slug);
            foreach ($spec['days'] as $day) {
                foreach ($day['stops'] as $stop) {
                    $this->assertLessThanOrEqual(300, mb_strlen((string) $stop[4]));
                    $this->assertContains($stop[0], ['activity', 'meal', 'overnight']);
                }
            }
        }
    }
}
