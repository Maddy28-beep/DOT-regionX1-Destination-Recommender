<?php

namespace Tests\Unit;

use App\Models\Destination;
use App\Models\DestinationTag;
use App\Models\PreferenceActivity;
use App\Models\TouristHealthCondition;
use App\Models\TouristHealthProfile;
use App\Models\TouristPreference;
use App\Support\HealthNeeds;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** What the optional Health & access answers do to a plan (HealthNeeds). */
class HealthNeedsTest extends TestCase
{
    private function place(string $type, array $amenities = [], array $categories = []): Destination
    {
        $place = new Destination(['type' => $type]);
        $tags = array_merge(
            array_map(fn ($v) => new DestinationTag(['kind' => 'amenity', 'value' => $v]), $amenities),
            array_map(fn ($v) => new DestinationTag(['kind' => 'category', 'value' => $v]), $categories),
        );

        return $place->setRelation('tags', collect($tags));
    }

    private function trip(array $activities = [], ?string $note = null): TouristPreference
    {
        return (new TouristPreference(['accessibility_notes' => $note]))
            ->setRelation('activities', collect(array_map(fn ($a) => new PreferenceActivity(['activity' => $a]), $activities)));
    }

    private function profile(array $conditions, bool $consent = true, ?string $other = null): TouristHealthProfile
    {
        return (new TouristHealthProfile(['consent' => $consent, 'other_text' => $other]))
            ->setRelation('conditions', collect(array_map(fn ($c) => new TouristHealthCondition(['condition' => $c]), $conditions)));
    }

    public function test_no_need_stated_means_every_place_fits(): void
    {
        $this->assertSame(1.0, HealthNeeds::similarity($this->place('Adventure & Hiking'), $this->trip(), null));
        $this->assertNull(HealthNeeds::summary(null));
    }

    public function test_conditions_without_consent_count_for_nothing(): void
    {
        $profile = $this->profile(['mobility'], consent: false);

        $this->assertSame([], HealthNeeds::conditions($profile));
        $this->assertSame(1.0, HealthNeeds::similarity($this->place('Adventure & Hiking'), $this->trip(), $profile));
        $this->assertNull(HealthNeeds::summary($profile));
    }

    public static function helpfulPlaces(): array
    {
        return [
            'ramp for limited mobility' => ['mobility', ['Accessibility Ramp']],
            'first aid for a heart condition' => ['cardiac', ['First aid on site']],
            'guided tours for vision needs' => ['vision', ['Guided Tours']],
            'playground for young children' => ['child', ['Playgrounds']],
        ];
    }

    #[DataProvider('helpfulPlaces')]
    public function test_each_condition_looks_for_its_own_helpful_amenities(string $condition, array $amenities): void
    {
        $trip = $this->trip();
        $profile = $this->profile([$condition]);

        $this->assertSame(1.0, HealthNeeds::similarity($this->place('Cultural Heritage', $amenities), $trip, $profile));
        $this->assertSame(HealthNeeds::UNRECORDED_FIT, HealthNeeds::similarity($this->place('Cultural Heritage'), $trip, $profile));
    }

    public function test_a_strenuous_place_does_not_fit_where_exertion_is_a_risk(): void
    {
        $hike = $this->place('Nature & Adventure', ['First aid on site'], ['Hiking']);

        $this->assertTrue(HealthNeeds::isStrenuous($hike));
        $this->assertSame(0.0, HealthNeeds::similarity($hike, $this->trip(), $this->profile(['cardiac'])));
        // Vision needs are not about exertion: the hike is not ruled out, it just has nothing recorded that helps.
        $this->assertSame(HealthNeeds::UNRECORDED_FIT, HealthNeeds::similarity($hike, $this->trip(), $this->profile(['vision'])));
    }

    public function test_a_sports_venue_is_judged_by_its_name(): void
    {
        foreach (['Baliok Horseback Riding Ranch' => true, 'Island Kayak Station' => true, 'Toril Golf Range' => false, 'City Swimming Complex' => false] as $name => $hard) {
            $place = $this->place('Sports & Recreation');
            $place->name = $name;
            $this->assertSame($hard, HealthNeeds::isStrenuous($place), $name);
        }
    }

    public function test_picking_hiking_yourself_keeps_hikes_in_play(): void
    {
        $hike = $this->place('Adventure & Hiking', ['First aid on site']);
        $trip = $this->trip(['Hiking & Trekking']);

        $this->assertFalse(HealthNeeds::avoidsStrenuous(['cardiac'], $trip));
        $this->assertSame(1.0, HealthNeeds::similarity($hike, $trip, $this->profile(['cardiac'])));
    }

    public function test_several_conditions_average_out(): void
    {
        $museum = $this->place('Cultural Heritage', ['Accessibility Ramp']);

        $this->assertEqualsWithDelta((1.0 + HealthNeeds::UNRECORDED_FIT) / 2, HealthNeeds::similarity($museum, $this->trip(), $this->profile(['mobility', 'child'])), 0.0001);
    }

    public function test_an_access_note_alone_asks_for_step_free_access(): void
    {
        $trip = $this->trip(note: 'uses a wheelchair');

        $this->assertSame(1.0, HealthNeeds::similarity($this->place('Cultural Heritage', ['Elevator']), $trip, null));
        $this->assertSame(HealthNeeds::UNRECORDED_FIT, HealthNeeds::similarity($this->place('Cultural Heritage'), $trip, null));
    }

    public function test_pace_and_the_itinerary_line(): void
    {
        $this->assertTrue(HealthNeeds::gentlerPace(['pregnancy']));
        $this->assertFalse(HealthNeeds::gentlerPace(['hearing', 'child']));
        $this->assertSame('limited mobility and young children', HealthNeeds::summary($this->profile(['mobility', 'child'])));
        $this->assertSame('your health and access needs', HealthNeeds::summary($this->profile([], other: 'diabetes')));
    }
}
