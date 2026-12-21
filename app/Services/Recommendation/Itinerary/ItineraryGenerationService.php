<?php

namespace App\Services\Recommendation\Itinerary;

use App\Support\Geo\SamalCrossing;
use App\Models\Accommodation;
use App\Support\AccreditationGrace;
use App\Models\Destination;
use App\Models\Itinerary;
use App\Models\TouristPreference;
use App\Support\TravelWindow;
use Illuminate\Support\Facades\DB;
use App\Services\Recommendation\ContentBased\ContentBasedRecommendationService;
use App\Services\Recommendation\Travel\TravelTimeEstimator;
use App\Services\Recommendation\ContentBased\InterestCoverage;
use App\Services\Recommendation\Apriori\AprioriService;

/**
 * AI-Driven Itinerary Generation module (manuscript Sec. 2.3.4, "AI-Driven Itinerary
 * Generation"). Combines the Content-Based Recommendation ranking, Apriori-derived
 * complementary establishments, and a heuristic rule-based sequencing step
 * (Haversine distance + Nearest Neighbor) into a day-by-day travel plan.
 *
 * Per the manuscript: "the heuristic approach does not replace the Content-Based
 * Recommendation and Apriori Algorithm... it serves as a supporting rule-based
 * algorithm that arranges the recommended destinations into a logical and
 * convenient travel sequence."
 */
class ItineraryGenerationService
{
    /** Fallback baseline when no live location is provided: Davao City center (matches "tourist's selected starting location"). */
    private const DEFAULT_ORIGIN_LAT = ContentBasedRecommendationService::DEFAULT_ORIGIN_LAT;

    private const DEFAULT_ORIGIN_LNG = ContentBasedRecommendationService::DEFAULT_ORIGIN_LNG;

    /** What to call the fallback baseline on the schedule's arrival row. */
    private const DEFAULT_ORIGIN_LABEL = 'Davao City centre';

    private const DESTINATIONS_PER_DAY = 2;

    /**
     * How far apart (slow-end journey, in minutes) two places of one Remote trip may be and still count as the same
     * neighbourhood. Davao Region's places fall into tight groups (the Mati coast, the north, the south-west): inside
     * a group the journey is at most about 150 minutes, between groups it is over 255, so a trip drawn from one group
     * is a trip of days, and a trip drawn from several is a trip of drives.
     */
    private const REMOTE_NEIGHBOURHOOD_MINUTES = 150;

    /**
     * What each hour of slow-end journey from where the traveller starts to a Remote trip's neighbourhood costs when
     * the neighbourhoods are compared, in ranking-score points, before it is adapted to the trip: the penalty per hour
     * is this times REMOTE_ORIGIN_STOP_FACTOR for the trip's number of stops, times what is left after
     * REMOTE_ORIGIN_INTEREST_RELIEF of it is taken off for a neighbourhood that fits the traveller's interests.
     *
     * Compared on score alone, a traveller starting in Mati was sent to Davao City for the score of its places, a day's
     * drive away. One fixed price does not suit every trip: low enough to leave a Davao traveller the east coast it
     * wants, it does not keep a Mati traveller's three days on the Mati coast. So the price follows the trip.
     */
    private const REMOTE_ORIGIN_PENALTY_PER_HOUR = 2.0;

    /**
     * How much of the price of getting there is waived for a neighbourhood that serves the traveller's interests: at
     * 0.85 a neighbourhood that covers every chosen interest as well as the trip needs pays 15% of the price, and one
     * that covers none pays all of it. This is why a hiking or beach traveller can still be sent to the east coast
     * while a traveller with no particular reason to travel far stays near the start.
     */
    private const REMOTE_ORIGIN_INTEREST_RELIEF = 0.85;

    /**
     * What a neighbourhood's fit counts as when the traveller chose no interest, so nothing tells one neighbourhood
     * from another: halfway.
     */
    private const REMOTE_ORIGIN_NEUTRAL_FIT = 0.5;

    /**
     * The price of getting there, by the number of stops the trip has (1, 2, ... 8, and 8 for any longer trip), as a
     * multiple of REMOTE_ORIGIN_PENALTY_PER_HOUR. A short trip has few stops to spread the journey over, so it must
     * stay close to the start; a longer one can afford a longer way to a better neighbourhood.
     */
    private const REMOTE_ORIGIN_STOP_FACTOR = [2.0, 2.0, 1.5, 1.0, 0.9, 0.8, 0.7, 0.6];

    /**
     * When each sightseeing slot opens. A slot is only offered on arrival day
     * if the traveller is on the ground before it starts -- landing at 18:00
     * and being handed a morning stop is the bug this exists to prevent.
     */
    private const SLOT_START_HOUR = [
        'Morning' => 8,
        'Afternoon' => 12,
        'Evening' => 17,
    ];

    public function __construct(
        private readonly ContentBasedRecommendationService $contentBased,
        private readonly AprioriService $apriori,
        private readonly ItineraryScheduleBuilder $schedule,
        private readonly ThemeDayGrouper $themeDays,
    ) {}

    /**
     * An itinerary belongs to the preference it was generated from, and to
     * nobody else -- the site has no traveler accounts. The row is persisted
     * (the algorithm below writes the full ranking and the day-by-day items,
     * and the view reads them back) and reached through the session.
     */
    /**
     * In demonstration mode the catalogue holds thousands of demonstration places (see docs/REGION11_DEMO_EXPANSION.md):
     * a plan then needs up to about 120 MB and several seconds, more than a small server's defaults (128 MB, 30 s) leave.
     * Only then, the request may use 256 MB and 90 seconds; ordinary visitors keep the server's own limits.
     */
    private static function roomForDemonstrationCatalogue(): void
    {
        if (! config('food_restrictions.demo_mode')) {
            return;
        }
        $raise = self::demonstrationMemoryLimit((string) ini_get('memory_limit'));
        if ($raise !== null) {
            @ini_set('memory_limit', $raise);
        }
        $time = (int) ini_get('max_execution_time');
        if ($time > 0 && $time < 90) {
            @set_time_limit(90);
        }
    }

    /** The memory limit a demonstration plan should run with, or null to keep $current (unlimited or already 256 MB or more). */
    public static function demonstrationMemoryLimit(string $current): ?string
    {
        $current = trim($current);
        if ($current === '' || $current === '-1') {
            return null;
        }
        $bytes = (int) $current * match (strtoupper(substr($current, -1))) { 'G' => 1073741824, 'M' => 1048576, 'K' => 1024, default => 1 };

        return $bytes < 256 * 1048576 ? '256M' : null;
    }

    public function generate(TouristPreference $preference, ?float $originLat = null, ?float $originLng = null, array $swaps = []): Itinerary
    {
        // Every place picked below is checked against the traveller's own dates.
        TravelWindow::set(...$preference->travelWindow());
        $this->regionNames = null;
        $this->stayMinutesMemo = [];
        $this->schedule->forgetMealProofs();
        $this->mealCoverage = app(\App\Services\Recommendation\MealCoverage::class);
        $this->mealCoverage->prepare($preference);
        self::roomForDemonstrationCatalogue();

        try {
            return $this->generateWithinWindow($preference, $originLat, $originLng, $swaps);
        } finally {
            TravelWindow::clear();
        }
    }

    private function generateWithinWindow(TouristPreference $preference, ?float $originLat, ?float $originLng, array $swaps): Itinerary
    {
        /*
         * Origin precedence: an explicitly passed position (a fresh reading
         * taken on "regenerate") beats the one saved with the preference, which
         * in turn beats the regional default. Falling straight through to the
         * default whenever no argument was passed is what used to make the
         * saved plan and every regeneration disagree about where the trip
         * started.
         */
        $saved = $preference->origin();
        $shared = ($originLat !== null && $originLng !== null) || $saved !== null;

        $originLat ??= $saved['lat'] ?? self::DEFAULT_ORIGIN_LAT;
        $originLng ??= $saved['lng'] ?? self::DEFAULT_ORIGIN_LNG;

        /*
         * The schedule names this point on its first and last rows. Prefer what
         * the traveller called it -- an address they typed or picked -- over a
         * generic phrase, so "Travel to Francisco Bangoy International Airport"
         * reads as a real instruction rather than "travel to your starting
         * point".
         */
        $origin = [
            'lat' => $originLat,
            'lng' => $originLng,
            // A typed label names the point only when it was located (see TouristPreference::startLabel()).
            'label' => ($saved !== null ? $preference->origin_label : null)
                ?: ($shared ? 'your starting point' : self::DEFAULT_ORIGIN_LABEL),
            'region' => SamalCrossing::region($originLat, $originLng, null),
        ];

        $ranked = $this->contentBased->rank($preference);
        // rank() decides this as a side effect and only exposes it on the
        // service instance for the duration of this request -- capture it
        // now so it can be persisted, or it's gone once this method returns.
        $rangeTierUsed = $this->contentBased->lastRangeTierUsed;
        $rangeWidened = $this->contentBased->lastRangeWidened;
        $rangeCapped = $this->contentBased->lastRangeCappedCount;

        if ($ranked->isEmpty()) {
            throw new \App\Exceptions\NoDestinationsAvailable();
        }

        $totalDays = max(1, (int) $preference->travel_days);

        /*
         * Several DOT-accredited destinations are different branches of the
         * same business (three Elysia Wellness Spa locations, two Rancho
         * Palos Verdes venues), imported as separate rows because they are
         * genuinely separate addresses. None of them carry their own
         * coordinates, rating, or tags, so they score identically and can
         * sweep the top of the ranking together -- which turned "visit
         * Elysia Wellness Spa" into three separate days of the same trip.
         * $ranked keeps every branch, scored honestly, for the full
         * Table 8 ranking persisted below; only the pool actually used to
         * pick and schedule stops is thinned to one (the best-scoring)
         * branch per business name.
         */
        $distinctRanked = $this->distinctByDestinationName($ranked);
        if ($swaps === [] && $this->mealCoverage->active()) {
            // A larger sightseeing catalogue must not move a restricted traveller into a neighbourhood with no
            // documented feasible lunch. Keep scores/Table 8 intact; screen the scheduling pool like other feasibility rules.
            $lunchDay = $preference->travelWindow()[0];
            $mealReady = $distinctRanked->filter(fn ($row) => $this->mealCoverage->lunchNear($row['destination'], $lunchDay));
            if ($mealReady->isNotEmpty()) {
                // The interests the traveller chose come before where the restaurants happen to be: when the places with a documented
                // lunch nearby cannot fill the trip with the chosen interests (vegan restaurants are mostly in the city, the beaches are
                // not), the other places of those interests stay in the pool, in rank order. Their meals then show the honest "no confirmed
                // restaurant near here" note and the nearest alternatives. Places outside the chosen interests still need the lunch.
                $interests = array_values(array_filter($preference->activities->pluck('activity')->all()));
                $wanted = fn (array $row) => collect($interests)->contains(fn ($interest) => \App\Services\Recommendation\ContentBased\InterestCoverage::covers($row['destination'], (string) $interest));
                $readyIds = array_flip($mealReady->pluck('destination.id')->all());
                $capacity = array_sum(array_map('count', $this->dayCapacities($preference, $totalDays)));
                $distinctRanked = ($interests !== [] && $mealReady->filter($wanted)->count() < $capacity)
                    ? $distinctRanked->filter(fn ($row) => $wanted($row) || isset($readyIds[$row['destination']->id]))->values()
                    : $mealReady->values();
            }
        }

        // Arrival day may hold fewer stops than a full day, so capacity has to
        // be summed per day rather than assumed uniform.
        $dayCapacities = $this->dayCapacities($preference, $totalDays);
        $maxStops = min($distinctRanked->count(), array_sum(array_map('count', $dayCapacities)));
        if ($preference->distance_pref === 'far') {
            $distinctRanked = $this->withinOneNeighbourhood($distinctRanked, $maxStops, $preference, $originLat, $originLng);
        } elseif ($origin['region'] === SamalCrossing::REGION) {
            $distinctRanked = $this->islandFirst($distinctRanked);
        }
        // The best places for the trip, except that an interest the traveller chose gets a stop when anything can offer one.
        $topRanked = (new InterestCoverage())->select($distinctRanked, $maxStops, $preference->activities->pluck('activity')->all());
        // Every morning of the trip gets a place that is open in it, when the ranked pool has one.
        $topRanked = $this->ensureMorningStops($topRanked, $distinctRanked, $preference);

        // Keep remaining ranked candidates until the actual day's geography is known. Global truncation can
        // otherwise discard every venue near a later night's hotel before that day is considered.
        $chosenIds = $topRanked->pluck('destination.id')->all();
        $reserve = $distinctRanked->reject(fn (array $row) => in_array($row['destination']->id, $chosenIds, true))
            ->values();
        // A wider list of the next-ranked places, used only to fill a morning or afternoon that would otherwise sit empty (see fillOpenSlots()).
        $slotPool = $distinctRanked->reject(fn (array $row) => in_array($row['destination']->id, $chosenIds, true))
            ->values();

        $sequence = $this->sequenceByNearestNeighbor($topRanked, $originLat, $originLng);

        /*
         * Similar-place swaps: stops the traveller replaced with a similar place
         * (original destination id => replacement id). The replacement takes the
         * original's position in the sequence and the schedule is built from it,
         * so every journey time, meal and Apriori pick below follows the new place
         * instead of being patched afterwards.
         */
        $swaps = $this->applicableSwaps($swaps, $sequence);
        if ($swaps !== []) {
            $replacements = Destination::whereIn('id', array_values($swaps))->get()->keyBy('id');
            foreach ($sequence as $i => $entry) {
                $replacement = $replacements->get($swaps[$entry['row']['destination']->id] ?? 0);
                if ($replacement) {
                    $sequence[$i]['row']['destination'] = $replacement;
                }
            }
        }

        // Every stay chosen for this trip, on any path, is held to the same distance from the trip's stops (see tooFarFromTrip()).
        $this->tripStops = $this->mappedStopCoordinates($sequence);
        $this->tripOrigin = isset($origin['lat'], $origin['lng']) ? ['lat' => (float) $origin['lat'], 'lng' => (float) $origin['lng'], 'region' => null] : null;

        /*
         * Theme-based days (pretrained embeddings): decide which stops share a day
         * so that a day's places are alike, within a travelling limit. The stops
         * themselves are untouched; only their grouping into days can change.
         * Returns null (plain route order kept) when any stop has no stored vector.
         */
        $routeSequence = $sequence;
        $themes = $this->themeDays->group($sequence, $dayCapacities, $origin);
        $themedSequence = ($themes !== null && $themes['sequence'] !== $routeSequence) ? $themes['sequence'] : null;
        if ($themes !== null) {
            $sequence = $themes['sequence'];
        }
        // A day must not open with a place that is shut until the afternoon while one that is open sits later in the same day.
        $sequence = $this->leadEachDayWithAnOpenPlace($sequence, $dayCapacities, $preference);

        /*
         * Apriori accommodation pick moved here, ahead of the transaction: it
         * only reads (co-visitation rules, then a catalogue query), never
         * writes, so computing it now — instead of inside the transaction
         * closure as before — is safe, and it lets the pretrained ML step
         * below see the same accommodation hint the schedule will actually
         * use, without querying for it twice.
         */
        // One stay per night, each near that day's last stop; falls back to the single trip-wide pick when there
        // is no night to plan (a one-day trip) or no mapped stay is available for the dates.
        $accommodationPick = $totalDays >= 2
            ? $this->pickStays($sequence, $dayCapacities, $preference, $origin)
            : $this->pickAccommodation($sequence, $preference);

        // On Remote trips the plain route order is judged with the stays picked for that order, not the themed order's: a night anchored
        // near a themed day's last stop says nothing about how the route order would be lived.
        $routeAccommodationPick = ($themedSequence !== null && $preference->distance_pref === 'far')
            ? ($totalDays >= 2
                ? $this->pickStays($routeSequence, $dayCapacities, $preference, $origin)
                : $this->pickAccommodation($routeSequence, $preference))
            : null;

        return DB::transaction(function () use ($routeAccommodationPick, $slotPool, $reserve, $preference, $totalDays, $ranked, $sequence, $dayCapacities, $origin, $rangeTierUsed, $rangeWidened, $rangeCapped, $accommodationPick, $swaps, $themes, $routeSequence, $themedSequence) {
            // The schedule builder keeps why it turned each place away, per build; start this trip with none.
            $this->schedule->forgetRecordedAttempts();

            $itinerary = Itinerary::create([
                'preference_id' => $preference->id,
                'total_days' => $totalDays,
                'est_party_size' => null,
                'generated_at' => now(),
                'range_tier_used' => $rangeTierUsed,
                'range_widened' => $rangeWidened,
                'range_capped_places' => $rangeCapped,
                'swaps' => $swaps !== [] ? $swaps : null,
                'day_themes' => $themes !== null ? ['days' => $themes['days'], 'summary' => $themes['summary']] : null,
            ]);

            // Table 8: full computed Destination Recommendation ranking, not just the stops used.
            // The five factors are kept alongside the combined score: they are already computed, and without them the
            // itinerary can state a ranking but not show how it was reached. Written in batches (one statement per
            // 500 rows), not one insert per place: a demonstration catalogue ranks thousands of places.
            // Each row goes through the model's casts (match_score to two decimals), exactly as create() stored it.
            $matchRows = [];
            $match = new \App\Models\ItineraryMatch();
            foreach ($ranked->values() as $index => $row) {
                $match->setRawAttributes([]);
                $matchRows[] = $match->fill([
                    'itinerary_id' => $itinerary->id,
                    'destination_id' => $row['destination']->id,
                    'rank' => $index + 1,
                    'match_score' => $row['drs'],
                    'pm' => $row['pm'],
                    'rs' => $row['rs'],
                    'ps' => $row['ps'],
                    'ds' => $row['ds'],
                    'as' => $row['as'],
                ])->getAttributes();
            }
            foreach (array_chunk($matchRows, 500) as $chunk) {
                \App\Models\ItineraryMatch::insert($chunk);
            }
            $itinerary->unsetRelation('matches');

            /*
             * The stops and their order are settled above; turning them into a
             * timed day -- journeys, meals, the night -- is the schedule
             * builder's job. Keeping that separate stops this method from
             * owning both "which places" and "at what o'clock".
             */
            // Shared by reference on purpose: settleStays() replaces the stays and builds again, and a closure that copied
            // them (an arrow function does) would build the first stays every time.
            $stays = $accommodationPick;
            $build = function (array $stops) use (&$stays, $itinerary, $preference, $dayCapacities, $origin): void {
                $this->schedule->build($itinerary, $stops, $preference, $dayCapacities, $origin, $stays);
            };

            $built = $sequence;

            if ($themedSequence === null) {
                $build($sequence);
            } else {
                /*
                 * Regrouping must never cost the traveller a stop. The schedule builder refuses a day
                 * that cannot finish by its cutoff and drops what no longer fits, and the grouper only
                 * limits total travelling, not each day's feasibility. So build the plain route order
                 * first to learn how many stops it places, then the themed order, and keep the themed
                 * plan only if it places at least as many.
                 */
                $placed = fn (): int => $itinerary->items()->whereNotNull('destination_id')->distinct()->count('destination_id');

                $themedStays = $stays;
                $routeStays = $routeAccommodationPick ?? $stays;

                $stays = $routeStays;
                $build($routeSequence);
                $routePlaced = $placed();
                $routeCost = $preference->distance_pref === 'far' ? $this->feasibilityCost($itinerary) : 0;
                $itinerary->items()->delete();
                $itinerary->unsetRelation('items');

                $stays = $themedStays;
                $build($themedSequence);
                $built = $themedSequence;
                $themedPlaced = $placed();

                // Never fewer stops than the route order. On equal stops, the plan with fewer late check-ins,
                // empty days and days over the driving ceiling wins; a tie keeps the themed plan.
                $routeWins = $themedPlaced < $routePlaced
                    || ($preference->distance_pref === 'far' && $themedPlaced === $routePlaced && $this->feasibilityCost($itinerary) > $routeCost);

                if ($routeWins) {
                    $itinerary->items()->delete();
                    $itinerary->unsetRelation('items');
                    $stays = $routeStays;
                    $build($routeSequence);
                    $built = $routeSequence;

                    $summary = $themes['summary'];
                    $summary['regrouped'] = false;
                    $summary['guard'] = true;
                    $summary['mean_similarity_after'] = $summary['mean_similarity_before'];
                    $summary['distance_after_km'] = $summary['distance_before_km'];
                    $summary['types_per_day_after'] = $summary['types_per_day_before'] ?? null;
                    $itinerary->update(['day_themes' => ['days' => [], 'summary' => $summary]]);
                }
            }

            if ($totalDays >= 2 && $this->stayMode($preference) === 'far') {
                $this->settleEmptyLastDay($itinerary, $build, $stays, $built, $reserve, $preference, $dayCapacities, $origin);
            }

            $built = $this->fillEmptyDays($itinerary, $build, $built, $reserve, $dayCapacities, $origin, $preference, $stays);

            // A day that has room for another stop but sits idle for an hour or more gets the best feasible alternative (staged by match).
            $slotNotices = [];
            $built = $this->fillOpenSlots($itinerary, $build, $built, $slotPool, $dayCapacities, $origin, $preference, $stays, $slotNotices);

            // From two days up the stay is chosen again for the stops that made it into the days (see settleStays).
            if ($totalDays >= 2) {
                $itinerary->update(['stay_plan' => $this->settleStays($itinerary, $build, $stays, $built, $sequence, $preference, $dayCapacities, $origin)]);
            } else {
                // A one-day trip has no night to settle, but a place it set out to visit and could not fit is still said so.
                $placedIds = $itinerary->items()->where('kind', 'activity')->whereNotNull('destination_id')->pluck('destination_id')->all();
                $left = $this->unplacedNotices($placedIds, $sequence, $this->schedule->recordedAttempts($built, $stays, $dayCapacities));
                if ($left !== []) {
                    $itinerary->update(['stay_plan' => [
                        'version' => 1,
                        'mode' => $this->stayMode($preference),
                        'continuity' => ['nights' => 0, 'distinct_stays' => 0, 'transfers' => 0],
                        'notices' => $left,
                        'guard' => null,
                    ]]);
                }
            }

            if ($slotNotices !== []) {
                $plan = $itinerary->stay_plan ?? ['version' => 1, 'mode' => $this->stayMode($preference), 'continuity' => ['nights' => 0, 'distinct_stays' => 0, 'transfers' => 0], 'notices' => [], 'guard' => null];
                $plan['notices'] = array_values(array_merge($plan['notices'] ?? [], $slotNotices));
                $itinerary->update(['stay_plan' => $plan]);
            }

            app(\App\Services\Recommendation\FallbackMealPlanner::class)->recover($itinerary, $preference);
            return $itinerary->load(['matches.destination', 'items.destination', 'items.accommodation']);
        });
    }

    /**
     * How infeasible a built plan is, for the Theme Guard's tie-break: late check-ins, plus days with no sightseeing
     * stop, plus days whose driving is over the daily ceiling. Lower is better.
     */
    private function feasibilityCost(Itinerary $itinerary): int
    {
        $items = $itinerary->items()->get();
        $late = $items->where('kind', 'overnight')->filter(fn ($i) => str_contains(strtolower((string) $i->title), 'late check-in'))->count();
        $byDay = $items->groupBy('day_number');
        $empty = 0;
        $over = 0;
        for ($d = 1; $d <= (int) $itinerary->total_days; $d++) {
            $rows = $byDay->get($d, collect());
            if ($rows->where('kind', 'activity')->whereNotNull('destination_id')->isEmpty()) {
                $empty++;
            }
            if ((int) $rows->where('kind', 'travel')->sum('travel_max_minutes') > ItineraryScheduleBuilder::MAX_DAILY_DRIVE_MINUTES) {
                $over++;
            }
        }

        return $late + $empty + $over;
    }

    /**
     * Puts the places of the best neighbourhood first, so the trip is drawn from one part of the region.
     *
     * A Remote trip has no distance limit, and the ranking alone does not care where the best places are: it picked a
     * stop in the north, one on the coast and one in the south-west, and the days that followed were mostly driving. The
     * neighbourhood of a place is every place within REMOTE_NEIGHBOURHOOD_MINUTES of it. The best one is the one whose
     * best places (as many as the trip has stops) add up to the most score, so the traveller's interests still decide
     * where the trip goes. Its places come first in the ranking's own order, then everything else nearest first, which
     * is what fills the trip when its neighbourhood holds too few places.
     *
     * Where the traveller starts counts too: a neighbourhood's score is reduced by originPenaltyPerHour() for every
     * hour (slow end) from the start to its centre place, and that price is lower the better the neighbourhood serves
     * the interests the traveller chose and the more stops the trip has. The radius of a neighbourhood is unchanged,
     * and no place is ruled out for being far from the start.
     *
     * Only the order changes: nothing is removed from the pool, and the interest coverage, the reserve and the rest of
     * the plan work from it as before. Places without a position cannot be placed in a neighbourhood and go last.
     *
     * @param  \Illuminate\Support\Collection<int, array{destination: Destination, drs: float}>  $ranked  best first
     * @return \Illuminate\Support\Collection<int, array{destination: Destination, drs: float}>
     */
    private function withinOneNeighbourhood(\Illuminate\Support\Collection $ranked, int $stops, TouristPreference $preference, float $originLat, float $originLng): \Illuminate\Support\Collection
    {
        $rows = $ranked->values()->all();
        // Each place's position is worked out once, not once per pair (the pairing below is every place against every other).
        $places = [];
        foreach ($rows as $row) {
            $places[$row['destination']->id] = $this->placeOf($row['destination']);
        }
        $minutes = fn (Destination $a, Destination $b): int => $this->stayMinutes($places[$a->id] ?? $this->placeOf($a), $places[$b->id] ?? $this->placeOf($b), $preference);
        $mapped = fn (array $row): bool => $row['destination']->latitude !== null && $row['destination']->longitude !== null;

        $start = ['lat' => $originLat, 'lng' => $originLng, 'region' => null];
        $interests = $preference->activities->pluck('activity')->filter()->unique()->values()->all();
        $covers = [];

        /*
         * Every place against every other grows with the square of the catalogue (3,000 candidates are 9 million
         * pairs). A journey estimate only grows with the straight-line distance, so "within the neighbourhood's
         * minutes" is the same as "within a distance" (one for legs by road, a shorter one for legs with a ferry):
         * places go into a grid of cells that wide, each is compared with its own and the surrounding cells only, and
         * a pair is compared by distance against that limit. A pair within a hair of the limit is decided by the
         * estimate itself, so the neighbourhoods are exactly the ones the full scan found.
         */
        $estimator = $this->travelEstimator ??= app(TravelTimeEstimator::class);
        $mode = $preference->transport_pref;
        $reach = [false => $estimator->reachKm(self::REMOTE_NEIGHBOURHOOD_MINUTES, false, $mode), true => $estimator->reachKm(self::REMOTE_NEIGHBOURHOOD_MINUTES, true, $mode)];
        $cellKm = max(1.0, $reach[false] + 1.0);
        $latCell = $cellKm / 110.0;   // a degree of latitude is at least 110 km, and of longitude here (under 10 degrees north) at least 105 km
        $lngCell = $cellKm / 105.0;
        $grid = [];
        foreach ($rows as $i => $row) {
            if ($mapped($row)) {
                $p = $places[$row['destination']->id];
                $grid[(int) floor($p['lat'] / $latCell)][(int) floor($p['lng'] / $lngCell)][] = $i;
            }
        }
        $near = function (array $a, array $b) use ($estimator, $reach, $mode): bool {
            $km = $this->haversineKm($a['lat'], $a['lng'], $b['lat'], $b['lng']);
            $limit = $reach[$estimator->isFerryLeg($a['region'], $b['region'])];
            if (abs($km - $limit) > 1e-6) {
                return $km < $limit;
            }

            return $estimator->estimate($km, $a['region'], $b['region'], $mode)['max_minutes'] <= self::REMOTE_NEIGHBOURHOOD_MINUTES;
        };

        // A neighbourhood's best places are its members by score, highest first, ties in ranking order: one ordering of
        // all places serves every neighbourhood, and a neighbourhood stops looking once it has as many as the trip has stops.
        $byScore = array_keys($rows);
        usort($byScore, fn (int $x, int $y) => $rows[$y]['drs'] <=> $rows[$x]['drs']);   // stable: ties keep ranking order
        $position = array_flip($byScore);

        $seed = null;
        $bestScore = -INF;
        foreach ($rows as $candidate) {
            if (! $mapped($candidate)) {
                continue;
            }
            $at = $places[$candidate['destination']->id];
            $cy = (int) floor($at['lat'] / $latCell);
            $cx = (int) floor($at['lng'] / $lngCell);
            $nearby = [];
            for ($y = $cy - 1; $y <= $cy + 1; $y++) {
                for ($x = $cx - 1; $x <= $cx + 1; $x++) {
                    foreach ($grid[$y][$x] ?? [] as $i) {
                        $nearby[] = $position[$i];
                    }
                }
            }
            sort($nearby);
            $best = [];
            foreach ($nearby as $o) {
                if (count($best) >= $stops) {
                    break;
                }
                $i = $byScore[$o];
                if ($near($at, $places[$rows[$i]['destination']->id])) {
                    $best[] = $rows[$i];
                }
            }
            $fit = $this->interestFit($best, $stops, $interests, $covers);
            $hours = $this->stayMinutes($start, $this->placeOf($candidate['destination']), $preference) / 60;
            $score = array_sum(array_column($best, 'drs')) - $this->originPenaltyPerHour($stops, $fit) * $hours;
            // Strictly greater: of equal neighbourhoods the one reached first in the ranking wins.
            if ($score > $bestScore) {
                $bestScore = $score;
                $seed = $candidate['destination'];
            }
        }

        if ($seed === null) {
            return $ranked;
        }

        $inside = [];
        $outside = [];
        foreach ($rows as $row) {
            $away = $mapped($row) ? $minutes($seed, $row['destination']) : PHP_INT_MAX;
            if ($away <= self::REMOTE_NEIGHBOURHOOD_MINUTES) {
                $inside[] = $row;
            } else {
                $outside[] = ['away' => $away, 'row' => $row];
            }
        }
        // Stable for equal distances (PHP 8 sorts are stable), so the ranking's order breaks ties.
        usort($outside, fn (array $x, array $y) => $x['away'] <=> $y['away']);

        return collect(array_merge($inside, array_column($outside, 'row')))->values();
    }

    /**
     * How well a neighbourhood's best places serve the interests the traveller chose, from 0 to 1: for each interest,
     * how many of those places cover it against half of the trip's stops (all of an interest's due when half the trip is
     * that interest), averaged over the interests. REMOTE_ORIGIN_NEUTRAL_FIT when none was chosen.
     *
     * @param  array<int, array{destination: Destination, drs: float}>  $best  the neighbourhood's best places, as many as the trip has stops
     * @param  array<int, string>  $interests
     * @param  array<string, bool>  $covers  whether a place covers an interest, kept across neighbourhoods ("<id>|<interest>")
     */
    private function interestFit(array $best, int $stops, array $interests, array &$covers): float
    {
        if ($interests === []) {
            return self::REMOTE_ORIGIN_NEUTRAL_FIT;
        }

        $due = max(1, (int) ceil($stops / 2));
        $fits = array_map(function (string $interest) use ($best, $due, &$covers): float {
            $covering = 0;
            foreach ($best as $row) {
                $key = $row['destination']->id.'|'.$interest;
                $covers[$key] ??= InterestCoverage::covers($row['destination'], $interest);
                $covering += $covers[$key] ? 1 : 0;
            }

            return min(1.0, $covering / $due);
        }, $interests);

        return array_sum($fits) / count($fits);
    }

    /** What an hour of getting to a neighbourhood costs in score points, for a trip of this many stops and a neighbourhood of this fit. */
    private function originPenaltyPerHour(int $stops, float $fit): float
    {
        $factor = self::REMOTE_ORIGIN_STOP_FACTOR[min(max(1, $stops), count(self::REMOTE_ORIGIN_STOP_FACTOR)) - 1];

        return self::REMOTE_ORIGIN_PENALTY_PER_HOUR * $factor * (1 - self::REMOTE_ORIGIN_INTEREST_RELIEF * $fit);
    }

    /** How many places beyond the trip's own are kept in reserve to fill an empty day. */
    /** Idle time (a "Free time" block) of at least this many minutes on a day with room for another stop counts as an open slot. */
    private const OPEN_SLOT_MINUTES = 60;

    /** Open days tried, and rebuilds spent in all, so filling can never slow a plan down much. */
    private const OPEN_DAYS_TRIED = 4;

    private const OPEN_REBUILDS = 14;

    private const OPEN_PER_STAGE = 6;

    /** A candidate more than this many minutes from where the day's other stops are is not tried (it could not be visited and returned from in a day). */
    private const OPEN_MAX_LEG_MINUTES = 150;

    /**
     * Preference Match thresholds for alternatives, as a share of the 1 to 5 Preference Match (the same scale the match bar on the plan
     * page uses): 75%, 60%, 45%, then the best feasible place left. Only the order in which places are tried: no score is changed.
     */
    public const ALTERNATIVE_STAGES = [0.75, 0.60, 0.45];

    /** Where this day actually is: its placed stops, its starting stay, then the preceding route, then the origin. */
    private function fillDayAnchor(Itinerary $itinerary, int $day, array $origin, ?array $stays, bool $atEnd = false): array
    {
        $rows = $itinerary->items()->where('day_number', '<=', $day)->with('destination.region', 'accommodation.region')
            ->orderBy('day_number')->orderBy('sort_order')->get();
        $today = $rows->where('day_number', $day);
        if ($atEnd) {
            $stay = $today->where('kind', 'overnight')->last()?->accommodation ?? ($stays[$day]['listing'] ?? null);
            if ($stay && $stay->latitude !== null && $stay->longitude !== null) {
                return $this->placeOf($stay);
            }
        } else {
            $last = $today->where('kind', 'activity')->last()?->destination;
            if ($last && $last->latitude !== null && $last->longitude !== null) {
                return $this->placeOf($last);
            }
            $stay = $today->where('kind', 'baseline')->last()?->accommodation ?? ($stays[$day - 1]['listing'] ?? null);
            if ($stay && $stay->latitude !== null && $stay->longitude !== null) {
                return $this->placeOf($stay);
            }
        }
        foreach ($rows->where('day_number', '<', $day)->reverse() as $item) {
            $place = $item->accommodation ?? $item->destination;
            if ($place && $place->latitude !== null && $place->longitude !== null) {
                return $this->placeOf($place);
            }
        }

        return $origin + ['region' => null];
    }

    /** Cheap rejection BEFORE spending a schedule rebuild; the real builder remains the final feasibility gate. */
    private function fillCandidateReachable(array $row, array $anchor, array $end, TouristPreference $preference, ?\Illuminate\Support\Carbon $date): bool
    {
        $destination = $row['destination'];
        if ($destination->latitude === null || $destination->longitude === null || ($row['strenuous'] ?? false)
            || !\App\Support\Geo\RegionXi::contains((float) $destination->latitude, (float) $destination->longitude)) {
            return false;
        }
        $tiers = ['free' => 0, 'budget' => 1, 'budget-friendly' => 1, 'mid-range' => 2, 'premium' => 3];
        if (($tiers[strtolower((string) $destination->price_tier)] ?? 0) > ($tiers[strtolower((string) $preference->budget)] ?? 3)) {
            return false;
        }
        if ($date !== null && \App\Support\OpeningHours::windowsOn($destination->hours, $date) === []) {
            return false;
        }
        $place = $this->placeOf($destination);
        $out = $this->stayMinutes($anchor, $place, $preference);
        $back = $this->stayMinutes($place, $end, $preference);
        $limit = min(ItineraryScheduleBuilder::MAX_DAILY_DRIVE_MINUTES,
            ItineraryScheduleBuilder::DRIVE_BUDGET_MINUTES[$preference->distance_pref] ?? ItineraryScheduleBuilder::DEFAULT_DRIVE_BUDGET_MINUTES);

        return $out <= self::OPEN_MAX_LEG_MINUTES && $out + $back <= $limit;
    }

    /**
     * Fills idle time. A day that holds fewer stops than it has room for, yet has an hour or more of "Free time", is offered the places
     * that ranked just below the trip's stops, in stages: those at 75% Preference Match or more, then 60%, then 45%, then the best of the rest.
     * Within a stage the nearest to where the day's other stops are is tried first. A place is kept only if the schedule builder can really
     * place it (its opening hours, the journey, the visit, the day's driving limit, the meals, the return to the stay and the trip's start and end
     * all still hold, because the builder enforces them) and the plan then has more stops, none lost, and less idle time. Otherwise the plan
     * is put back exactly as it was. Places too strenuous for the traveller, above their budget, or without a position are never offered.
     * Every place added this way is listed as a "suggested alternative" with its match and the stage it came from, and a day that stays idle
     * says why.
     *
     * @param  array<int, array{row: array, distance_km: float|null}>  $built
     * @param  \Illuminate\Support\Collection<int, array>  $pool
     * @param  array<int, array<int, string>>  $dayCapacities
     * @param  array<int, array<string, mixed>>  $notices  filled with the suggested_alternative and open_time notices
     * @return array<int, array{row: array, distance_km: float|null}>
     */
    private function fillOpenSlots(Itinerary $itinerary, callable $build, array $built, \Illuminate\Support\Collection $pool, array $dayCapacities, array $origin, TouristPreference $preference, ?array &$stays, array &$notices): array
    {
        $minutes = fn ($a, $b) => ($a && $b) ? max(0, (int) round((strtotime('1970-01-01 '.$b) - strtotime('1970-01-01 '.$a)) / 60)) : 0;
        $itemsByDay = fn () => $itinerary->items()->orderBy('day_number')->orderBy('sort_order')->get()->groupBy('day_number');
        $stopsOn = fn ($rows) => $rows->where('kind', 'activity')->whereNotNull('destination_id');
        $freeOn = fn ($rows) => $rows->where('kind', 'free')->sum(fn ($r) => $minutes($r->starts_at, $r->ends_at));
        $totals = function () use ($itemsByDay, $stopsOn, $freeOn) {
            $stops = 0;
            $free = 0;
            foreach ($itemsByDay() as $rows) {
                $stops += $stopsOn($rows)->count();
                $free += $freeOn($rows);
            }

            return [$stops, $free];
        };
        $openDays = function () use ($itemsByDay, $stopsOn, $freeOn, $dayCapacities) {
            $open = [];
            foreach ($itemsByDay() as $day => $rows) {
                $room = count($dayCapacities[$day] ?? []) - $stopsOn($rows)->count();
                if ($room > 0 && $freeOn($rows) >= self::OPEN_SLOT_MINUTES) {
                    $open[$day] = $freeOn($rows);
                }
            }

            return $open;
        };

        $rank = ['free' => 0, 'budget' => 1, 'budget-friendly' => 1, 'mid-range' => 2, 'premium' => 3];
        $allowed = $rank[strtolower((string) $preference->budget)] ?? 3;
        $eligible = $pool->filter(fn (array $row) => $row['destination']->latitude !== null && $row['destination']->longitude !== null
            && ! ($row['strenuous'] ?? false)
            && (($rank[strtolower((string) $row['destination']->price_tier)] ?? 0) <= $allowed))->values();

        $spent = 0;
        $tried = 0;
        $kept = [];
        $reason = [];
        $failed = [];

        // Two passes, so a day with room for two more stops can take a second one.
        $days = [];
        foreach ([1, 2] as $pass) {
            foreach (array_keys($openDays()) as $d) {
                $days[] = $d;
            }
        }

        foreach ($days as $day) {
            if ($tried >= self::OPEN_DAYS_TRIED * 2 || $spent >= self::OPEN_REBUILDS) {
                break;
            }
            if (! array_key_exists($day, $openDays())) {
                continue; // nothing (more) to fill on this day
            }
            $tried++;

            $byDay = $itemsByDay();
            $inTrip = array_map(fn (array $e) => $e['row']['destination']->id, $built);
            $dayStops = $stopsOn($byDay->get($day, collect()));
            $anchorPlace = $this->fillDayAnchor($itinerary, (int) $day, $origin, $stays);
            $endPlace = $this->fillDayAnchor($itinerary, (int) $day, $origin, $stays, true);
            $anchor = [$anchorPlace['lat'], $anchorPlace['lng']];
            $contextKey = implode(',', $inTrip).':'.$anchor[0].':'.$anchor[1];
            $before = $byDay->filter(fn ($rows, $d) => $d < $day)->flatten(1)->where('kind', 'activity')->whereNotNull('destination_id')->pluck('destination_id')->unique()->count();
            $position = $before + $dayStops->pluck('destination_id')->unique()->count();

            // Before anything is rebuilt: drop what cannot possibly work that day (shut on that date, or a long way from where the day's stops are).
            $date = $preference->start_date !== null ? $preference->travelWindow()[0]->copy()->addDays($day - 1) : null;
            $candidates = $eligible->reject(fn (array $row) => in_array($row['destination']->id, $inTrip, true) || in_array($row['destination']->id, array_keys($kept), true))
                ->reject(fn (array $row) => isset($failed[$day][$contextKey][$row['destination']->id]))
                ->filter(fn (array $row) => $this->fillCandidateReachable($row, $anchorPlace, $endPlace, $preference, $date));
            $stageOf = function (array $row): int {
                $share = ((float) $row['pm']) / 5;
                foreach (self::ALTERNATIVE_STAGES as $i => $threshold) {
                    if ($share >= $threshold) {
                        return $i;
                    }
                }

                return count(self::ALTERNATIVE_STAGES);
            };

            [$stopsBefore, $freeBefore] = $totals();
            $placedBefore = $itinerary->items()->where('kind', 'activity')->whereNotNull('destination_id')->pluck('destination_id')->all();
            $savedStays = $stays;
            $done = false;
            $testedHere = 0;

            // Places that need the ferry only because of them come last, after every place on the side the day is already on.
            $ferries = fn (array $a, array $b): int => $a['region'] === $b['region'] || ! in_array(SamalCrossing::REGION, [$a['region'], $b['region']], true) ? 0 : 1;
            $sides = $candidates->groupBy(function (array $row) use ($anchorPlace, $endPlace, $ferries) {
                $place = $this->placeOf($row['destination']);

                return $ferries($anchorPlace, $place) + $ferries($place, $endPlace) > $ferries($anchorPlace, $endPlace) ? 1 : 0;
            });
            $passes = [];
            foreach ([0, 1] as $side) {
                foreach (range(0, count(self::ALTERNATIVE_STAGES)) as $stage) {
                    $passes[] = [$side, $stage];
                }
            }

            foreach ($passes as [$side, $stage]) {
                $inStage = $sides->get($side, collect())->filter(fn (array $row) => $stageOf($row) === $stage)
                    ->sortBy(fn (array $row) => $this->haversineKm($anchor[0], $anchor[1], (float) $row['destination']->latitude, (float) $row['destination']->longitude))
                    ->take(self::OPEN_PER_STAGE);

                foreach ($inStage as $row) {
                    if ($spent++ >= self::OPEN_REBUILDS) {
                        break 2;
                    }

                    $testedHere++;
                    $trial = $built;
                    array_splice($trial, min($position, count($trial)), 0, [['row' => $row, 'distance_km' => null]]);
                    $stays = $savedStays;
                    $itinerary->items()->delete();
                    $itinerary->unsetRelation('items');
                    $build($trial);

                    [$stopsNow, $freeNow] = $totals();
                    $placedNew = $itinerary->items()->where('kind', 'activity')->where('destination_id', $row['destination']->id)->exists();

                    $placedNow = $itinerary->items()->where('kind', 'activity')->whereNotNull('destination_id')->pluck('destination_id')->all();
                    if ($placedNew && $stopsNow > $stopsBefore && $freeNow < $freeBefore && array_diff($placedBefore, $placedNow) === []) {
                        $built = $trial;
                        $kept[$row['destination']->id] = [
                            'type' => 'suggested_alternative',
                            'destination_id' => $row['destination']->id,
                            'name' => $row['destination']->name,
                            'day' => $day,
                            'stage' => $stage,
                            'threshold' => $stage < count(self::ALTERNATIVE_STAGES) ? (int) round(self::ALTERNATIVE_STAGES[$stage] * 100) : null,
                            'match_pct' => (int) round(((float) $row['pm']) / 5 * 100),
                            'idle_before_minutes' => $freeBefore - $freeNow,
                        ];
                        $done = true;
                        break 2;
                    }
                    $failed[$day][$contextKey][$row['destination']->id] = true;
                }
            }

            if (! $done) {
                if ($testedHere > 0) {
                    $stays = $savedStays;
                    $itinerary->items()->delete();
                    $itinerary->unsetRelation('items');
                    $build($built); // nothing fitted: the plan is put back exactly as it was
                }
                $reason[$day] = ['tried' => ($reason[$day]['tried'] ?? 0) + $testedHere,
                    'within_reach' => max($reason[$day]['within_reach'] ?? 0, $candidates->count()), 'stages_searched' => count(self::ALTERNATIVE_STAGES) + 1];
            }
        }

        foreach ($kept as $entry) {
            $notices[] = $entry;
        }

        // What is still idle, and why, said plainly (rest periods and gaps the schedule cannot use are not defects, but they are explained).
        foreach ($openDays() as $day => $idle) {
            $notices[] = [
                'type' => 'open_time',
                'day' => $day,
                'minutes' => $idle,
                'candidates_considered' => $reason[$day]['within_reach'] ?? $eligible->count(),
                'candidates_tried' => $reason[$day]['tried'] ?? 0,
                'reason' => $eligible->isEmpty() ? 'no_other_destination_in_reach' : 'none_fits',
            ];
        }

        return $built;
    }

    /** How many empty days, and how many reserve places per empty day, are tried. */
    private const FILL_DAYS_TRIED = 3;

    private const FILL_PLACES_TRIED = 6;

    private const FILL_REBUILDS = 12;

    /**
     * A day with no sightseeing stop at all is a wasted day: usually the best-ranked places left for it were too far
     * to reach and visit before the cutoff, and the schedule dropped them without putting anything in their place.
     * For each such day, try the nearest reserve places (the next in the ranking) at the front of that day, and keep
     * the change only when it does not lose a stop anywhere and leaves fewer empty days. Otherwise the plan stays
     * exactly as it was built.
     *
     * @param  callable(array): mixed  $build  builds the schedule for a sequence
     * @param  array<int, array{row: array, distance_km: float|null}>  $built  the sequence the current plan was built from
     * @param  \Illuminate\Support\Collection<int, array>  $reserve  ranked rows not in the trip
     * @param  array<int, array<int, string>>  $dayCapacities
     * @return array<int, array{row: array, distance_km: float|null}>  the sequence the plan is now built from
     */
    private function fillEmptyDays(Itinerary $itinerary, callable $build, array $built, \Illuminate\Support\Collection $reserve, array $dayCapacities, array $origin, ?TouristPreference $preference = null, ?array &$stays = null): array
    {
        if ($reserve->isEmpty()) {
            return $built;
        }

        $stopsByDay = fn () => $itinerary->items()->where('kind', 'activity')->whereNotNull('destination_id')->orderBy('day_number')->orderBy('sort_order')->get()->groupBy('day_number');
        $emptyDays = fn () => array_values(array_diff(array_keys($dayCapacities), $stopsByDay()->keys()->all()));
        $placed = fn () => $itinerary->items()->whereNotNull('destination_id')->where('kind', 'activity')->distinct()->count('destination_id');
        $spent = 0;
        $rebuild = function (array $sequence, bool $trial = true) use ($itinerary, $build, &$spent): bool {
            if ($trial && $spent >= self::FILL_REBUILDS) {
                return false;
            }
            if ($trial) {
                $spent++;
            }
            $itinerary->items()->delete();
            $itinerary->unsetRelation('items');
            $build($sequence);
            return true;
        };

        $tried = 0;
        $lastDay = array_key_last($dayCapacities);
        $originPlace = ['lat' => $origin['lat'], 'lng' => $origin['lng'], 'region' => null];
        $evaluator = app(StayPlanEvaluator::class);

        foreach ($emptyDays() as $day) {
            if ($tried++ >= self::FILL_DAYS_TRIED || $spent >= self::FILL_REBUILDS) {
                break;
            }

            $byDay = $stopsByDay();
            $before = $byDay->filter(fn ($rows, $d) => $d < $day)->flatten(1);
            $startsAtPlace = $this->fillDayAnchor($itinerary, (int) $day, $origin, $stays);
            $endPlace = ($day === $lastDay ? ($preference?->departure()['point'] ?? $originPlace)
                : $this->fillDayAnchor($itinerary, (int) $day, $origin, $stays, true)) + ['region' => null];
            $startsAt = [$startsAtPlace['lat'], $startsAtPlace['lng']];
            $date = $preference?->start_date !== null ? $preference->travelWindow()[0]->copy()->addDays($day - 1) : null;
            $inTrip = array_map(fn (array $e) => $e['row']['destination']->id, $built);

            $candidates = $reserve
                ->reject(fn (array $row) => in_array($row['destination']->id, $inTrip, true) || $row['destination']->latitude === null)
                ->when($preference !== null, fn ($c) => $c->filter(fn (array $row) => $this->fillCandidateReachable($row, $startsAtPlace, $endPlace, $preference, $date)))
                ->when($day === $lastDay && $preference !== null && $this->stayMode($preference) === 'far', fn ($c) => $c->filter(
                    fn (array $row) => $this->stayMinutes($this->placeOf($row['destination']), $originPlace, $preference) < ItineraryScheduleBuilder::MAX_DAILY_DRIVE_MINUTES
                ))
                ->sortBy(function (array $row) use ($day, $lastDay, $preference, $startsAt, $startsAtPlace, $originPlace) {
                    $dist = $this->haversineKm($startsAt[0], $startsAt[1], (float) $row['destination']->latitude, (float) $row['destination']->longitude);
                    if ($day === $lastDay && $preference !== null && $this->stayMode($preference) === 'far') {
                        $place = $this->placeOf($row['destination']);
                        $mins = $this->stayMinutes($startsAtPlace, $place, $preference) + $this->stayMinutes($place, $originPlace, $preference);

                        return $mins * 1000 + $dist;
                    }

                    return $dist;
                })
                ->take(self::FILL_PLACES_TRIED);

            $stopsBefore = $placed();
            $placedBefore = $itinerary->items()->where('kind', 'activity')->whereNotNull('destination_id')->pluck('destination_id')->all();
            $emptyBefore = count($emptyDays());
            $savedStays = $stays;
            $beforeMetrics = ($day === $lastDay && $preference !== null && $stays !== null)
                ? $evaluator->metrics($itinerary, $preference, $origin)
                : null;

            foreach ($candidates as $row) {
                $trial = $built;
                array_splice($trial, $before->unique('destination_id')->count(), 0, [['row' => $row, 'distance_km' => null]]);

                $stays = $savedStays;
                if (!$rebuild($trial)) {
                    break;
                }

                if ($placed() >= $stopsBefore && count($emptyDays()) < $emptyBefore
                    && array_diff($placedBefore, $itinerary->items()->where('kind', 'activity')->whereNotNull('destination_id')->pluck('destination_id')->all()) === []) {
                    $built = $trial;

                    continue 2;
                }

                if ($day === $lastDay && $preference !== null && $savedStays !== null && $this->stayMode($preference) === 'far' && count($dayCapacities) >= 2) {
                    $eligible = $this->eligibleStays($preference, count($dayCapacities) - 1);
                    if (array_filter($eligible, fn ($s) => $s->isNotEmpty()) !== []) {
                        $destModels = Destination::whereIn('id', $before->pluck('destination_id')->unique())->get()->keyBy('id');
                        $trialByDay = [];
                        foreach (range(1, $lastDay - 1) as $dNum) {
                            $trialByDay[$dNum] = ($byDay->get($dNum) ?? collect())->map(fn ($r) => $this->placeOf($destModels[$r->destination_id]))->values()->all();
                        }
                        $trialByDay[$lastDay] = [$this->placeOf($row['destination'])];
                        $anchors = $this->anchorsFromDays($trialByDay, $origin, true);
                        $suggested = $this->suggestedStays($trial, $preference);
                        $fullPlan = $this->planStays($anchors, $eligible, $preference, $suggested, true, $origin);
                        $lastNightOnly = $savedStays;
                        $lastNightOnly[$lastDay - 1] = $fullPlan[$lastDay - 1] ?? $savedStays[$lastDay - 1];

                        foreach ([$lastNightOnly, $fullPlan] as $candStays) {
                            if ($this->stayIds($candStays) === $this->stayIds($savedStays)) {
                                continue;
                            }
                            $stays = $candStays;
                            if (!$rebuild($trial)) {
                                break;
                            }
                            $candMetrics = $evaluator->metrics($itinerary, $preference, $origin);
                            if ($placed() >= $stopsBefore
                                && count($emptyDays()) < $emptyBefore
                                && $candMetrics['violations'] === 0
                                && $candMetrics['lateCount'] <= $beforeMetrics['lateCount']) {
                                $built = $trial;

                                continue 3;
                            }
                        }
                    }
                }
            }

            $stays = $savedStays;
            $rebuild($built, false); // restoring the kept plan is always allowed, even when trial budget is exhausted
        }

        return $built;
    }

    /**
     * When Pass-0 scheduling leaves the final day empty on a multi-day Remote trip (for instance because Day 1 had no
     * sightseeing and shifted stops forward, or because the pre-pass final-night stay was anchored around a distant stop
     * that exceeded the 480-minute daily driving ceiling), re-anchor the stays using the stops actually placed on Days
     * 1..N-1 and any reachable unplaced or reserve stop (or the return to origin) before fillEmptyDays() runs.
     */
    private function settleEmptyLastDay(Itinerary $itinerary, callable $build, ?array &$stays, array $built, \Illuminate\Support\Collection $reserve, TouristPreference $preference, array $dayCapacities, array $origin): void
    {
        $days = count($dayCapacities);
        if ($days < 2 || $stays === null) {
            return;
        }

        $rows = $itinerary->items()->where('kind', 'activity')->whereNotNull('destination_id')->orderBy('day_number')->orderBy('sort_order')->get();
        if ($rows->where('day_number', $days)->isNotEmpty()) {
            return;
        }

        $eligible = $this->eligibleStays($preference, $days - 1);
        if (array_filter($eligible, fn ($s) => $s->isNotEmpty()) === []) {
            return;
        }

        $evaluator = app(StayPlanEvaluator::class);
        $snapshot = fn (): array => $itinerary->items()->orderBy('id')->get()->map(fn ($r) => $r->getAttributes())->all();
        $restore = function (array $saved) use ($itinerary): void {
            $itinerary->items()->delete();
            $itinerary->unsetRelation('items');
            foreach (array_chunk($saved, 50) as $chunk) {
                \App\Models\ItineraryItem::insert($chunk);
            }
        };

        $initialRows = $snapshot();
        $initialStays = $stays;
        $initialMetrics = $evaluator->metrics($itinerary, $preference, $origin);

        $destinations = Destination::whereIn('id', $rows->pluck('destination_id')->unique())->get()->keyBy('id');
        $byDay = [];
        foreach (range(1, $days - 1) as $day) {
            $byDay[$day] = $rows->where('day_number', $day)->map(fn ($r) => $this->placeOf($destinations[$r->destination_id]))->values()->all();
        }

        $originPlace = ['lat' => $origin['lat'], 'lng' => $origin['lng'], 'region' => null];
        $placedIds = $initialMetrics['placed'];
        $reachableUnplaced = [];
        foreach ($built as $entry) {
            $dest = $entry['row']['destination'];
            if (! in_array((int) $dest->id, $placedIds, true) && $dest->latitude !== null) {
                $toOrig = $this->stayMinutes($this->placeOf($dest), $originPlace, $preference);
                if ($toOrig < ItineraryScheduleBuilder::MAX_DAILY_DRIVE_MINUTES) {
                    $reachableUnplaced[] = ['place' => $this->placeOf($dest), 'to_orig' => $toOrig];
                }
            }
        }
        usort($reachableUnplaced, fn (array $a, array $b): int => $a['to_orig'] <=> $b['to_orig']);

        $trials = [];
        if ($reachableUnplaced !== []) {
            $trials[] = [$reachableUnplaced[0]['place']];
        }
        $inTrip = array_map(fn (array $e) => (int) $e['row']['destination']->id, $built);
        $reachableReserve = $reserve
            ->reject(fn (array $row) => in_array((int) $row['destination']->id, $inTrip, true) || $row['destination']->latitude === null)
            ->map(fn (array $row) => [
                'place' => $this->placeOf($row['destination']),
                'to_orig' => $this->stayMinutes($this->placeOf($row['destination']), $originPlace, $preference),
            ])
            ->filter(fn (array $item) => $item['to_orig'] < ItineraryScheduleBuilder::MAX_DAILY_DRIVE_MINUTES)
            ->sortBy('to_orig')
            ->values();
        if ($reachableReserve->isNotEmpty()) {
            $trials[] = [$reachableReserve->first()['place']];
        }
        $trials[] = [];

        $suggested = $this->suggestedStays($built, $preference);
        $triedStayIds = [$this->stayIds($initialStays)];
        $bestFallback = null;

        foreach ($trials as $lastDayPlaces) {
            $trialByDay = $byDay + [$days => $lastDayPlaces];
            $anchors = $this->anchorsFromDays($trialByDay, $origin, true);
            $fullPlan = $this->planStays($anchors, $eligible, $preference, $suggested, true, $origin);
            $lastNightOnly = $initialStays;
            $lastNightOnly[$days - 1] = $fullPlan[$days - 1] ?? $initialStays[$days - 1];

            foreach ([$fullPlan, $lastNightOnly] as $candidateStays) {
                $ids = $this->stayIds($candidateStays);
                if (in_array($ids, $triedStayIds, true)) {
                    continue;
                }
                $triedStayIds[] = $ids;

                $stays = $candidateStays;
                $itinerary->items()->delete();
                $itinerary->unsetRelation('items');
                $build($built);

                $candMetrics = $evaluator->metrics($itinerary, $preference, $origin);
                $noStopLost = count($candMetrics['placed']) >= count($initialMetrics['placed']);
                $noRuleBroken = $candMetrics['violations'] === 0 && $candMetrics['lateCount'] <= $initialMetrics['lateCount'];
                $filledLastDay = $candMetrics['empty'] < $initialMetrics['empty'] || count($candMetrics['placed']) > count($initialMetrics['placed']);

                if ($noStopLost && $noRuleBroken && $filledLastDay) {
                    return;
                }

                $reducedLate = $candMetrics['lateCount'] < $initialMetrics['lateCount'];
                $reducedExcess = $candMetrics['excess'] < $initialMetrics['excess'];
                $lastNightStay = $candidateStays[$days - 1]['listing'] ?? null;
                $prevLastNightStay = $initialStays[$days - 1]['listing'] ?? null;
                $improvedLastNight = $lastNightStay !== null
                    && $prevLastNightStay !== null
                    && $this->stayMinutes($this->placeOf($lastNightStay), $originPlace, $preference) < $this->stayMinutes($this->placeOf($prevLastNightStay), $originPlace, $preference)
                    && $candMetrics['excess'] <= $initialMetrics['excess'];

                if ($noStopLost && $noRuleBroken && ($reducedLate || $reducedExcess || $improvedLastNight) && $bestFallback === null) {
                    $bestFallback = ['stays' => $candidateStays, 'rows' => $snapshot()];
                }
            }
        }

        if ($bestFallback !== null) {
            $stays = $bestFallback['stays'];
            $restore($bestFallback['rows']);

            return;
        }

        $stays = $initialStays;
        $restore($initialRows);
    }

    /**
     * Keeps only swaps that still make sense for this sequence: the original is
     * in the trip, and the replacement exists, is not already in the trip, and
     * is not being used for another swap.
     *
     * @param  array<int|string, int|string>  $swaps
     * @param  array<int, array{row: array, distance_km: float|null}>  $sequence
     * @return array<int, int>
     */
    private function applicableSwaps(array $swaps, array $sequence): array
    {
        $inTrip = array_map(fn (array $e) => $e['row']['destination']->id, $sequence);
        $valid = [];

        foreach ($swaps as $original => $replacement) {
            $original = (int) $original;
            $replacement = (int) $replacement;

            if (in_array($original, $inTrip, true)
                && ! in_array($replacement, $inTrip, true)
                && ! in_array($replacement, $valid, true)
                && \App\Support\OfficialOnlyMode::apply(Destination::publiclyVisible()->availableForTrip())->whereKey($replacement)->exists()) {
                $valid[$original] = $replacement;
            }
        }

        return $valid;
    }

    /**
     * A trip whose chosen places all open in the afternoon would start with hours of nothing. Where fewer chosen places
     * are open in the morning than the trip has mornings, the best-ranked place that is open takes the position of the
     * lowest-ranked chosen place that is not open then and that no interest depends on. Nothing else about the choice
     * changes, and with no such place in the pool the choice is left alone.
     *
     * @param  \Illuminate\Support\Collection<int, array{destination: Destination}>  $chosen
     * @param  \Illuminate\Support\Collection<int, array{destination: Destination}>  $pool  every candidate, best first
     * @return \Illuminate\Support\Collection<int, array{destination: Destination}>
     */
    private function ensureMorningStops(\Illuminate\Support\Collection $chosen, \Illuminate\Support\Collection $pool, TouristPreference $preference): \Illuminate\Support\Collection
    {
        $needed = \App\Support\MorningAccess::mornings($preference);

        if ($needed <= 0 || $chosen->isEmpty()) {
            return $chosen;
        }

        $date = $preference->start_date->copy()->startOfDay();
        // A morning anchor is open in the morning AND within a day's driving there and back: a place the schedule would
        // drop for the drive budget leaves the morning as empty as one that is still closed.
        $open = fn (array $row): bool => \App\Support\MorningAccess::opensInMorning($row['destination'], $date)
            && $this->fitsDrivingDay($row['destination'], $preference);
        $interests = array_values(array_unique(array_filter($preference->activities->pluck('activity')->all())));

        while ($chosen->filter($open)->count() < min($needed, $chosen->count())) {
            $chosenIds = $chosen->pluck('destination.id')->all();
            $incoming = $pool->first(fn (array $row) => ! in_array($row['destination']->id, $chosenIds, true) && $open($row));

            if ($incoming === null) {
                break;
            }

            $out = null;
            for ($i = $chosen->count() - 1; $i >= 0; $i--) {
                if ($open($chosen[$i])) {
                    continue;
                }
                $others = $chosen->reject(fn ($row, $k) => $k === $i);
                $needsIt = collect($interests)->contains(fn ($interest) => InterestCoverage::covers($chosen[$i]['destination'], $interest)
                    && ! $others->contains(fn ($row) => InterestCoverage::covers($row['destination'], $interest)));
                if (! $needsIt) {
                    $out = $i;
                    break;
                }
            }

            if ($out === null) {
                break;
            }

            $chosen = $chosen->map(fn ($row, $i) => $i === $out ? $incoming : $row)->values();
        }

        return $chosen;
    }

    /**
     * Within each day's share of the sequence, a stop that is open in the morning (and reachable within the day's driving)
     * goes first when the stop that would have been first is not: the schedule waits for the first attraction to open, and
     * would otherwise leave hours of "free time" at the start of the day. Only the order inside a day changes, and only when
     * that day has an open stop; a day that opens the trip after 11:00 is left as it is.
     *
     * @param  array<int, array{row: array, distance_km: float|null}>  $sequence
     * @param  array<int, array<int, string>>  $dayCapacities
     * @return array<int, array{row: array, distance_km: float|null}>
     */
    private function leadEachDayWithAnOpenPlace(array $sequence, array $dayCapacities, TouristPreference $preference): array
    {
        if ($preference->start_date === null || $sequence === []) {
            return $sequence;
        }

        $arrivalHour = $this->arrivalHour($preference);
        $offset = 0;
        $result = [];

        foreach ($dayCapacities as $day => $slots) {
            $chunk = array_slice($sequence, $offset, count($slots));
            $offset += count($slots);

            $morningStart = ! ($day === array_key_first($dayCapacities) && $arrivalHour !== null && $arrivalHour >= \App\Support\MorningAccess::LAST_MORNING_ARRIVAL_HOUR);
            if ($morningStart && count($chunk) > 1) {
                $date = $preference->start_date->copy()->startOfDay()->addDays((int) $day - 1);
                $anchor = fn (array $entry): bool => \App\Support\MorningAccess::opensInMorning($entry['row']['destination'], $date)
                    && $this->fitsDrivingDay($entry['row']['destination'], $preference);

                if (! $anchor($chunk[0])) {
                    foreach ($chunk as $i => $entry) {
                        if ($anchor($entry)) {
                            array_splice($chunk, $i, 1);
                            array_unshift($chunk, $entry);
                            break;
                        }
                    }
                }
            }

            array_push($result, ...$chunk);
        }

        // Stops beyond the days' capacity (the schedule drops or ignores them) keep their order.
        array_push($result, ...array_slice($sequence, $offset));

        return $result;
    }

    /** Whether a day's driving to this place and back stays within the trip's own drive budget, as the schedule will judge it. */
    private function fitsDrivingDay(Destination $destination, TouristPreference $preference): bool
    {
        return $this->contentBased->roundTripMinutes($destination, $preference)
            <= min(ItineraryScheduleBuilder::MAX_DAILY_DRIVE_MINUTES, $this->schedule->driveBudget($preference));
    }

    /**
     * Keeps only the best-ranked row per distinct destination name.
     *
     * $ranked is already sorted highest DRS to lowest (with the deterministic
     * tie-break already applied), so keeping the first occurrence of each
     * name keeps the best-scoring branch and drops the rest -- no new
     * comparison or randomness, just a name-based filter over an order that
     * was already decided by Content-Based Recommendation.
     *
     * @param  Collection<int, array{destination: \App\Models\Destination, pm: float, rs: float, ps: float, ds: float, as: float, drs: float}>  $ranked
     * @return Collection<int, array{destination: \App\Models\Destination, pm: float, rs: float, ps: float, ds: float, as: float, drs: float}>
     */
    private function distinctByDestinationName(\Illuminate\Support\Collection $ranked): \Illuminate\Support\Collection
    {
        return $ranked
            ->unique(fn (array $row) => mb_strtolower(trim($row['destination']->name)))
            ->values();
    }

    /**
     * For a traveller who starts on Samal: the island's places that suit them (60% Preference Match or more) come before any that
     * needs the ferry. Each group keeps its ranking order, so a trip still crosses when the island has too little to offer.
     */
    private function islandFirst(\Illuminate\Support\Collection $ranked): \Illuminate\Support\Collection
    {
        [$here, $rest] = $ranked->partition(fn (array $row) => $this->placeOf($row['destination'])['region'] === SamalCrossing::REGION
            && ((float) $row['pm']) / 5 >= self::ALTERNATIVE_STAGES[1]);

        return $here->concat($rest)->values();
    }

    /**
     * Nearest Neighbor heuristic: starting from the baseline, repeatedly visit
     * whichever remaining ranked destination is geographically closest.
     */
    private function sequenceByNearestNeighbor($topRanked, float $originLat, float $originLng): array
    {
        $remaining = $topRanked->values()->all();
        $sequence = [];
        $currentLat = $originLat;
        $currentLng = $originLng;

        while (! empty($remaining)) {
            $nearestIndex = null;
            $nearestDistance = null;

            foreach ($remaining as $index => $row) {
                $destination = $row['destination'];
                if ($destination->latitude === null || $destination->longitude === null) {
                    continue;
                }
                $distance = $this->haversineKm($currentLat, $currentLng, (float) $destination->latitude, (float) $destination->longitude);
                if ($nearestDistance === null || $distance < $nearestDistance) {
                    $nearestDistance = $distance;
                    $nearestIndex = $index;
                }
            }

            // destinations missing coordinates just get appended in ranked order
            if ($nearestIndex === null) {
                $row = array_shift($remaining);
                $sequence[] = ['row' => $row, 'distance_km' => null];

                continue;
            }

            $row = $remaining[$nearestIndex];
            unset($remaining[$nearestIndex]);
            $remaining = array_values($remaining);

            $sequence[] = ['row' => $row, 'distance_km' => round($nearestDistance, 1)];
            $currentLat = (float) $row['destination']->latitude;
            $currentLng = (float) $row['destination']->longitude;
        }

        return $sequence;
    }

    private function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        return SamalCrossing::km($lat1, $lng1, $lat2, $lng2);
    }

    /**
     * Which sightseeing slots each day can actually hold.
     *
     * Every day but the first gets the standard allowance. Day 1 is trimmed to
     * the slots that have not already passed by the time the traveller lands,
     * so a 6pm arrival no longer produces a morning stop nobody can reach. With
     * no arrival time given, nothing changes from the previous behaviour.
     *
     * @return array<int, array<int, string>> day number => ordered slot names
     */
    private function dayCapacities(TouristPreference $preference, int $totalDays): array
    {
        $slots = array_keys(self::SLOT_START_HOUR);
        $standard = array_slice($slots, 0, self::DESTINATIONS_PER_DAY);

        $capacities = [];
        for ($day = 1; $day <= $totalDays; $day++) {
            $capacities[$day] = $standard;
        }

        $arrivalHour = $this->arrivalHour($preference);
        if ($arrivalHour === null) {
            return $capacities;
        }

        /*
         * Arrival day offers only the slots that begin AFTER the traveller
         * lands, on the assumption that the block they arrive in is spent
         * getting to their accommodation and settling in. Landing at 14:00
         * therefore buys the evening, not the afternoon they are still
         * travelling through.
         *
         * All three slots are candidates here, not just the two a normal day
         * uses -- restricting the pool first was a bug: a 2pm arrival matched
         * neither Morning nor Afternoon and silently lost the whole day.
         * The result is still capped at the normal daily allowance.
         */
        $remaining = array_values(array_filter(
            $slots,
            fn (string $slot) => self::SLOT_START_HOUR[$slot] > $arrivalHour
        ));

        // An evening landing legitimately leaves day 1 with no sightseeing at
        // all. The day still exists and still carries the accommodation
        // check-in, which is the only thing that can honestly happen that night.
        $capacities[1] = array_slice($remaining, 0, self::DESTINATIONS_PER_DAY);

        // Stage C1: a Remote trip with a night to plan, landing so late that not even the shortest proper visit fits
        // before the sightseeing cutoff (the day starts at arrival + 30 minutes, at the earliest 08:00), has no
        // sightseeing on its arrival day. Say so up front, so Pass-0 stays are planned around an arrival day that
        // is only a journey to the stay, and a stop is not counted against a slot that can never be used.
        if ($preference->distance_pref === 'far' && $totalDays >= 2 && ! $this->schedule->arrivalDayHasRoomForAVisit($preference)) {
            $capacities[1] = [];
        }

        return $capacities;
    }

    /** Arrival hour as a number, or null when the traveller did not say. */
    private function arrivalHour(TouristPreference $preference): ?int
    {
        $time = $preference->arrival_time;

        if (blank($time)) {
            return null;
        }

        // The column is a time; depending on driver it comes back as a string
        // or a date object, so normalise rather than assuming either.
        if ($time instanceof \DateTimeInterface) {
            return (int) $time->format('G');
        }

        return (int) explode(':', (string) $time)[0];
    }

    /** A change of stay that is never worth making: Close Proximity (and Commutable's one-stay plan) use this as the penalty. */
    private const STRICT_STAY_PENALTY = 1000000;

    /** The way the traveller said they are willing to go, as the stay rule needs it: near, moderate or far. Unknown plans as moderate, like the drive budget. */
    private function stayMode(TouristPreference $preference): string
    {
        $forced = config('itinerary.stays.force_mode');
        $mode = in_array($forced, ['near', 'moderate', 'far'], true) ? $forced : $preference->distance_pref;

        return in_array($mode, ['near', 'moderate', 'far'], true) ? $mode : 'moderate';
    }

    /** @return array{lat: float|null, lng: float|null, region: string|null} */
    private function placeOf(mixed $model): array
    {
        $this->regionNames ??= \App\Models\Region::pluck('name', 'id');

        return [
            'lat' => $model->latitude === null ? null : (float) $model->latitude,
            'lng' => $model->longitude === null ? null : (float) $model->longitude,
            'region' => SamalCrossing::region($model->latitude, $model->longitude, $this->regionNames[$model->region_id] ?? null),
        ];
    }

    /** @var array<string, int> stayMinutes() answers, kept for the plan being built only */
    private array $stayMinutesMemo = [];

    private ?TravelTimeEstimator $travelEstimator = null;

    /** Region names by id, read once per plan (see generate()). */
    private ?\Illuminate\Support\Collection $regionNames = null;

    /** Estimated slow-end minutes between two places; 0 when either has no position. */
    private function stayMinutes(array $a, array $b, TouristPreference $preference): int
    {
        if ($a['lat'] === null || $b['lat'] === null) {
            return 0;
        }

        // A pure function of the two places and the way of travelling, asked for the same pair many times in one plan.
        $key = $a['lat'].'|'.$a['lng'].'|'.$a['region'].'>'.$b['lat'].'|'.$b['lng'].'|'.$b['region'].'|'.$preference->transport_pref;

        return $this->stayMinutesMemo[$key] ??= ($this->travelEstimator ??= app(TravelTimeEstimator::class))->estimate(
            $this->haversineKm($a['lat'], $a['lng'], $b['lat'], $b['lng']), SamalCrossing::region($a['lat'], $a['lng'], $a['region']), SamalCrossing::region($b['lat'], $b['lng'], $b['region']), $preference->transport_pref,
        )['max_minutes'];
    }

    /**
     * Where each day starts and ends, from the stops the schedule is expected to fill it with: in order, up to the
     * day's slots. A day with no stop starts and ends where the traveller already is.
     *
     * @param  array<int, array{row: array, distance_km: float|null}>  $sequence
     * @param  array<int, array<int, string>>  $dayCapacities
     * @return array<int, array{first: array, last: array}>
     */
    private function plannedAnchors(array $sequence, array $dayCapacities, array $origin): array
    {
        $byDay = [];
        $offset = 0;
        foreach ($dayCapacities as $day => $slots) {
            $take = min(count($slots), max(0, count($sequence) - $offset));
            $byDay[$day] = array_map(fn (array $e) => $this->placeOf($e['row']['destination']), array_slice($sequence, $offset, $take));
            $offset += $take;
        }

        return $this->anchorsFromDays($byDay, $origin);
    }

    /**
     * The same anchors from the stops the schedule really placed, day by day (the itinerary as built).
     *
     * @return array<int, array{first: array, last: array}>
     */
    private function placedAnchors(Itinerary $itinerary, int $days, array $origin, bool $emptyLastDayToOrigin = false): array
    {
        $rows = $itinerary->items()->where('kind', 'activity')->whereNotNull('destination_id')->orderBy('day_number')->orderBy('sort_order')->get();
        $destinations = Destination::whereIn('id', $rows->pluck('destination_id')->unique())->get()->keyBy('id');
        $byDay = [];
        foreach (range(1, $days) as $day) {
            $byDay[$day] = $rows->where('day_number', $day)->map(fn ($r) => $this->placeOf($destinations[$r->destination_id]))->values()->all();
        }

        return $this->anchorsFromDays($byDay, $origin, $emptyLastDayToOrigin);
    }

    /** @param  array<int, array<int, array>>  $byDay */
    private function anchorsFromDays(array $byDay, array $origin, bool $emptyLastDayToOrigin = false): array
    {
        $originPlace = ['lat' => $origin['lat'], 'lng' => $origin['lng'], 'region' => null];
        $here = $originPlace;
        $lastDay = array_key_last($byDay);
        $anchors = [];
        foreach ($byDay as $day => $places) {
            $fallback = ($emptyLastDayToOrigin && $day === $lastDay && count($byDay) >= 2) ? $originPlace : $here;
            $first = $places[0] ?? $fallback;
            $last = $places !== [] ? $places[array_key_last($places)] : $fallback;
            $anchors[$day] = ['first' => $first, 'last' => $last];
            $here = $last;
        }

        return $anchors;
    }

    /** The stated stay type and, for a resort, the stated setting. @return array{0: string|null, 1: string|null} */
    private function statedStay(TouristPreference $preference): array
    {
        $wanted = $preference->accommodation_pref;

        return [($wanted && $wanted !== 'Any') ? $wanted : null, $this->wantedResortSetting($preference)];
    }

    /**
     * The stays that may be offered on each night, and the only place that decides it: DOT-accredited and not archived,
     * open for the trip's dates, mapped, matching the stated type, and accredited ON that night (not marked Expired,
     * and either without an expiry date, expiring on or after that night, or covered by the test grace period).
     *
     * If the stated type leaves some night without any stay, the stated type is relaxed (a resort of any setting, then
     * any type) when that covers more nights, or as many nights with a stay close enough to the trip's stops (a resort by the
     * beach rather than a hotel two hours away; the plan says so, see stayNotices()); the accreditation test is never relaxed. A night nothing is eligible for
     * has no stay, and the itinerary says so.
     *
     * @return array<int, \Illuminate\Support\Collection<int, Accommodation>>  night => stays
     */
    private function eligibleStays(TouristPreference $preference, int $nights): array
    {
        if ($nights < 1) {
            return [];
        }

        [$wanted, $setting] = $this->statedStay($preference);
        // A stay with a position can be placed on the map and costed; one without is offered only as a last resort,
        // when no stay with a position is eligible for any night ("an unlocatable stay is still offered rather than none").
        $base = fn (bool $mapped) => \App\Support\OfficialOnlyMode::apply(Accommodation::where('is_accredited', true)->whereNull('archived_at')->availableForTrip())
            ->when($mapped, fn ($q) => $q->whereNotNull('latitude')->whereNotNull('longitude'),
                fn ($q) => $q->where(fn ($w) => $w->whereNull('latitude')->orWhereNull('longitude')));

        $tiers = [];
        foreach ([true, false] as $mapped) {
            $stated = $base($mapped);
            if ($setting !== null) {
                $stated->whereIn('type', self::RESORT_TYPES)->withResortSetting($setting);
            } elseif ($wanted !== null) {
                $stated->where('type', $wanted);
            }
            $tiers[] = $stated;
            if ($setting !== null) {
                $tiers[] = $base($mapped)->whereIn('type', self::RESORT_TYPES);
            }
            if ($setting !== null || $wanted !== null) {
                $tiers[] = $base($mapped);
            }
        }

        $tripStart = $preference->travelWindow()[0];
        $best = [];
        $bestCovered = [-1, -1, -1.0];
        foreach ($tiers as $query) {
            $stays = $query->with('accreditationRecords')->orderBy('id')->get();
            $byNight = [];
            $covered = [0, 0, 0.0];   // nights with a stay, nights with one close to at least half of the stops, and how close the others come
            foreach (range(1, $nights) as $night) {
                $date = $tripStart->copy()->addDays($night - 1);
                // The spending style limits what is offered: the stays that fit it, or only when none does the cheapest ones
                // (the plan then says so, see stayNotices()).
                $open = $stays->filter(fn (Accommodation $s) => $this->accreditedOn($s, $date))->values();
                $byNight[$night] = \App\Support\StayBudget::apply($this->closeEnoughFirst($open, $preference), $preference->budget)['stays'];
                if ($night === 1 || $night === $nights) {
                    $byNight[$night] = $this->withStaysNearTheStart($byNight[$night], $open, $preference);
                }
                if ($this->mealCoverage?->active()) {
                    $mealReady = $byNight[$night]->filter(fn ($s) => ($this->tripStops === null || !$this->tooFarFromTrip($s, $this->tripStops))
                        && $this->leavesTimeForTheStops($s, $preference)
                        && $this->mealCoverage->overnightMealsNear($s, $date));
                    if ($mealReady->isNotEmpty()) {
                        $byNight[$night] = $mealReady->values();
                    }
                }
                $covered[0] += $byNight[$night]->isNotEmpty() ? 1 : 0;
                $closest = (float) ($byNight[$night]->max(fn (Accommodation $s) => $this->shareOfStopsClose($s, $preference)) ?? 0.0);
                $covered[1] += $closest >= 0.5 ? 1 : 0;
                // None close to any stop: the type whose nearest stay is nearest counts as the better one.
                $covered[2] += match (true) {
                    $closest >= 0.5 || $byNight[$night]->isEmpty() => 0.0,
                    $closest > 0.0 => $closest,
                    default => -$byNight[$night]->min(fn (Accommodation $s) => $this->typicalMinutesToStops($s, $preference)) / 100000,
                };
            }
            if ($covered > $bestCovered) {
                $best = $byNight;
                $bestCovered = $covered;
            }
            if ($covered[0] === $nights && $covered[1] === $nights) {
                break;
            }
        }

        // A Remote trip may sleep on the way (Stage C2 moves a late first night to a stay the traveller reaches in time, and
        // stays can change as the trip moves on), so its multi-night planner keeps its own drive-time cost instead of this limit.
        return $this->stayMode($preference) === 'far' ? $best : $this->withinReachOfTrip($best);
    }

    /**
     * Where to sleep is decided by distance before price band: otherwise a Mid-range traveller in Mati is sent to a Mid-range hotel
     * three hours away in Davao City, with nothing left of the day, while a cheaper one stands next to the beaches. Among the stays
     * that are not dearer than allowed, the ones close to every stop are weighed, or to the most stops when some lie far from the
     * rest; the plan says so when the one chosen is below the asked band (stayNotices()). A Remote trip sleeps on the way and keeps
     * its own planner, unless the asked band has nothing close to at least half of its stops.
     *
     * @param  \Illuminate\Support\Collection<int, Accommodation>  $stays
     * @return \Illuminate\Support\Collection<int, Accommodation>
     */
    private function closeEnoughFirst(\Illuminate\Support\Collection $stays, TouristPreference $preference): \Illuminate\Support\Collection
    {
        if ($this->stayMode($preference) === 'far' && \App\Support\StayBudget::apply($stays, $preference->budget)['stays']
            ->contains(fn (Accommodation $s) => $this->shareOfStopsClose($s, $preference) >= 0.5)) {
            return $stays;
        }
        $ceiling = \App\Support\StayBudget::ceiling($preference->budget);
        $best = $stays->filter(fn (Accommodation $s) => \App\Support\StayBudget::fits($s, $ceiling))
            ->max(fn (Accommodation $s) => $this->shareOfStopsClose($s, $preference)) ?? 0.0;

        if ($best > 0.0) {
            return $stays->filter(fn (Accommodation $s) => $this->shareOfStopsClose($s, $preference) >= $best)->values();
        }

        // No stay is close to any stop: the ones nearest to them (give or take half an hour), not just any of the asked price band.
        $allowed = $stays->filter(fn (Accommodation $s) => \App\Support\StayBudget::fits($s, $ceiling) && $s->latitude !== null && $s->longitude !== null);
        if ($allowed->isEmpty() || $this->tripStops === null || $this->tripStops->isEmpty()) {
            return $stays;
        }
        $minutes = $allowed->mapWithKeys(fn (Accommodation $s) => [$s->id => $this->typicalMinutesToStops($s, $preference)]);

        return $allowed->filter(fn (Accommodation $s) => $minutes[$s->id] <= $minutes->min() + 30)->values();
    }

    /** How much nearer to where the trip starts and ends a stay must be before it is offered outside the asked price band. */
    private const NEAR_START_GAIN_MINUTES = 60;

    /**
     * The first and last nights may also use a stay near where the trip starts and ends, when the ones offered are all at least an
     * hour farther from it: a traveller landing at 9 PM, or one in the hills of Tibolo on a Close trip by jeep, was otherwise sent
     * three hours away for the night because the near stay was below the asked price band. The plan's own costing then decides,
     * and the plan says when the stay is below the band (stayNotices()). Never dearer than allowed; Remote trips keep their planner.
     *
     * @param  \Illuminate\Support\Collection<int, Accommodation>  $offered
     * @param  \Illuminate\Support\Collection<int, Accommodation>  $open
     * @return \Illuminate\Support\Collection<int, Accommodation>
     */
    private function withStaysNearTheStart(\Illuminate\Support\Collection $offered, \Illuminate\Support\Collection $open, TouristPreference $preference): \Illuminate\Support\Collection
    {
        if ($this->tripOrigin === null || $offered->isEmpty() || $this->stayMode($preference) === 'far') {
            return $offered;
        }
        $fromStart = fn (Accommodation $s) => $this->stayMinutes($this->tripOrigin, $this->placeOf($s), $preference);
        $ceiling = \App\Support\StayBudget::ceiling($preference->budget);
        $nearest = $offered->filter(fn (Accommodation $s) => $s->latitude !== null)->min($fromStart);
        $nearer = $open->filter(fn (Accommodation $s) => $s->latitude !== null && $s->longitude !== null && \App\Support\StayBudget::fits($s, $ceiling)
            && $nearest !== null && $fromStart($s) <= $nearest - self::NEAR_START_GAIN_MINUTES);
        if ($nearer->isEmpty()) {
            return $offered;
        }
        $best = $nearer->min($fromStart);

        return $offered->concat($nearer->filter(fn (Accommodation $s) => $fromStart($s) <= $best + 30))->unique('id')->values();
    }

    /** Where the trip starts and ends. */
    private ?array $tripOrigin = null;

    /** The middle journey time (slow end) from a stay to the trip's stops. */
    private function typicalMinutesToStops(Accommodation $stay, TouristPreference $preference): float
    {
        return (float) ($this->tripStops ?? collect())->map(fn (array $stop) => $this->stayMinutes($this->placeOf($stay), $stop + ['region' => null], $preference))->median();
    }

    /** How much of the trip (0 to 1) is close enough to this stay to leave time for it. Always 1 for a trip whose stops have no position. */
    private function shareOfStopsClose(Accommodation $stay, TouristPreference $preference): float
    {
        if ($this->tripStops === null || $this->tripStops->isEmpty()) {
            return 1.0;
        }
        if ($stay->latitude === null || $stay->longitude === null) {
            return 0.0;
        }

        return $this->tripStops->filter(fn (array $stop) => ! $this->tooFarFromTrip($stay, collect([$stop])) && $this->leavesTimeFor($stop, $stay, $preference))->count()
            / $this->tripStops->count();
    }

    /** The share of a day's driving that going from the stay to a stop and back may take; the rest is for the other stops and the meals. */
    private const STAY_ROUND_TRIP_SHARE = 2 / 3;

    /**
     * Whether a stay chosen for the restaurants around it still leaves the day for the trip's own stops. Documented meals
     * near a hotel an hour and a half from every stop used up the day's driving before anything was visited, and the trip
     * came out with no sightseeing at all. A Remote trip sleeps on the way and is costed by its own planner.
     */
    private function leavesTimeForTheStops(Accommodation $stay, TouristPreference $preference): bool
    {
        if ($this->tripStops === null || $this->stayMode($preference) === 'far') {
            return true;
        }

        return $this->tripStops->every(fn (array $stop) => $this->leavesTimeFor($stop, $stay, $preference));
    }

    /** Whether going from the stay to this one stop and back stays within the share of the day's driving it may take. */
    private function leavesTimeFor(array $stop, Accommodation $stay, TouristPreference $preference): bool
    {
        $limit = self::STAY_ROUND_TRIP_SHARE * (ItineraryScheduleBuilder::DRIVE_BUDGET_MINUTES[$preference->distance_pref] ?? ItineraryScheduleBuilder::DEFAULT_DRIVE_BUDGET_MINUTES);

        return 2 * $this->stayMinutes($this->placeOf($stay), $stop + ['region' => null], $preference) <= $limit;
    }

    /** The stops (coordinates) of the trip being planned; every stay path is held to the same limit from them. */
    private ?\Illuminate\Support\Collection $tripStops = null;

    private ?\App\Services\Recommendation\MealCoverage $mealCoverage = null;

    /**
     * One rule for every path that chooses a stay (the Remote multi-night planner excepted, see eligibleStays()): a stay more than
     * STAY_MAX_KM from any stop of the trip is passed over. A
     * night that would be left with no stay at all keeps its stays, so a spread-out trip is never left without somewhere to sleep.
     *
     * @param  array<int, \Illuminate\Support\Collection<int, Accommodation>>  $byNight
     * @return array<int, \Illuminate\Support\Collection<int, Accommodation>>
     */
    private function withinReachOfTrip(array $byNight): array
    {
        if ($this->tripStops === null || $this->tripStops->isEmpty()) {
            return $byNight;
        }

        foreach ($byNight as $night => $stays) {
            $near = $stays->reject(fn (Accommodation $s) => $this->tooFarFromTrip($s, $this->tripStops))->values();
            if ($near->isNotEmpty()) {
                $byNight[$night] = $near;
            }
        }

        return $byNight;
    }

    /**
     * Apriori: stays that past travellers paired with one of the stops, the strongest rule for each stay.
     *
     * @param  array<int, array{row: array, distance_km: float|null}>  $sequence
     * @return array<int, array>  stay id => rule (with the stop it was paired with as 'basis')
     */
    private function suggestedStays(array $sequence, TouristPreference $preference): array
    {
        [$wanted, $setting] = $this->statedStay($preference);
        $suggested = [];
        foreach ($sequence as $stop) {
            $destination = $stop['row']['destination'];
            foreach ($this->apriori->suggestionsFor('destination', $destination->id, 3, 'accommodation') as $rule) {
                if ($this->fitsStayPreference($rule['listing'], $wanted, $setting)
                    && (! isset($suggested[$rule['listing_id']]) || $rule['confidence'] > $suggested[$rule['listing_id']]['confidence'])) {
                    $suggested[$rule['listing_id']] = $rule + ['basis' => $destination->name];
                }
            }
        }

        return $suggested;
    }

    /**
     * A stay for each night of the trip, chosen for the whole trip at once.
     *
     * Night n is spent between day n's last stop and day n+1's first stop, so a stay costs the journey time from the
     * one plus the journey time to the other, estimated the way the schedule estimates every journey (detour factor,
     * the Samal ferry, the traveller's way of getting around). Changing stay costs a penalty in minutes, so the plan
     * with the least total of journeys plus changes wins, found exactly over all the nights at once (the cost of a
     * night depends on the previous night only through whether the stay changed). Ties keep the stay, then go to the
     * better-rated one, then the lower id, so the result never depends on the order of anything.
     *
     * $flexible false makes a change never worth it (Close Proximity, and the one-stay side of Commutable): the plan has
     * a single stay unless eligibility leaves no single stay for every night, in which case it has the fewest. $flexible
     * true uses the configured penalty (Remote, and the flexible side of Commutable).
     *
     * A stay that past travellers paired with one of the stops (an Apriori rule) replaces the stay of a block of
     * nights when it is eligible on all of them and costs no more than the Apriori band in total over the block: the
     * preference can never create a change of stay, only choose between stays that are equally good.
     *
     * @param  array<int, array{first: array, last: array}>  $anchors  day => where it starts and ends
     * @param  array<int, \Illuminate\Support\Collection<int, Accommodation>>  $eligible  night => stays
     * @param  array<int, array>  $suggested  stay id => Apriori rule
     * @return array<int, array{listing: Accommodation, rule: array|null}|null>  night => stay, null where nothing is eligible
     */
    private function planStays(array $anchors, array $eligible, TouristPreference $preference, array $suggested, bool $flexible, ?array $origin = null, ?callable $firstNightLate = null): array
    {
        $penalty = $flexible ? (int) config('itinerary.stays.transfer_penalty_minutes.far', 30) : self::STRICT_STAY_PENALTY;
        $band = (int) config('itinerary.stays.apriori_band_minutes', 15);
        $lastNight = array_key_last($eligible);
        $originPlace = $origin !== null ? ['lat' => $origin['lat'], 'lng' => $origin['lng'], 'region' => null] : null;

        $costs = [];
        $cost = function (int $night, Accommodation $stay) use (&$costs, $anchors, $preference, $flexible, $lastNight, $originPlace, $firstNightLate): int {
            if (isset($costs[$night][$stay->id])) {
                return $costs[$night][$stay->id];
            }
            $place = $this->placeOf($stay);
            $c = $this->stayMinutes($anchors[$night]['last'], $place, $preference)
                + $this->stayMinutes($place, $anchors[$night + 1]['first'], $preference);
            if ($flexible && $originPlace !== null && $night === $lastNight && $this->stayMode($preference) === 'far') {
                $finalDayDrive = $this->stayMinutes($place, $anchors[$night + 1]['first'], $preference)
                    + $this->stayMinutes($anchors[$night + 1]['first'], $originPlace, $preference);
                if ($finalDayDrive > ItineraryScheduleBuilder::MAX_DAILY_DRIVE_MINUTES) {
                    $c += self::STRICT_STAY_PENALTY + ($finalDayDrive - ItineraryScheduleBuilder::MAX_DAILY_DRIVE_MINUTES);
                }
            }

            // Stage C2: on an arrival day with no sightseeing, a stay the traveller would only reach after the latest dinner
            // time costs the minutes it is late plus one change of stay -- a late check-in is worth a transfer, but
            // a transfer is not worth a few minutes.
            if ($firstNightLate !== null && $night === 1) {
                $late = $firstNightLate($stay);
                if ($late > 0) {
                    $c += $late + (int) config('itinerary.stays.transfer_penalty_minutes.far', 30);
                }
            }

            return $costs[$night][$stay->id] = $c;
        };
        // A plan is compared by total minutes, then by fewer changes of stay, then by changing later rather than earlier
        // (the traveller keeps the stay they have as long as it costs nothing extra), then by rating and id.
        $order = fn (array $x, array $y): int => [...$x['key'], -(float) $x['stay']->rating, $x['stay']->id] <=> [...$y['key'], -(float) $y['stay']->rating, $y['stay']->id];
        // The eligible stays of each night by id, so nothing below searches a list.
        $stayById = array_map(fn ($stays) => $stays->keyBy('id')->all(), $eligible);

        // Blocks of consecutive nights that have at least one eligible stay; a night with none splits the trip.
        $segments = [];
        $run = [];
        foreach ($eligible as $night => $stays) {
            if ($stays->isNotEmpty()) {
                $run[] = $night;
            } elseif ($run !== []) {
                $segments[] = $run;
                $run = [];
            }
        }
        if ($run !== []) {
            $segments[] = $run;
        }

        $chosen = [];
        foreach ($segments as $segment) {
            $value = [];
            $from = [];
            foreach ($segment as $i => $night) {
                // The best stay of the night before to change from: the same for every stay of this night.
                $best = null;
                if ($i > 0) {
                    $entries = [];
                    foreach ($value[$i - 1] as $id => $key) {
                        $entries[] = ['key' => $key, 'stay' => $stayById[$segment[$i - 1]][$id]];
                    }
                    usort($entries, $order);
                    $best = $entries[0];
                    $switch = [$best['key'][0] + $penalty, $best['key'][1] + 1, $best['key'][2] + ($lastNight - $night + 1)];
                }
                foreach ($stayById[$night] as $id => $stay) {
                    $c = $cost($night, $stay);
                    if ($i === 0) {
                        $value[$i][$id] = [$c, 0, 0];

                        continue;
                    }
                    $keep = $value[$i - 1][$id] ?? null;
                    if ($keep !== null && $keep <= $switch) {
                        $value[$i][$id] = [$keep[0] + $c, $keep[1], $keep[2]];
                        $from[$i][$id] = $id;
                    } else {
                        $value[$i][$id] = [$switch[0] + $c, $switch[1], $switch[2]];
                        $from[$i][$id] = $best['stay']->id;
                    }
                }
            }
            $last = count($segment) - 1;
            $ends = [];
            foreach ($value[$last] as $id => $key) {
                $ends[] = ['key' => $key, 'stay' => $stayById[$segment[$last]][$id]];
            }
            usort($ends, $order);
            $id = $ends[0]['stay']->id;
            for ($i = $last; $i >= 0; $i--) {
                $chosen[$segment[$i]] = $stayById[$segment[$i]][$id];
                $id = $from[$i][$id] ?? $id;
            }
        }

        // Apriori, block by block: the same stay on consecutive nights is one block.
        if ($suggested !== []) {
            $nights = array_keys($chosen);
            sort($nights);
            $blocks = [];
            foreach ($nights as $night) {
                $tail = array_key_last($blocks);
                if ($tail !== null && end($blocks[$tail]) === $night - 1 && $chosen[$night]->id === $chosen[$night - 1]->id) {
                    $blocks[$tail][] = $night;
                } else {
                    $blocks[] = [$night];
                }
            }
            foreach ($blocks as $block) {
                $current = $chosen[$block[0]];
                $currentTotal = array_sum(array_map(fn (int $n) => $cost($n, $current), $block));
                $fits = [];
                foreach ($suggested as $stayId => $rule) {
                    $candidate = $stayById[$block[0]][$stayId] ?? null;
                    if (! $candidate || collect($block)->contains(fn (int $n) => ! isset($stayById[$n][$stayId]))) {
                        continue;
                    }
                    if (array_sum(array_map(fn (int $n) => $cost($n, $candidate), $block)) <= $currentTotal + $band) {
                        $fits[] = $rule;
                    }
                }
                if ($fits !== []) {
                    $pick = $this->weightedPick(collect($fits)->values(), $preference);
                    foreach ($block as $n) {
                        $chosen[$n] = $stayById[$n][$pick['listing_id']];
                    }
                }
            }
        }

        $plan = [];
        foreach (array_keys($eligible) as $night) {
            $stay = $chosen[$night] ?? null;
            $rule = $stay ? ($suggested[$stay->id] ?? null) : null;
            $plan[$night] = $stay ? ['listing' => $stay, 'rule' => $rule ? [
                'basis' => $rule['basis'], 'support' => $rule['support'], 'confidence' => $rule['confidence'], 'co_count' => $rule['co_count'],
            ] : null] : null;
        }

        return $plan;
    }

    /**
     * The stays for the stops the schedule is expected to fill each day with (a first plan, made before any day is built).
     *
     * @param  array<int, array{row: array, distance_km: float|null}>  $sequence
     * @param  array<int, array<int, string>>  $dayCapacities  day number => slot names
     * @return array<int, array{listing: Accommodation, rule: array|null}|null>|null  night => stay, or null when there is nothing to plan
     */
    private function pickStays(array $sequence, array $dayCapacities, TouristPreference $preference, array $origin, ?bool $flexible = null): ?array
    {
        if (count($dayCapacities) < 2 || $sequence === []) {
            return null;
        }

        $eligible = $this->eligibleStays($preference, count($dayCapacities) - 1);
        $plan = $this->planStays(
            $this->plannedAnchors($sequence, $dayCapacities, $origin),
            $eligible,
            $preference,
            $this->suggestedStays($sequence, $preference),
            $flexible ?? $this->stayMode($preference) === 'far',
            null,
            // An arrival day with no sightseeing: a stay reached only after the latest dinner time costs the minutes it is late (any trip, not only Remote).
            ($dayCapacities[1] ?? []) === [] ? $this->firstNightLateness($preference, $origin) : null,
        );

        return array_filter($plan) === [] ? null : $plan;
    }

    /**
     * Stage C2: minutes late a stay would be checked into on an arrival day with no sightseeing, for a Remote trip
     * (0 when on time). The projection is the builder's own (see ItineraryScheduleBuilder::projectArrivalDayCheckIn).
     */
    private function firstNightLateness(TouristPreference $preference, array $origin): callable
    {
        return function (Accommodation $stay) use ($preference, $origin): int {
            $checkIn = $this->schedule->projectArrivalDayCheckIn($preference, $origin, $stay);
            $limit = \Illuminate\Support\Carbon::parse(ItineraryScheduleBuilder::latestDinnerStart());

            return max(0, (int) round(($checkIn->getTimestamp() - $limit->getTimestamp()) / 60));
        };
    }

    /** @param  array<int, array|null>|null  $plan  @return array<int, int|null> night => stay id */
    private function stayIds(?array $plan): array
    {
        return array_map(fn ($s) => $s['listing']->id ?? null, $plan ?? []);
    }

    /** How many times the stay changes from one night to the next, ignoring nights with no stay. */
    private function stayChanges(?array $plan): int
    {
        $changes = 0;
        $previous = null;
        foreach ($this->stayIds($plan) as $id) {
            if ($id === null) {
                continue;
            }
            if ($previous !== null && $previous !== $id) {
                $changes++;
            }
            $previous = $id;
        }

        return $changes;
    }

    /**
     * After the first build: pick the stays again for the stops that were really placed, and keep the new plan only if
     * the itinerary built with it is better by the rules in StayPlanEvaluator. Bounded by config: one rebuild, plus one
     * comparison build for a Commutable trip. Each trial is a build in the database; whichever result is chosen is put
     * back from a copy of its rows, so nothing is built a second time to undo a trial.
     *
     * @param  callable(array): mixed  $build  builds the schedule for a sequence with the current $stays
     * @param  array<int, array{row: array, distance_km: float|null}>  $built  the sequence the itinerary was built from
     * @param  array<int, array{row: array, distance_km: float|null}>  $planned  the stops the trip set out to visit
     * @param  array<int, array<int, string>>  $dayCapacities
     * @return array<string, mixed>  the value for itineraries.stay_plan
     */
    private function settleStays(Itinerary $itinerary, callable $build, ?array &$stays, array $built, array $planned, TouristPreference $preference, array $dayCapacities, array $origin): array
    {
        $days = count($dayCapacities);
        $mode = $this->stayMode($preference);
        $evaluator = app(StayPlanEvaluator::class);
        $eligible = $this->eligibleStays($preference, $days - 1);
        $first = $evaluator->metrics($itinerary, $preference, $origin);
        $guard = ['decision' => 'not_needed', 'failed' => null, 'extra_builds' => 0, 'first' => $evaluator->summary($first), 'final' => null];

        $snapshot = fn (): array => $itinerary->items()->orderBy('id')->get()->map(fn ($r) => $r->getAttributes())->all();
        $restore = function (array $rows) use ($itinerary): void {
            $itinerary->items()->delete();
            $itinerary->unsetRelation('items');
            foreach (array_chunk($rows, 50) as $chunk) {
                \App\Models\ItineraryItem::insert($chunk);
            }
        };
        $extra = 0;
        $cap = (int) config('itinerary.stays.max_extra_builds', 2);
        $try = function (array $plan) use (&$stays, &$extra, $build, $built, $itinerary, $evaluator, $preference, $origin, $snapshot): array {
            $extra++;
            $stays = $plan;
            $itinerary->items()->delete();
            $itinerary->unsetRelation('items');
            $build($built);

            return ['stays' => $plan, 'rows' => $snapshot(), 'm' => $evaluator->metrics($itinerary, $preference, $origin)];
        };

        $current = ['stays' => $stays, 'rows' => null, 'm' => $first];
        $chosen = $current;

        if ($stays !== null && array_filter($eligible, fn ($s) => $s->isNotEmpty()) !== []) {
            $current['rows'] = $snapshot();
            $chosen = $current;
            $guardLastNight = $mode === 'far' && (
                ($first['drive'][$days] ?? 0) > ItineraryScheduleBuilder::MAX_DAILY_DRIVE_MINUTES
                || $itinerary->items()->where('day_number', $days)->where('kind', 'activity')->whereNotNull('destination_id')->doesntExist()
            );
            $anchors = $this->placedAnchors($itinerary, $days, $origin, $guardLastNight);
            $suggested = $this->suggestedStays($built, $preference);

            // Stage C2: a Remote trip whose arrival day holds no sightseeing and whose first night is a late check-in.
            $firstDayEmpty = $itinerary->items()->where('day_number', 1)->where('kind', 'activity')->whereNotNull('destination_id')->doesntExist();
            $nightOneLate = $mode === 'far' && $firstDayEmpty
                && $itinerary->items()->where('day_number', 1)->where('kind', 'overnight')->where('title', 'like', '%Late check-in%')->exists();
            $lateness = $nightOneLate ? $this->firstNightLateness($preference, $origin) : null;

            if ($mode !== 'moderate') {
                $plan = $this->planStays($anchors, $eligible, $preference, $suggested, $mode === 'far', $guardLastNight ? $origin : null, $lateness);
                if ($this->stayIds($plan) !== $this->stayIds($current['stays'])) {
                    $candidate = $try($plan);
                    [$ok, $failed] = $evaluator->accepts($first, $candidate['m'], $mode);
                    $guard['decision'] = $ok ? 'accepted' : (str_starts_with((string) $failed, 'H5') ? 'no_gain' : 'rejected');
                    // A late check-in the new stay removes is worth more than the cost comparison alone shows, as long
                    // as nothing else is worse (see StayPlanEvaluator::acceptsLateRepair).
                    if (! $ok && $lateness !== null && str_starts_with((string) $failed, 'H5')) {
                        [$repaired, $why] = $evaluator->acceptsLateRepair($first, $candidate['m']);
                        if ($repaired) {
                            $ok = true;
                            $failed = null;
                            $guard['decision'] = 'accepted_late_repair';
                        }
                    }
                    $guard['failed'] = $failed;
                    $chosen = $ok ? $candidate : $current;
                }
            } else {
                $single = $this->planStays($anchors, $eligible, $preference, $suggested, false);
                $flex = $this->planStays($anchors, $eligible, $preference, $suggested, true);

                if ($this->stayChanges($flex) === 0 || $this->stayIds($flex) === $this->stayIds($single)) {
                    // Nothing for a flexible plan to improve: one stay, settled on the stops placed.
                    if ($this->stayIds($single) !== $this->stayIds($current['stays'])) {
                        $candidate = $try($single);
                        [$ok, $failed] = $evaluator->accepts($first, $candidate['m'], $mode);
                        $guard['decision'] = $ok ? 'accepted' : (str_starts_with((string) $failed, 'H5') ? 'no_gain' : 'rejected');
                        $guard['failed'] = $failed;
                        $chosen = $ok ? $candidate : $current;
                    }
                } else {
                    // The flexible plan changes stay: build both and let the comparison decide (at most two extra builds).
                    $one = $this->stayIds($single) === $this->stayIds($current['stays']) ? $current : $try($single);
                    $flexible = $extra < $cap ? $try($flex) : null;
                    $guard['decision'] = 'kept_one_stay';
                    if ($flexible !== null) {
                        [$impractical, $why] = $evaluator->oneStayIsImpractical($one['m'], $flexible['m']);
                        if ($impractical) {
                            [$ok, $failed] = $evaluator->accepts($first, $flexible['m'], 'far');
                            if ($ok) {
                                $chosen = $flexible;
                                $guard['decision'] = 'accepted_flexible';
                                $guard['failed'] = $why;
                            } else {
                                $guard['failed'] = $failed;
                            }
                        }
                    }
                    if ($chosen === $current && $one !== $current) {
                        [$ok, $failed] = $evaluator->accepts($first, $one['m'], $mode);
                        $chosen = $ok ? $one : $current;
                        $guard['failed'] ??= $ok ? null : $failed;
                    }
                }
            }

            if ($extra > 0) {
                $restore($chosen['rows']);
                $stays = $chosen['stays'];
            }
        }

        $guard['extra_builds'] = $extra;
        $final = $chosen['m'];
        $guard['final'] = $evaluator->summary($final);

        return [
            'version' => 1,
            'mode' => $mode,
            'continuity' => [
                'nights' => $days - 1,
                'distinct_stays' => count(array_unique($final['stays'])),
                'transfers' => $final['transfers'],
            ],
            'notices' => $this->stayNotices($final, $planned, $days, $mode, $this->schedule->recordedAttempts($built, $stays, $dayCapacities), $preference),
            'guard' => $guard,
        ];
    }

    /**
     * What the traveller should be told: nights with no accredited stay, a Close Proximity trip that could not use one
     * stay all the way, and every destination the trip set out to visit but could not place, with the reason.
     *
     * A reason is only ever one the schedule builder recorded when it turned the place away (see
     * ItineraryScheduleBuilder::recordedAttempts). A place it never turned away on a recorded ground, or a build that
     * was not recorded, gets the reason 'not_recorded' and no attempts: the page then says only that it was not added.
     *
     * @param  array<int, array{row: array, distance_km: float|null}>  $planned
     * @param  array<int, array<int, array<string, mixed>>>|null  $attempts  the kept build's recorded attempts, by destination id
     * @return array<int, array<string, mixed>>
     */
    private function stayNotices(array $final, array $planned, int $days, string $mode, ?array $attempts = null, ?TouristPreference $preference = null): array
    {
        $notices = [];
        foreach (range(1, $days - 1) as $night) {
            if (! isset($final['stays'][$night])) {
                $notices[] = ['type' => 'no_stay_for_night', 'night' => $night];
            }
        }
        if ($mode === 'near' && count(array_unique($final['stays'])) > 1) {
            $notices[] = ['type' => 'no_single_stay_covers_trip'];
        }

        // A night outside the traveller's spending style. Above it: no accredited stay of the asked type was within the
        // ceiling on that night (StayBudget::apply keeps the cheapest then). Below it: no stay of the asked band was
        // available, so one of the next band down is planned (a Premium traveller given a Mid-range stay). Either way the
        // plan says so instead of passing it off as a fit.
        $budget = $preference?->budget;
        $ceiling = \App\Support\StayBudget::ceiling($budget);
        if (in_array($budget, \App\Support\StayBudget::BANDS, true) && $final['stays'] !== []) {
            $chosen = Accommodation::whereIn('id', array_values(array_unique($final['stays'])))->get()->keyBy('id');
            foreach ($final['stays'] as $night => $stayId) {
                $stay = $chosen->get($stayId);
                if ($stay === null || \App\Support\StayBudget::inBand($stay, $budget)) {
                    continue;
                }
                $over = ! \App\Support\StayBudget::fits($stay, $ceiling);
                $notices[] = [
                    'type' => $over ? 'stay_over_budget' : 'stay_below_budget', 'night' => $night, 'name' => $stay->name, 'budget' => $budget,
                    'limit' => $ceiling !== null ? (int) $ceiling : null, 'band' => \App\Support\StayBudget::bandLabel($budget),
                    'nightly_from' => (int) round(\App\Support\StayBudget::lowestNightly($stay)),
                ];
            }
        }

        // A stay of another type than the one asked for: none of that type was open and close enough to the trip.
        [$wanted, $setting] = $preference ? $this->statedStay($preference) : [null, null];
        if ($wanted !== null && $final['stays'] !== []) {
            foreach (Accommodation::whereIn('id', array_values(array_unique($final['stays'])))->orderBy('id')->get() as $stay) {
                if (! $this->fitsStayPreference($stay, $wanted, $setting) && ! ($setting !== null && in_array($stay->type, self::RESORT_TYPES, true))) {
                    $notices[] = ['type' => 'stay_other_type', 'name' => $stay->name, 'asked' => $wanted, 'stay_type' => $stay->type];
                }
            }
        }

        return array_merge($notices, $this->unplacedNotices($final['placed'], $planned, $attempts));
    }

    /**
     * One notice for every planned destination that is not among the placed ones, so none leaves the trip unmentioned.
     *
     * @param  array<int, int>  $placedIds
     * @param  array<int, array{row: array, distance_km: float|null}>  $planned
     * @param  array<int, array<int, array<string, mixed>>>|null  $attempts
     * @return array<int, array<string, mixed>>
     */
    private function unplacedNotices(array $placedIds, array $planned, ?array $attempts): array
    {
        $notices = [];
        foreach ($planned as $entry) {
            $destination = $entry['row']['destination'];
            if (in_array($destination->id, $placedIds, true)) {
                continue;
            }
            $found = $attempts[$destination->id] ?? [];
            $notices[] = [
                'type' => 'unplaced_destination',
                'destination_id' => $destination->id,
                'name' => $destination->name,
                'reason' => $found === [] ? 'not_recorded' : $this->mainCause($found),
                'attempts' => $found,
            ];
        }

        return $notices;
    }

    /** The most telling of the recorded causes: a place that is shut says more than a day that was full. */
    private function mainCause(array $attempts): string
    {
        $order = ['closed_that_day', 'outside_opening_hours', 'would_end_after_cutoff', 'would_return_after_2000', 'would_reach_stay_after_2000', 'drive_budget_reached', 'drive_too_long_for_health', 'day_full', 'no_sightseeing_time_that_day'];
        $causes = array_column($attempts, 'cause');

        foreach ($order as $cause) {
            if (in_array($cause, $causes, true)) {
                return $cause;
            }
        }

        return 'not_recorded';
    }

    /** Is this stay accredited on the given night? See pickStays. A stay with no record at all is not ruled out here. */
    private function accreditedOn(Accommodation $stay, \Illuminate\Support\Carbon $night): bool
    {
        $records = $stay->accreditationRecords;

        if ($records->isEmpty()) {
            return true;
        }

        return $records->contains(fn ($r) => $r->status !== 'Expired'
            && ($r->expiration_date === null || $r->expiration_date->toDateString() >= $night->toDateString() || AccreditationGrace::covers($night)));
    }

    /** How much the stop farthest from a candidate stay counts, next to the total of all stops (see pickAccommodation). */
    private const STAY_FARTHEST_WEIGHT = 2.0;

    /**
     * Suggests a nearby accommodation using Apriori co-visitation, falling back
     * to the traveller's stated accommodation preference.
     *
     * Returns the rule that produced it as well as the listing, so the
     * itinerary can show WHY this stay was suggested -- an association rule
     * with no support or confidence attached is an assertion, not evidence.
     *
     * @return array{listing: Accommodation, rule: array|null}|null
     */
    private function pickAccommodation(array $dayStops, TouristPreference $preference): ?array
    {
        $wanted = $preference->accommodation_pref;
        $wanted = ($wanted && $wanted !== 'Any') ? $wanted : null;
        $setting = $this->wantedResortSetting($preference);
        $mappedStops = $this->mappedStopCoordinates($dayStops);
        foreach ($dayStops as $stop) {
            $destination = $stop['row']['destination'];
            $suggestions = $this->apriori->suggestionsFor('destination', $destination->id, 3, 'accommodation')
                /*
                 * The stated accommodation type is a requirement, not a hint.
                 * Apriori only knows what past tourists happened to pair with a
                 * destination, and every accommodation it can suggest in this
                 * catalogue is a Beach Resort -- so a traveller who asked for a
                 * Hotel was handed Pearl Farm Beach Resort purely because Samal
                 * Island is popular. This preference used to be consulted only
                 * in the catalogue query below, which any destination carrying
                 * a co-visitation rule never reached. A soft historical signal
                 * must not overrule a hard stated one: when nothing Apriori
                 * suggests fits, fall through and book from the catalogue
                 * instead of quietly ignoring what was asked for.
                 */
                ->filter(fn ($rule) => $this->fitsStayPreference($rule['listing'], $wanted, $setting))
                // Past travellers pairing a stay with the FIRST stop says nothing about the other days: a stay more than
                // this far from any stop of the trip is passed over for one chosen by distance below.
                ->filter(fn ($rule) => ! $this->tooFarFromTrip($rule['listing'], $mappedStops))
                // The spending style decides too: past travellers pairing a stay with this stop does not put it in the asked
                // price band (neither a dearer one for a Budget-Friendly traveller nor a cheaper one for a Premium one).
                ->filter(fn ($rule) => \App\Support\StayBudget::inBand($rule['listing'], $preference->budget))
                ->values();

            if ($suggestions->isNotEmpty()) {
                $rule = $this->weightedPick($suggestions, $preference);

                return [
                    'listing' => $rule['listing'],
                    'rule' => [
                        'basis' => $destination->name,
                        'support' => $rule['support'],
                        'confidence' => $rule['confidence'],
                        'co_count' => $rule['co_count'],
                    ],
                ];
            }
        }

        $query = \App\Support\OfficialOnlyMode::apply(Accommodation::where('is_accredited', true)->whereNull('archived_at')->availableForTrip());
        if ($setting !== null) {
            $query->whereIn('type', self::RESORT_TYPES)->withResortSetting($setting);
        } elseif ($wanted !== null) {
            $query->where('type', $wanted);
        }

        /*
         * Prefer a stay we can actually place on the map, and place it to
         * minimise the total distance back to it across the whole trip --
         * not the distance to the average of the stops' coordinates. The
         * two sound alike but are not the same thing: a single far-flung
         * stop (a "willing to travel far" trip that includes Dahican Beach,
         * ~68 km out on its own) drags a centroid out to a point that isn't
         * actually near anything, and the accommodation nearest to *that*
         * empty patch of map is not the one that minimises real travel. The
         * sum of distances to every stop does not have this failure mode.
         *
         * Picking by rating alone here (every listing in this catalogue is
         * tied at 0.0, so in practice "first matching row") could -- and
         * did -- land on a stay across a strait from where the day's stops
         * actually are: a traveller sequenced onto the mainland for the
         * afternoon got booked back onto Samal Island for the night, adding
         * a return ferry crossing nothing about the plan called for. Rating
         * still breaks ties among stays at similar total distance; an
         * unlocatable stay is still offered rather than none at all.
         */
        $mapped = $mappedStops->isNotEmpty() ? (clone $query)->whereNotNull('latitude')->whereNotNull('longitude')->get() : null;
        // Only stays of the asked price band are weighed by distance; when none is, the next band down, then the cheapest.
        $mapped = $mapped !== null ? \App\Support\StayBudget::apply($mapped, $preference->budget)['stays'] : null;
        $withinBudget = fn ($q) => \App\Support\StayBudget::apply($q->orderByDesc('rating')->get(), $preference->budget)['stays']->first();
        // The same limit as every other path; if nothing is within it, the closest stay is still offered.
        $withinReach = $mapped?->reject(fn (Accommodation $a) => $this->tooFarFromTrip($a, $mappedStops))->values();
        $listing = $mapped !== null
                ? ($withinReach->isNotEmpty() ? $withinReach : $mapped)
                    ->sortBy(function (Accommodation $a) use ($mappedStops) {
                        $distances = $mappedStops->map(fn (array $stop) => $this->haversineKm(
                            (float) $a->latitude, (float) $a->longitude, $stop['lat'], $stop['lng']
                        ));

                        // The total keeps the stay central; adding the farthest stop stops it being picked where one
                        // day's stop is an hours-long drive away while the others are close.
                        return $distances->sum() + self::STAY_FARTHEST_WEIGHT * $distances->max();
                    })
                    ->first()
                : null;

        $listing ??= $withinBudget((clone $query)->whereNotNull('latitude')->whereNotNull('longitude'))
            ?? $withinBudget($query)
            // No resort of that setting is available: a resort of any setting is still closer to the ask than a hotel.
            ?? ($setting !== null
                ? $withinBudget(\App\Support\OfficialOnlyMode::apply(Accommodation::where('is_accredited', true)->whereNull('archived_at')->availableForTrip())
                    ->whereIn('type', self::RESORT_TYPES))
                : null)
            ?? $withinBudget(\App\Support\OfficialOnlyMode::apply(Accommodation::where('is_accredited', true)->whereNull('archived_at')->availableForTrip()));

        return $listing ? ['listing' => $listing, 'rule' => null] : null;
    }

    /** What counts as a resort when a traveller asks for one by setting: an island resort is filed as a Beach Resort. */
    private const RESORT_TYPES = ['Resort', 'Beach Resort'];

    /** The resort setting the traveller asked for, if they asked for a resort and named a setting we know. */
    private function wantedResortSetting(TouristPreference $preference): ?string
    {
        return $preference->accommodation_pref === 'Resort'
            && in_array($preference->resort_setting, Accommodation::RESORT_SETTINGS, true)
            ? $preference->resort_setting
            : null;
    }

    /** Whether a listing satisfies the stated accommodation type and, for resorts, the stated setting. */
    private function fitsStayPreference(Accommodation $stay, ?string $wanted, ?string $setting): bool
    {
        if ($setting !== null) {
            return in_array($stay->type, self::RESORT_TYPES, true)
                && (($setting === 'Beach' && $stay->type === 'Beach Resort') || in_array($setting, $stay->resortSettingList(), true));
        }

        return $wanted === null || $stay->type === $wanted;
    }

    /** The farthest a suggested stay may be from any sightseeing stop of the trip, in km. */
    private const STAY_MAX_KM = 60.0;

    /** True when a mapped stay is over STAY_MAX_KM from some stop; a stay with no position is never ruled out. */
    private function tooFarFromTrip(Accommodation $stay, \Illuminate\Support\Collection $mappedStops): bool
    {
        if ($stay->latitude === null || $stay->longitude === null || $mappedStops->isEmpty()) {
            return false;
        }

        return $mappedStops->contains(fn (array $stop) => $this->haversineKm(
            (float) $stay->latitude, (float) $stay->longitude, $stop['lat'], $stop['lng']
        ) > self::STAY_MAX_KM);
    }

    /**
     * The coordinates of every stop that has them, or an empty collection
     * when none do -- the same "unknown means unknown, not the equator"
     * rule applied everywhere else a stop's position is needed.
     *
     * @param  array<int, array{row: array, distance_km: float|null}>  $dayStops
     * @return \Illuminate\Support\Collection<int, array{lat: float, lng: float}>
     */
    private function mappedStopCoordinates(array $dayStops): \Illuminate\Support\Collection
    {
        $mapped = collect($dayStops)
            ->map(fn (array $stop) => $stop['row']['destination'])
            ->filter(fn ($destination) => $destination->latitude !== null && $destination->longitude !== null);

        return $mapped->map(fn ($destination) => [
            'lat' => (float) $destination->latitude,
            'lng' => (float) $destination->longitude,
            'region' => $this->placeOf($destination)['region'],   // so a stay across the water is costed with its ferry
        ]);
    }

    /**
     * Chooses among several Apriori-suggested accommodations, weighted by
     * confidence, on a seed that changes when the traveller regenerates.
     *
     * suggestionsFor() always returned the single highest-confidence rule
     * before this: whichever accommodation happened to have the strongest
     * historical pairing with a popular destination (Samal Island -> BlueJaz
     * Beach Resort, 59% confidence) won every single time that destination
     * appeared, regardless of how many times the plan was regenerated --
     * real alternatives with real support (Pearl Farm Beach Resort at 31%,
     * Paradise Island at 16%) never got a chance. Destination ranking
     * already solves this exact "always the same pick" problem with a
     * variation-seeded tie-break (see ContentBasedRecommendationService);
     * this applies the same idea here; a weighted draw rather than a plain
     * tie-break because these confidences are genuinely different, not tied.
     *
     * @param  \Illuminate\Support\Collection<int, array{listing_id: int, confidence: float}>  $suggestions  sorted by confidence, already non-empty
     * @return array{listing: Accommodation, support: float, confidence: float, co_count: int}
     */
    private function weightedPick($suggestions, TouristPreference $preference): array
    {
        $totalConfidence = $suggestions->sum('confidence');

        // All-zero confidence can't be weighted meaningfully; keep the
        // strongest suggestion rather than divide by zero.
        if ($totalConfidence <= 0) {
            return $suggestions->first();
        }

        $seed = crc32($suggestions->first()['listing_id'].':'.((int) $preference->variation));
        $threshold = ($seed % 10000 / 10000) * $totalConfidence;

        $cumulative = 0.0;
        foreach ($suggestions as $rule) {
            $cumulative += $rule['confidence'];
            if ($threshold < $cumulative) {
                return $rule;
            }
        }

        return $suggestions->last();
    }
}
