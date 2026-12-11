<?php

namespace Tests\Feature;

use App\Http\Controllers\TripPlannerController;
use App\Models\ExitSurvey;
use App\Models\TouristPreference;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The exit survey opens on the last day of the trip planned in this browser, so a traveller cannot report visits that
 * have not happened (they would reach DOT's statistics, the association rules and the popularity score). A visitor with
 * no plan in the session can always answer.
 */
class ExitSurveyWindowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Friday 15 January 2027, 10:00 in the Philippines.
        Carbon::setTestNow(Carbon::create(2027, 1, 15, 10, 0, 0, 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A trip from 15 to 17 January 2027, held in the session as the planner holds it. */
    private function plan(): TouristPreference
    {
        return TouristPreference::create([
            'travel_days' => 3, 'travel_type' => 'Couple', 'travel_purpose' => 'Leisure', 'visitor_type' => 'First-time Visitor',
            'budget' => 'Mid-range', 'accommodation_pref' => 'Any', 'distance_pref' => 'moderate',
            'start_at' => '2027-01-15 09:00:00', 'end_at' => '2027-01-17 17:00:00',
        ]);
    }

    private function payload(): array
    {
        return ['overall_rating' => 5, 'would_recommend' => 'Yes', 'activities' => ['Beach & Island']];
    }

    public function test_the_survey_waits_for_the_last_day_of_the_trip(): void
    {
        $plan = $this->plan();

        $this->withSession([TripPlannerController::PREFERENCE_KEY => $plan->id])
            ->get(route('exit-survey.create'))->assertOk()
            ->assertSee('data-survey-not-yet', false)
            ->assertSee('Your trip has not ended yet')
            ->assertSee('Sunday, 17 January 2027')
            ->assertDontSee('data-survey-form', false);
    }

    public function test_an_answer_sent_before_the_last_day_is_not_recorded(): void
    {
        $plan = $this->plan();

        $this->withSession([TripPlannerController::PREFERENCE_KEY => $plan->id])
            ->post(route('exit-survey.store'), $this->payload())
            ->assertRedirect(route('exit-survey.create'));

        $this->assertSame(0, ExitSurvey::withoutGlobalScopes()->count());
    }

    public function test_the_survey_opens_on_the_last_day_and_is_recorded_against_the_plan(): void
    {
        $plan = $this->plan();
        Carbon::setTestNow(Carbon::create(2027, 1, 17, 8, 0, 0, 'Asia/Manila'));

        $this->withSession([TripPlannerController::PREFERENCE_KEY => $plan->id])
            ->get(route('exit-survey.create'))->assertOk()->assertSee('data-survey-form', false);

        $this->withSession([TripPlannerController::PREFERENCE_KEY => $plan->id])
            ->post(route('exit-survey.store'), $this->payload())
            ->assertRedirect(route('exit-survey.recap'));

        $this->assertSame($plan->id, ExitSurvey::withoutGlobalScopes()->sole()->preference_id);
    }

    public function test_a_visitor_with_no_plan_in_the_session_can_always_answer(): void
    {
        $this->get(route('exit-survey.create'))->assertOk()->assertSee('data-survey-form', false);

        $this->post(route('exit-survey.store'), $this->payload())->assertRedirect(route('exit-survey.recap'));

        $this->assertSame(1, ExitSurvey::withoutGlobalScopes()->count());
    }

    public function test_the_survey_pop_up_waits_for_the_last_day_of_the_trip(): void
    {
        $plan = $this->plan();

        $this->withSession([TripPlannerController::PREFERENCE_KEY => $plan->id])
            ->get(route('home'))->assertOk()
            ->assertSee('Enjoy your trip!')
            ->assertSee('data-early="2027-01-17"', false)
            ->assertSee('Your feedback survey opens on <strong>Sunday, 17 January 2027</strong>, the last day of your trip.', false)
            ->assertSee('View my itinerary')
            ->assertDontSee('How was your Davao trip?');

        Carbon::setTestNow(Carbon::create(2027, 1, 17, 8, 0, 0, 'Asia/Manila'));
        $this->withSession([TripPlannerController::PREFERENCE_KEY => $plan->id])
            ->get(route('home'))->assertOk()
            ->assertSee('How was your Davao trip?')
            ->assertDontSee('Enjoy your trip!')
            ->assertDontSee('data-early=', false);
    }

    public function test_the_survey_pop_up_is_available_to_a_visitor_with_no_plan(): void
    {
        $this->get(route('home'))->assertOk()->assertSee('How was your Davao trip?')->assertDontSee('Enjoy your trip!');
    }

    public function test_the_itinerary_tells_the_traveller_when_the_survey_opens(): void
    {
        $plan = $this->plan();
        $trip = \App\Models\Itinerary::create(['preference_id' => $plan->id, 'total_days' => 3, 'generated_at' => now()]);

        $html = $this->withSession([TripPlannerController::ITINERARY_KEY => $trip->id, TripPlannerController::PREFERENCE_KEY => $plan->id])
            ->get(route('plan.itinerary'))->assertOk()->getContent();

        $this->assertStringContainsString('data-survey-opens', $html);
        $this->assertStringContainsString('Sunday, 17 January 2027', $html);
        $this->assertStringNotContainsString('>Share feedback</a>', $html);
    }
}
