<?php

namespace Tests\Unit;

use App\Models\Destination;
use App\Models\TouristPreference;
use App\Support\MorningAccess;
use Carbon\Carbon;
use Tests\TestCase;

class MorningAccessTest extends TestCase
{
    private function place(?string $hours): Destination
    {
        return new Destination(['hours' => $hours]);
    }

    public function test_a_place_open_from_the_morning_counts(): void
    {
        $this->assertTrue(MorningAccess::opensInMorning($this->place('8:00 AM-5:00 PM'), Carbon::parse('2026-12-14')));
    }

    public function test_a_place_that_opens_in_the_afternoon_does_not_count(): void
    {
        $this->assertFalse(MorningAccess::opensInMorning($this->place('1:00 PM - 6:00 PM'), Carbon::parse('2026-12-14')));
    }

    public function test_hours_that_cannot_be_read_never_exclude_a_place(): void
    {
        $this->assertTrue(MorningAccess::opensInMorning($this->place(null), Carbon::parse('2026-12-14')));
        $this->assertTrue(MorningAccess::opensInMorning($this->place('by appointment'), Carbon::parse('2026-12-14')));
    }

    public function test_a_place_closed_on_that_weekday_does_not_count(): void
    {
        $monday = Carbon::parse('2026-12-14'); // a Monday
        $this->assertFalse(MorningAccess::opensInMorning($this->place('Closed Mondays'), $monday));
        $this->assertTrue(MorningAccess::opensInMorning($this->place('Closed Mondays'), $monday->copy()->addDay()));
    }

    public function test_the_first_morning_is_skipped_when_arriving_at_eleven_or_later(): void
    {
        $base = ['travel_days' => 3, 'start_date' => '2026-12-14'];

        $this->assertSame(3, MorningAccess::mornings(new TouristPreference($base + ['arrival_time' => '08:00:00'])));
        $this->assertSame(2, MorningAccess::mornings(new TouristPreference($base + ['arrival_time' => '14:30:00'])));
        $this->assertSame(0, MorningAccess::mornings(new TouristPreference(['travel_days' => 3])));
    }
}
