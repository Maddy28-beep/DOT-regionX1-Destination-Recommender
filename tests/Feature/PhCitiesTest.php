<?php

namespace Tests\Feature;

use App\Services\Privacy\VisitorOriginStats;
use App\Support\Geo\{PhCities, PhProvinces};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PhCitiesTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_province_has_its_places_once_and_each_name_can_be_counted(): void
    {
        $total = 0;
        foreach (array_keys(PhProvinces::all()) as $province) {
            $places = PhCities::of($province);
            $this->assertNotEmpty($places, $province);
            $this->assertSame($places, array_values(array_unique($places)), $province);
            foreach ($places as $place) {
                $this->assertSame($place, PhCities::match($province, $place));
                $this->assertNotNull(VisitorOriginStats::cleanCity($place), $place);
            }
            $total += count($places);
        }
        $this->assertSame(149 + 1493, $total);   // the PSA totals as of 30 September 2026
        $this->assertCount(82 + 1, PhProvinces::all());   // and Metro Manila
    }

    public function test_usual_ways_of_writing_a_place_give_the_listed_name(): void
    {
        foreach (['davao city', ' Davao ', 'City of Davao', 'DAVAO CITY'] as $typed) {
            $this->assertSame('Davao City', PhCities::match('Davao del Sur', $typed));
        }
        $this->assertSame('Santo Tomas', PhCities::match('Davao del Norte', 'Sto. Tomas'));
        $this->assertSame('Island Garden City of Samal', PhCities::match('Davao del Norte', 'IGACOS'));
        $this->assertSame('Parañaque City', PhCities::match('Metro Manila', 'paranaque'));
        $this->assertSame('Sawata', PhCities::match('Davao del Norte', 'San Isidro'));   // a former name, in its own province only
        $this->assertSame('San Isidro', PhCities::match('Davao Oriental', 'San Isidro'));
        $this->assertSame('Baliwag City', PhCities::match('Bulacan', 'Baliuag'));
        $this->assertNull(PhCities::match('Davao del Sur', 'Davo City'));
        $this->assertNull(PhCities::match('Cebu', 'Davao City'));
        $this->assertNull(PhCities::match('Cebu', ''));
    }

    public function test_the_origin_screen_asks_again_for_a_place_that_is_not_listed(): void
    {
        config(['features.trip_location_v2' => true]);
        $send = fn (array $origin) => $this->postJson(route('plan.origin-confirmation'), $origin);
        $ph = ['visitor_origin_country' => 'PH', 'visitor_origin_province' => 'Davao del Sur'];

        $send($ph + ['visitor_origin_city' => 'Davo City'])->assertUnprocessable()->assertJsonValidationErrors('visitor_origin_city');
        $send($ph + ['visitor_origin_city' => 'davao'])->assertOk();
        $send($ph)->assertOk();
        $send(['visitor_origin_country' => 'KR', 'visitor_origin_city' => 'Seoul'])->assertOk();
    }
}
