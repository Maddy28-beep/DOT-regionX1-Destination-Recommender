<?php

namespace App\Http\Controllers;

use App\Models\Accommodation;
use App\Models\Destination;
use App\Models\ExitSurvey;
use App\Models\ExitSurveyActivity;
use App\Models\ExitSurveyVisit;
use App\Models\Package;
use App\Models\Restaurant;
use App\Models\SouvenirCenter;
use App\Models\TourOperator;
use App\Models\TouristPreference;
use App\Services\Recommendation\ContentBased\ContentBasedRecommendationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use App\Support\Toast;

class ExitSurveyController extends Controller
{
    /** Kept in one place so the form's options and the store() validation can never drift apart. */
    public const TRAVEL_PURPOSES = [
        'Leisure', 'Business', 'Visiting Friends/Family', 'Educational', 'Medical', 'Religious/Pilgrimage', 'Other',
    ];

    /** Also reused by AdminDashboardController for the Exit Survey Insights filter dropdown. */
    public const RESIDENCY_TYPES = ['Local Resident', 'Domestic Tourist', 'Foreign Tourist'];

    public const VISITOR_TYPES = ['First-time Visitor', 'Returning Visitor', 'Davao Region Resident', 'Regular / Local'];

    public const ACTIVITIES = [
        'Beach & Island', 'Nature & Adventure', 'Cultural Heritage', 'Wildlife',
        'Food Tourism', 'Shopping & Souvenirs', 'Hiking & Trekking', 'Relaxation & Wellness',
    ];

    /** The listing kinds a tourist can actually report visiting -- deliberately narrower
     *  than the app's full morph map, which also carries 'admin' and 'establishment' for
     *  unrelated features (audit logs, accreditation) that have no place in this survey. */
    private const VISITABLE_KINDS = [
        'destination', 'accommodation', 'restaurant', 'package', 'souvenir_center', 'tour_operator',
    ];

    /** Upper bound on how many places/activities one survey can report, so a single malicious
     *  request can't trigger thousands of one-row-at-a-time inserts. */
    private const MAX_LIST_ITEMS = 50;

    /** The name of the hidden honeypot field. Not a word a browser autofills. */
    public const HONEYPOT_FIELD = 'survey_company_site';

    /** listing_kind => the group heading the tag-search picker sorts options under, in PLACE_MODELS order. */
    private const PLACE_KIND_GROUPS = [
        'destination' => 'Destinations',
        'accommodation' => 'Accommodations',
        'restaurant' => 'Restaurants',
        'package' => 'Tour Packages',
        'souvenir_center' => 'Souvenir Centers',
        'tour_operator' => 'Tour Operators',
    ];

    /**
     * Total trip spend as a picked range rather than a typed exact figure --
     * nobody remembers their trip cost to the peso, but everyone can place it
     * in a bracket, which means more people answer and answer accurately.
     * AdminDashboardController averages these using SPEND_BRACKET_MIDPOINTS,
     * the paired representative value for each key here.
     */
    public const SPEND_BRACKETS = [
        'under_10000' => '₱10,000 and below',
        '10000_20000' => '₱10,000 – ₱20,000',
        '20000_50000' => '₱20,000 – ₱50,000',
        '50000_100000' => '₱50,000 – ₱100,000',
        'over_100000' => 'Above ₱100,000',
    ];

    /** Representative peso value for each SPEND_BRACKETS key, used only to approximate an average -- never shown to a traveler. */
    public const SPEND_BRACKET_MIDPOINTS = [
        'under_10000' => 5000,
        '10000_20000' => 15000,
        '20000_50000' => 35000,
        '50000_100000' => 75000,
        'over_100000' => 125000,
    ];

    /** The kinds a survey may list as visited, and where each one lives. */
    private const PLACE_MODELS = [
        'destination' => Destination::class,
        'accommodation' => Accommodation::class,
        'restaurant' => Restaurant::class,
        'package' => Package::class,
        'souvenir_center' => SouvenirCenter::class,
        'tour_operator' => TourOperator::class,
    ];

    public function create(): View
    {
        // A trip planned in this browser that has not reached its last day: the survey waits for it (ExitSurveyWindow).
        $plan = \App\Support\ExitSurveyWindow::sessionPreference(request());
        if (! request()->boolean('test') && ! \App\Support\ExitSurveyWindow::isOpen($plan)) {
            return view('exit-survey.not-yet', ['opensOn' => \App\Support\ExitSurveyWindow::opensOn($plan)]);
        }

        $placeModels = [
            'destination' => Destination::class,
            'accommodation' => Accommodation::class,
            'restaurant' => Restaurant::class,
            'package' => Package::class,
            'souvenir_center' => SouvenirCenter::class,
            'tour_operator' => TourOperator::class,
        ];

        /*
         * One searchable list across every kind, rather than six separate
         * boxes -- a tourist does not think in database categories when
         * asked "where did you go," and a wall of six near-identical search
         * fields was a real completion-rate risk. The category still shows,
         * as a group heading the tag-search picker sorts its dropdown and
         * selected chips under (see PLACE_KIND_GROUPS and the `group` key
         * below), rather than as inline label suffix text -- a restaurant
         * and a destination can plausibly share a name, and grouping is what
         * now tells them apart instead of the suffix.
         *
         * The value stays exactly "{kind}:{id}" -- store() and every
         * downstream reader of ExitSurveyVisit (Apriori's transaction data,
         * the Trip Recap, the admin "Most Visited Places" panel) parse that
         * same format either way, so none of them needed to change.
         */
        $placeOptions = collect($placeModels)
            ->flatMap(function (string $model, string $kind) {
                $items = $this->labelDistinctly($model::publiclyVisible()->orderBy('name')->get(['id', 'name', 'location']), $kind);

                return $items->map(fn ($item) => [
                    'value' => "{$kind}:{$item->id}",
                    'label' => $item->display_label,
                    'group' => self::PLACE_KIND_GROUPS[$kind],
                ]);
            })
            ->values();

        return view('exit-survey.create', [
            'isTest' => request()->boolean('test'),
            'placeOptions' => $placeOptions,
            'selectedPlaces' => old('places_visited', []),
            'travelPurposes' => self::TRAVEL_PURPOSES,
            'activityOptions' => self::ACTIVITIES,
            'spendBrackets' => self::SPEND_BRACKETS,
            'stayAccommodations' => \App\Services\SurveyStayCapture::directory()->orderBy('name')->get(['id', 'name', 'location']),
        ]);
    }

    /**
     * Appends the location to any listing whose name is shared by another
     * listing of the same kind, so the picker itself says which one it is.
     *
     * DOT accreditation covers businesses with more than one branch (three
     * Elysia Wellness Spa locations, two Rancho Palos Verdes venues), each a
     * real, separately addressed listing a visitor can genuinely tell apart
     * -- but "Elysia Wellness Spa" listed three times with no way to
     * distinguish them left a visitor unable to say which one they actually
     * went to. A listing with a name nobody else shares is left exactly as
     * it was.
     */
    private function labelDistinctly(\Illuminate\Support\Collection $items, string $kind): \Illuminate\Support\Collection
    {
        $nameCounts = $items->countBy(fn ($item) => $item->name);

        $sampleData = app(\App\Support\SampleData::class);

        return $items->map(function ($item) use ($nameCounts, $sampleData, $kind) {
            $item->display_label = $nameCounts[$item->name] > 1 && filled($item->location)
                ? "{$item->name} ({$item->location})"
                : $item->name;
            // A sample or unverified place says so in the picker, as it does everywhere else.
            $item->display_label = $sampleData->labelledNameOf($kind, (int) $item->id, $item->display_label);

            return $item;
        });
    }

    public function store(Request $request): RedirectResponse
    {
        // Honeypot: the form carries a field no visitor can see. A script that fills every field fills it too, and
        // is thanked without anything being saved, so it learns nothing about why it was ignored.
        if ($request->filled(self::HONEYPOT_FIELD)) {
            \Illuminate\Support\Facades\Log::info('Exit survey ignored: honeypot field filled', ['ip' => $request->ip()]);

            return redirect()->route('exit-survey.create')->with(Toast::success('Thanks for your feedback', 'Your response helps DOT Region XI improve tourism services.'));
        }

        // Not before the trip it reports on: a plan in this session whose last day has not come yet is refused, so visits
        // that never happened do not reach DOT's statistics or the association rules. Trial-mode surveys are not counted.
        $plan = \App\Support\ExitSurveyWindow::sessionPreference($request);
        if (! $request->boolean('test') && ! \App\Support\ExitSurveyWindow::isOpen($plan)) {
            return redirect()->route('exit-survey.create');
        }

        $visitableKinds = implode('|', self::VISITABLE_KINDS);

        $data = $request->validate([
            'stays' => ['nullable', 'array', 'max:5'],
            'stays.*' => ['array:place,name,locality'],
            'stays.*.place' => ['nullable', 'string', 'regex:/^(accommodation:\d+|other|friends_family|day_trip)$/'],
            'stays.*.name' => ['nullable', 'string', 'max:180'],
            'stays.*.locality' => ['nullable', 'string', 'max:180'],
            'residency_type' => ['nullable', 'in:'.implode(',', self::RESIDENCY_TYPES)],
            'visitor_type' => ['nullable', 'in:'.implode(',', self::VISITOR_TYPES)],
            'origin' => ['nullable', 'string', 'max:150'],
            'travel_purpose' => ['nullable', 'in:'.implode(',', self::TRAVEL_PURPOSES)],
            'actual_days_stayed' => ['nullable', 'integer', 'min:1', 'max:365'],
            'estimated_total_spend' => ['nullable', 'in:'.implode(',', array_keys(self::SPEND_BRACKETS))],
            'places_visited' => ['nullable', 'array', 'max:'.self::MAX_LIST_ITEMS],
            'places_visited.*' => ['string', 'regex:/^('.$visitableKinds.'):\d+$/'],
            'activities' => ['nullable', 'array', 'max:'.self::MAX_LIST_ITEMS],
            'activities.*' => ['string', 'in:'.implode(',', self::ACTIVITIES)],
            'overall_rating' => ['required', 'integer', 'min:1', 'max:5'],
            'destination_relevant' => ['nullable', 'integer', 'min:1', 'max:5'],
            'itinerary_useful' => ['nullable', 'integer', 'min:1', 'max:5'],
            'attractions_quality' => ['nullable', 'integer', 'min:1', 'max:5'],
            'accommodation_rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'transport_rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'would_recommend' => ['required', 'in:Yes,No'],
            'comments' => ['nullable', 'string', 'max:500'],
            'test' => ['nullable', 'boolean'],
        ]);

        /*
         * Tie the survey to the plan it is reporting back on, when the
         * traveller still has one in this session.
         *
         * This is what turns a survey into a labelled example: the preference
         * records what they asked for and what the recommender scored against,
         * the survey records where they actually went. Without the key, the
         * DRS weights in Equation 3 can only ever be hand-set, because nothing
         * can be checked against an outcome.
         *
         * Read straight from the session rather than required: the survey is
         * open to anyone, including a traveller who never made a plan, and it
         * must keep working for them.
         *
         * Existence is checked rather than trusted: the plan a long-lived
         * session points to can since have been deleted (a re-plan, a stale
         * cookie surviving past a reseed), and without this check that stale
         * id hit the preference_id foreign key and crashed a survey that
         * otherwise had nothing wrong with it.
         */
        $isTest = $request->boolean('test');
        $token = \App\Http\Middleware\EnsureVisitorToken::get($request);
        $throttleKey = 'exit-survey:'.$token;

        // Surveys feed the analytics and the association rules, so one browser cannot flood them. Trial-mode
        // surveys (?test=1) are exempt: they are cleared automatically and never counted.
        if (! $isTest && $token !== '' && \Illuminate\Support\Facades\Cache::has($throttleKey)) {
            return back()->withInput()->withErrors(['overall_rating' => 'You already sent your feedback a little while ago. Thank you! You can answer again later.']);
        }

        $preferenceId = $request->session()->get(TripPlannerController::PREFERENCE_KEY);

        $preference = $preferenceId ? TouristPreference::find($preferenceId) : null;
        $preferenceId = $preference?->id;

        // The public survey no longer repeats the planner's profile questions. Preserve explicit
        // answers from an older open form; fill missing profile fields from this session's plan.
        foreach (\App\Services\ExitSurveyTripContext::from($preference) as $field => $value) {
            if (blank($data[$field] ?? null)) $data[$field] = $value;
        }

        // Only places that exist, and each place once.
        $places = collect($data['places_visited'] ?? [])->unique()->filter(function (string $place) {
            [$kind, $id] = explode(':', $place, 2);
            $model = self::PLACE_MODELS[$kind] ?? null;

            return $model !== null && $model::whereKey((int) $id)->exists();
        })->values()->all();

        $stays = \App\Services\SurveyStayCapture::prepare($data['stays'] ?? []);

        $survey = DB::transaction(function () use ($data, $preferenceId, $isTest, $places, $stays) {
            $survey = ExitSurvey::create(
                collect($data)->except(['places_visited', 'activities', 'test', 'stays'])
                    ->put('preference_id', $preferenceId)
                    // A trial run from /exit-survey?test=1 is kept apart from real responses.
                    ->put('data_source', $isTest ? 'test' : 'real')
                    ->all()
            );

            foreach ($stays as $stay) {
                DB::table('exit_survey_stays')->insert($stay + ['exit_survey_id' => $survey->id]);
            }

            foreach ($places as $place) {
                [$kind, $id] = explode(':', $place, 2);
                ExitSurveyVisit::create(['exit_survey_id' => $survey->id, 'listing_kind' => $kind, 'listing_id' => $id]);
            }

            foreach ($data['activities'] ?? [] as $activity) {
                ExitSurveyActivity::create(['exit_survey_id' => $survey->id, 'activity' => $activity]);
            }

            return $survey;
        });

        // Read back on the very next request by recap() -- a plain session
        // value (not flash), so refreshing or briefly navigating away from
        // the recap page doesn't lose it, the same durability the trip
        // planner already gives guest_itinerary_id.
        $request->session()->put('last_exit_survey_id', $survey->id);

        if (! $isTest && $token !== '') {
            \Illuminate\Support\Facades\Cache::put($throttleKey, 1, now()->addHours(6));
        }

        return redirect()->route('exit-survey.recap')->with(Toast::success('Thanks for your feedback', 'Your response helps DOT Region XI improve tourism services.'));
    }

    /**
     * The immediate payoff for finishing an anonymous survey: a recap of the
     * trip itself, built entirely from what was just submitted, plus a few
     * places not yet visited.
     *
     * The survey a submission actually reported visiting (ExitSurveyVisit) is
     * used rather than TouristVisit (QR check-ins): check-ins are an
     * unscoped running log per browser with no trip boundary, so "everything
     * this token ever checked into" is not reliably "this trip" -- what the
     * tourist just told the survey they visited already is.
     */
    public function recap(Request $request, ContentBasedRecommendationService $recommender): View|RedirectResponse
    {
        $surveyId = $request->session()->get('last_exit_survey_id');
        // Scopes lifted so the visitor who just submitted a trial (test) survey still sees their own recap.
        $survey = $surveyId
            ? ExitSurvey::withoutGlobalScopes()->with(['visits' => fn ($q) => $q->withoutGlobalScopes(), 'visits.listing', 'preference'])->find($surveyId)
            : null;

        if (! $survey) {
            return redirect()->route('home')
                ->with(Toast::success('Thanks for exploring Davao Region', null));
        }

        $visited = $survey->visits
            ->unique(fn ($visit) => $visit->listing_kind.':'.$visit->listing_id)
            ->map(fn ($visit) => $visit->listing)
            ->filter()
            ->values();

        $visitedDestinationIds = $visited
            ->filter(fn ($listing) => $listing instanceof Destination)
            ->pluck('id');

        $missed = collect();

        if ($survey->preference) {
            $missed = $recommender->rank($survey->preference)
                ->pluck('destination')
                ->reject(fn ($destination) => $visitedDestinationIds->contains($destination->id))
                ->take(5)
                ->values();
        }

        // No plan to personalize against, or nothing survived it -- fall back
        // to a plainly "popular" list rather than pretending it's tailored.
        if ($missed->isEmpty()) {
            $missed = Destination::publiclyVisible()
                ->whereNotIn('id', $visitedDestinationIds)
                ->orderByWeightedRating()
                ->take(5)
                ->get();
        }

        return view('exit-survey.recap', [
            'visited' => $visited,
            'daysStayed' => $survey->actual_days_stayed,
            'missed' => $missed,
            'personalized' => (bool) $survey->preference,
        ]);
    }
}
