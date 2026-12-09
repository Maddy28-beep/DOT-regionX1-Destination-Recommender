<?php

namespace Tests\Feature;

use App\Http\Controllers\TripPlannerController;
use App\Models\Destination;
use App\Models\Itinerary;
use App\Models\PreferenceActivity;
use App\Models\Region;
use App\Models\TouristPreference;
use App\Services\Chatbot\GroqChatbotClient;
use App\Services\Recommendation\Itinerary\ItineraryGenerationService;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Beta stability: the deterministic planner alone decides the days, the same answers give the same trip, no outside
 * language model is asked even when a Groq key is set, and Regenerate says what it does. Every Groq client here is a
 * scripted stand-in that only counts calls; nothing leaves the machine.
 */
class BetaDeterministicItineraryTest extends TestCase
{
    use RefreshDatabase;

    /** A Groq stand-in that counts calls. $answer receives the decoded request and returns the model's text. */
    private function fake(callable $answer, bool $configured = true): object
    {
        $fake = new class($answer, $configured) extends GroqChatbotClient {
            public int $calls = 0;

            public function __construct(private $answer, private bool $configured) {}

            public function isConfigured(): bool
            {
                return $this->configured;
            }

            public function complete(string $systemPrompt, string $userMessage, int $timeoutSeconds = 8): string
            {
                $this->calls++;

                return ($this->answer)(json_decode($userMessage, true));
            }
        };
        $this->app->instance(GroqChatbotClient::class, $fake);

        return $fake;
    }

    /** A well-formed answer that shuffles the candidates differently on every call, like a model at temperature 0.4. */
    private function shuffling(): callable
    {
        return function (array $request): string {
            $ids = array_column($request['candidates'], 'id');
            shuffle($ids);
            $days = [];
            $offset = 0;
            foreach ($request['trip']['stops_per_day'] as $i => $size) {
                $days[] = ['day' => $i + 1, 'theme' => 'Random theme '.random_int(1, 9999), 'destination_ids' => array_slice($ids, $offset, $size)];
                $offset += $size;
            }

            return json_encode(['days' => $days]);
        };
    }

    private function places(): void
    {
        $region = Region::firstOrCreate(['name' => 'Davao City']);
        foreach ([
            ['Zoo', 'Wildlife', 7.12, 125.64], ['Eagle Centre', 'Wildlife', 7.15, 125.41],
            ['Museum', 'Cultural Heritage', 7.07, 125.61], ['Old Church', 'Cultural Heritage', 7.06, 125.60],
            ['Beach One', 'Beach & Leisure', 7.15, 125.71], ['Eden Park', 'Nature & Adventure', 7.03, 125.37],
        ] as $i => [$name, $type, $lat, $lng]) {
            Destination::create([
                'slug' => str($name)->slug()->toString(), 'name' => $name, 'location' => 'Davao City', 'region_id' => $region->id,
                'type' => $type, 'is_accredited' => true, 'rating' => 4.5 - $i * 0.1, 'review_count' => 10,
                'price_tier' => 'Mid-range', 'latitude' => $lat, 'longitude' => $lng,
            ]);
        }
    }

    private function preference(): TouristPreference
    {
        $preference = TouristPreference::create([
            'travel_days' => 3, 'travel_type' => 'Couple', 'budget' => 'Mid-range', 'accommodation_pref' => 'Any',
            'distance_pref' => 'moderate', 'travel_purpose' => 'Leisure', 'visitor_type' => 'First-time Visitor',
            'place_of_origin' => 'Cebu City', 'start_date' => '2026-12-01', 'arrival_time' => '08:00',
            'origin_lat' => 7.0489, 'origin_lng' => 125.5736, 'origin_label' => 'Secret Street 99',
        ]);
        PreferenceActivity::create(['preference_id' => $preference->id, 'activity' => 'Wildlife']);

        return $preference->load('activities', 'amenities');
    }

    /** What a visitor would see of the trip: every row's day, order, kind, place and wording, plus the day names and stay. */
    private function signature(Itinerary $itinerary): array
    {
        $itinerary = $itinerary->fresh();

        return [
            'rows' => $itinerary->items()->orderBy('day_number')->orderBy('sort_order')->get()
                ->map(fn ($i) => [$i->day_number, $i->sort_order, $i->kind, $i->destination_id, $i->accommodation_id, $i->title, $i->start_time ?? null, $i->end_time ?? null, $i->distance_km ?? null])->all(),
            'themes' => $itinerary->day_themes,
            'stay_plan' => $itinerary->stay_plan,
        ];
    }

    public function test_the_same_answers_give_the_identical_trip_seven_times_even_with_a_key_and_a_shuffling_model_available(): void
    {
        $this->places();
        config(['services.groq.key' => 'test-key']);
        $fake = $this->fake($this->shuffling());
        $preference = $this->preference();

        $first = null;
        for ($run = 1; $run <= 7; $run++) {
            $signature = $this->signature(app(ItineraryGenerationService::class)->generate($preference->fresh()->load('activities', 'amenities')));
            $first ??= $signature;
            $this->assertSame($first, $signature, "run {$run} differs from run 1");
        }
        $this->assertSame(0, $fake->calls);
    }

    public function test_generating_does_not_change_the_saved_preferences(): void
    {
        $this->places();
        $preference = $this->preference();
        $before = $preference->fresh()->getAttributes();
        $activities = $preference->activities()->pluck('activity')->all();

        app(ItineraryGenerationService::class)->generate($preference);
        app(ItineraryGenerationService::class)->generate($preference->fresh()->load('activities', 'amenities'));

        $this->assertSame($before, $preference->fresh()->getAttributes());
        $this->assertSame($activities, $preference->activities()->pluck('activity')->all());
    }

    // ---- the user's flow: generate, reopen the form, change nothing, generate again --------------------------

    private function surveyPayload(): array
    {
        return [
            'travel_days' => 3, 'travel_type' => 'Solo', 'travel_purpose' => 'Leisure', 'visitor_type' => 'First-time Visitor',
            'place_of_origin' => 'Cebu City', 'budget' => 'Mid-range', 'accommodation_pref' => 'Any', 'distance_pref' => 'moderate',
            'transport_pref' => 'public', 'public_kind' => 'taxi', 'activities' => ['Wildlife', 'Cultural Heritage', 'Beach & Island'],
        ];
    }

    /** The values a browser would submit from the rendered edit form without the visitor touching anything. */
    private function submittedByUntouchedForm(string $html): array
    {
        $doc = new DOMDocument();
        @$doc->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        $xp = new DOMXPath($doc);
        $form = $xp->query('//form[contains(@action, "/plan") and not(contains(@action, "itinerary"))]')->item(0);
        $this->assertNotNull($form, 'the preferences form is on the page');

        $out = [];
        foreach ($xp->query('.//input | .//select | .//textarea', $form) as $el) {
            $name = $el->getAttribute('name');
            if ($name === '' || $name === '_token') {
                continue;
            }
            $type = strtolower($el->getAttribute('type'));
            if ($el->nodeName === 'select') {
                $selected = $xp->query('.//option[@selected]', $el)->item(0);
                $value = $selected ? $selected->getAttribute('value') : null;
            } elseif ($el->nodeName === 'textarea') {
                $value = $el->textContent;
            } elseif (in_array($type, ['radio', 'checkbox'], true)) {
                if (! $el->hasAttribute('checked')) {
                    continue;
                }
                $value = $el->getAttribute('value');
            } else {
                $value = $el->getAttribute('value');
            }
            if ($value === null) {
                continue;
            }
            if (str_ends_with($name, '[]')) {
                $out[substr($name, 0, -2)][] = $value;
            } else {
                $out[$name] = $value;
            }
        }

        return $out;
    }

    public function test_reopening_the_form_and_submitting_it_untouched_gives_the_same_preferences_and_the_same_trip(): void
    {
        $this->places();
        // Worst case for the old behaviour: key present, model free to answer differently every time.
        config(['services.groq.key' => 'test-key']);
        $this->fake($this->shuffling());

        $this->post('/plan', $this->surveyPayload())->assertRedirect(route('plan.itinerary'));
        $preferenceId = session(TripPlannerController::PREFERENCE_KEY);
        $firstItinerary = Itinerary::findOrFail(session(TripPlannerController::ITINERARY_KEY));
        $first = $this->signature($firstItinerary);
        $saved = TouristPreference::findOrFail($preferenceId);
        $savedAttributes = $saved->getAttributes();
        $savedActivities = $saved->activities()->pluck('activity')->sort()->values()->all();

        for ($run = 2; $run <= 7; $run++) {
            $form = $this->get('/plan')->assertOk()->getContent();
            $submitted = $this->submittedByUntouchedForm($form);

            // Every value the visitor entered comes back prefilled.
            $this->assertSame('3', (string) $submitted['travel_days']);
            $this->assertSame('Solo', $submitted['travel_type']);
            $this->assertSame('Mid-range', $submitted['budget']);
            $this->assertSame('Any', $submitted['accommodation_pref']);
            $this->assertSame('moderate', $submitted['distance_pref']);
            $this->assertSame('Leisure', $submitted['travel_purpose']);
            $this->assertSame('First-time Visitor', $submitted['visitor_type']);
            $this->assertSame('Cebu City', $submitted['place_of_origin']);
            $this->assertSame('public', $submitted['transport_pref'], 'a taxi trip reopens on the Public Transport card');
            $this->assertSame('taxi', $submitted['public_kind'], 'and on the Taxi choice, not the default Jeepney');
            $this->assertEqualsCanonicalizing($savedActivities, $submitted['activities']);

            $this->post('/plan', $submitted)->assertRedirect(route('plan.itinerary'));
            $itinerary = Itinerary::findOrFail(session(TripPlannerController::ITINERARY_KEY));
            $this->assertSame($first, $this->signature($itinerary), "run {$run} differs from run 1");
        }

        $after = TouristPreference::findOrFail($preferenceId);
        $this->assertSame($savedAttributes, $after->getAttributes(), 're-submitting the untouched form changes no stored answer');
        $this->assertSame($savedActivities, $after->activities()->pluck('activity')->sort()->values()->all());
    }

    // ---- Regenerate -----------------------------------------------------------------------------------

    public function test_the_itinerary_page_explains_what_regenerate_does(): void
    {
        $this->places();
        $this->post('/plan', $this->surveyPayload())->assertRedirect(route('plan.itinerary'));

        $html = $this->get('/plan/itinerary')->assertOk()->getContent();
        $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES)));

        $this->assertStringContainsString('Get a new mix of places with the same preferences.', $text);
        $this->assertStringContainsString('aria-describedby="regenerate-note"', $html);
        $this->assertStringContainsString('id="regenerate-note"', $html);
    }

    public function test_regenerate_leaves_every_chosen_setting_alone_and_only_moves_the_variation_counter(): void
    {
        $this->places();
        config(['services.groq.key' => 'test-key']);
        $fake = $this->fake($this->shuffling());
        $this->post('/plan', $this->surveyPayload())->assertRedirect(route('plan.itinerary'));
        $preferenceId = session(TripPlannerController::PREFERENCE_KEY);
        $before = TouristPreference::findOrFail($preferenceId);
        $beforeAttributes = $before->getAttributes();
        $beforeActivities = $before->activities()->pluck('activity')->sort()->values()->all();

        $this->post('/plan/itinerary/regenerate')->assertRedirect(route('plan.itinerary'));

        $after = TouristPreference::findOrFail($preferenceId);
        $afterAttributes = $after->getAttributes();
        $this->assertSame((int) $beforeAttributes['variation'] + 1, (int) $afterAttributes['variation']);
        unset($beforeAttributes['variation'], $afterAttributes['variation']);
        $this->assertSame($beforeAttributes, $afterAttributes, 'no interest, transport, budget, duration or other answer changed');
        $this->assertSame($beforeActivities, $after->activities()->pluck('activity')->sort()->values()->all());
        $this->assertSame(0, $fake->calls);
    }
}
