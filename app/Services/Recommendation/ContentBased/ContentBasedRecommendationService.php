<?php

namespace App\Services\Recommendation\ContentBased;

use App\Models\Destination;
use App\Models\Region;
use App\Models\TouristHealthProfile;
use App\Models\TouristPreference;
use App\Services\Embeddings\InterestEmbeddingService;
use Illuminate\Support\Collection;
use App\Services\Recommendation\Itinerary\ItineraryScheduleBuilder;
use App\Services\Recommendation\Travel\TravelTimeEstimator;
use App\Services\Recommendation\Apriori\AprioriService;
use App\Services\Recommendation\Travel\TransportMode;

/**
 * Content-Based Recommendation module (manuscript Sec. 2.3.3).
 *
 * Runs in two clearly separate stages, in this order:
 *
 *   STAGE 1 -- RANGE (candidatesWithinRange()): narrows the catalogue to
 *   destinations within the traveller's chosen travel range of their
 *   baseline. This is a hard geographic gate, not a score: a destination
 *   outside the traveller's stated range is not a candidate at all, so a
 *   highly rated but distant place can no longer outrank a closer, merely
 *   decent one just because distance used to be blended in as one soft
 *   factor among several.
 *
 *   STAGE 2 -- MATCH (the rest of rank()): scores only what survived Stage 1
 *   against the traveller's other preferences, computing a Destination
 *   Recommendation Score (DRS) from five weighted factors:
 *     DRS = (PM x 0.30) + (RS x 0.20) + (PS x 0.20) + (DS x 0.15) + (AS x 0.15)   -- Equation 3
 *
 * PM (Preference Match) is itself a weighted sum across nine preference
 * categories (Table 5), scaled to a 1-5 range (Equation 1-2). DS (Distance
 * Score) still runs here too, on the survivors of Stage 1 -- it is now a
 * fine-grained tiebreaker ("closer is still slightly better within the
 * range you chose"), not the thing deciding who is even considered.
 *
 * A few preference categories (Travel Purpose, Visitor Type, Accommodation
 * Type, Demographic) have no direct counterpart on the Destination schema.
 * Where the manuscript doesn't specify the exact data mapping, this class
 * uses a documented, deterministic heuristic per category rather than
 * leaving the factor unscored.
 *
 * Sequencing the survivors into a day-by-day route (Nearest Neighbour +
 * Haversine) is a separate concern entirely and lives in
 * ItineraryGenerationService -- this class only ever decides WHICH
 * destinations are suitable, never in what ORDER to visit them.
 */
class ContentBasedRecommendationService
{
    /** @var array<int, array{lat: float, lng: float}|null> */
    private array $regionCentroids = [];

    /**
     * Whether the last rank() call had to widen past the traveller's chosen
     * range to find enough destinations, and which range it settled on.
     *
     * A handful of provinces have very few accredited destinations in this
     * catalogue (Davao Oriental had exactly one at the time of writing), so a
     * strict "within the city" filter from a baseline there can otherwise
     * return nothing at all. Exposed as a side value rather than changing
     * rank()'s return shape, which every existing caller already destructures
     * as a flat list of scored rows.
     */
    public ?string $lastRangeTierUsed = null;

    public bool $lastRangeWidened = false;

    /** How many places a widened Close or Commutable range left out because their round trip would not fit the day's driving ceiling. */
    public int $lastRangeCappedCount = 0;

    /**
     * Table 5. Preference Category Weights (sum = 100).
     *
     * Every category that can differ from one destination to the next now carries weight:
     *   - travel purpose, visitor type and duration of stay are scored per destination (see PreferenceFit): the
     *     type of place against the reason for the trip, how widely visited it is against first-time or returning,
     *     and how long it takes against how long the stay is;
     *   - accommodation type is the same for every destination (it chooses the stay, in the itinerary), so it is
     *     kept small and does not reorder places;
     *   - demographic stays at 0: multi-select demographic groups are not part of the schema.
     * Interest gave up eight points to make room. It still comes first in the ranking, see rank().
     *   - food restrictions: 5 points (final design). Binary matching of the traveller's selected restrictions against the restaurants
     *     near the place, see FoodRestrictionMatch. They were found by taking 1 point each from travel purpose, budget and distance and
     *     2 from interest (the four largest categories, about 7-9% of their weight each), so the order of importance is unchanged and the
     *     total stays exactly 100. Where the category does not apply (None selected, or nothing is known about food near the place) its
     *     5 points are left out and the other categories are scaled to fill the 100, so nothing is scored as zero for being unknown.
     */
    private const PM_WEIGHTS = [
        'travel_purpose' => 14,
        'visitor_type' => 8,
        'budget' => 14,
        'accommodation_type' => 7,
        'duration_of_stay' => 8,
        'distance' => 14,
        'health_accessibility' => 10,
        'interest' => 20,
        'demographic' => 0,
        'food_restrictions' => 5,
    ];

    /** Equation 3 factor weights. */
    private const DRS_WEIGHTS = [
        'pm' => 0.30,
        'rs' => 0.20,
        'ps' => 0.20,
        'ds' => 0.15,
        'as' => 0.15,
    ];

    /**
     * The score for a factor we have no data on.
     *
     * Midpoint of the 1-5 scale. The catalogue is mostly DOT-accredited
     * listings imported without ratings, tags or coordinates, and scoring those
     * gaps as 0 treated "we have not recorded this yet" as "this place is bad".
     * Every one of the 17 imported destinations came out on exactly 2.09 and
     * could never reach the top of a ranking, which is why the same eight
     * seeded places appeared in every itinerary.
     */
    private const NEUTRAL_SCORE = 3.0;

    /** How many survey respondents reported visiting each candidate, as a fraction of the most visited (0 to 1). */
    private array $visitShare = [];

    /** The Food Restrictions category for the plan being ranked (see FoodRestrictionMatch). */
    private ?FoodRestrictionMatch $foodMatch = null;

    /** The same idea on the 0-1 scale the Preference Match categories use. */
    private const NEUTRAL_SIMILARITY = 0.5;

    /**
     * Prior weight for the ratings and popularity shrinkage, in reviews.
     *
     * A listing with one glowing review should not outrank one with fifty good
     * ones, and a listing with none should sit at the middle rather than the
     * bottom. Scores are pulled towards the neutral value with a strength that
     * decays as real reviews accumulate.
     */
    private const REVIEW_PRIOR = 5;

    /**
     * How far to trust a distance derived from a region centroid rather than
     * from the listing's own coordinates. Half weight: enough that being in the
     * traveller's region still counts for something, not so much that an
     * unmapped listing outranks one whose position is known.
     */
    private const APPROXIMATION_TRUST = 0.5;

    /** Maps a destination's type to the interest vocabulary, for listings carrying no category tags. */
    private const TYPE_TO_INTEREST = [
        'Beach & Leisure' => 'Beach & Island',
        'Beach & Surfing' => 'Beach & Island',
        'Nature & Adventure' => 'Nature & Adventure',
        'Nature & Leisure' => 'Nature & Adventure',
        'Adventure & Hiking' => 'Hiking & Trekking',
        'Wildlife' => 'Wildlife',
        'Cultural Heritage' => 'Cultural Heritage',
        'Farm Tourism' => 'Nature & Adventure',
        'Wellness & Spa' => 'Relaxation & Wellness',
        'Sports & Recreation' => 'Nature & Adventure',
        'Events & Conventions' => 'Cultural Heritage',
    ];

    /**
     * The listing types that count as a given tourist-facing interest.
     *
     * The inverse of TYPE_TO_INTEREST, exposed so the catalogue's browse
     * filters can resolve an interest the same way the recommender does. An
     * interest covers several types -- "Beach & Island" is stored as both
     * "Beach & Leisure" and "Beach & Surfing" -- so a plain equality filter on
     * `type` silently returned nothing for it. Keeping one owner of this
     * vocabulary is the point: if searching for Beach & Island and being
     * recommended Beach & Island ever disagreed, one of them would be wrong.
     *
     * The interest itself is always included, because the packages table
     * stores the interest names directly as its own types.
     *
     * @return array<int, string>
     */
    public static function typesForInterest(string $interest): array
    {
        $types = array_keys(self::TYPE_TO_INTEREST, $interest, true);
        $types[] = $interest;

        return array_values(array_unique($types));
    }

    /**
     * The category tags that count as a given tourist-facing interest (lower case), the same words the ranking
     * matches, exposed so a plan can be checked against the interests it was asked to cover.
     *
     * @return array<int, string>
     */
    public static function tagsForInterest(string $interest): array
    {
        return self::INTEREST_TAG_MAP[$interest] ?? [];
    }

    /**
     * Stage 1's hard range gates, keyed the same way as distance_pref.
     *
     * Distinct from DISTANCE_BUCKETS above: those SCORE how well an already
     * -eligible destination's distance suits the preference; these decide
     * eligibility in the first place, before scoring runs at all.
     *
     * Close proximity is 5 km: the places around the traveller's start, a short ride between stops. Commutable is
     * a day trip to a nearby town, and how far that is depends on how the traveller gets about (see
     * COMMUTABLE_RADIUS_KM): a jeepney rider reaches 15 km in a day without it being all travelling, a car 50 km.
     * Remote is left uncapped: the catalogue holds nothing outside Davao Region to begin with, so no cap already
     * means exactly what was asked for -- the whole region, nothing more. The same radii grade the distance score,
     * so a place counts as "near" or "commutable" by the same measure that lets it into the trip.
     */
    public const RANGE_RADIUS_KM = [
        'near' => 5.0,
        'moderate' => 50.0,   // the widest commutable radius; the one in force depends on the transport mode
        'far' => null,
    ];

    /**
     * The commutable radius by how the traveller gets about: the slowest mode reaches 15 km, a private vehicle or a
     * tour operator 50 km, a taxi in between (the fare, more than the pace, limits it). An unanswered or unknown
     * mode is the personal car, as everywhere else (TransportMode::resolve()).
     */
    public const COMMUTABLE_RADIUS_KM = [
        TransportMode::JEEP => 15.0,
        TransportMode::TAXI => 30.0,
        TransportMode::TOUR_OPERATOR => 50.0,
        TransportMode::PERSONAL_CAR => 50.0,
        TransportMode::RENTAL_CAR => 50.0,
    ];

    /** The radius in km that a distance choice allows with this way of travelling, or null for no limit. */
    public static function radiusKm(?string $tier, ?string $mode = null): ?float
    {
        if ($tier === 'moderate') {
            return self::COMMUTABLE_RADIUS_KM[TransportMode::resolve($mode)] ?? self::RANGE_RADIUS_KM['moderate'];
        }

        return self::RANGE_RADIUS_KM[$tier] ?? null;
    }

    /** What a distance choice means in words, for the form: the numbers the gate really applies. */
    public static function rangeLabel(string $tier): string
    {
        return match ($tier) {
            'near' => 'about '.(int) self::RANGE_RADIUS_KM['near'].' km',
            'moderate' => (int) min(self::COMMUTABLE_RADIUS_KM).'–'.(int) max(self::COMMUTABLE_RADIUS_KM).' km',
            default => 'no limit',
        };
    }

    /**
     * Rough target for how many destinations a trip needs, used only to
     * decide whether a range has to widen (see candidatesWithinRange()).
     * Matches ItineraryGenerationService::DESTINATIONS_PER_DAY -- duplicated
     * rather than shared, since the two classes are otherwise deliberately
     * decoupled and this is the only number either needs from the other.
     */
    private const TARGET_STOPS_PER_DAY = 2;

    /**
     * Where a trip is measured from when the traveller has not shared a position: the Davao City centre, the
     * same starting point the itinerary itself is ordered and timed from (ItineraryGenerationService).
     */
    public const DEFAULT_ORIGIN_LAT = 7.0731;

    public const DEFAULT_ORIGIN_LNG = 125.6128;

    /**
     * Approximate centre of a Davao Region province/city, used as the LAST
     * resort in regionCentroid() -- only when none of that region's own
     * destinations have coordinates to average.
     *
     * Without this, a destination in one of these provinces had NO distance
     * at all, and Stage 1's range filter treats "unknown" as "cannot judge,
     * let it through regardless of range" -- the right call for a place we
     * merely lack extra detail on, but wrong here: it let two genuinely
     * distant Davao del Norte listings (the Tagum area, ~71 km from a Mati
     * City baseline -- outside "within the city," inside "moderate") pass
     * every single tier including "within the city," while closer,
     * better-mapped Davao City destinations were correctly excluded.
     *
     * These are real, geocoded provincial capitals (confirmed live against
     * the address-autocomplete endpoint this feature already uses), not
     * guesses, and only cover the three regions with zero mapped
     * destinations of their own at the time of writing. A region that gains
     * even one mapped destination no longer needs an entry here -- the
     * dynamic sibling-average in regionCentroid() takes over automatically,
     * since it is tried first.
     */
    private const REGION_FALLBACK_CENTRE = [
        'Davao del Norte' => ['lat' => 7.4471, 'lng' => 125.8095],   // Tagum City
        'Davao de Oro' => ['lat' => 7.6022, 'lng' => 125.9688],       // Nabunturan
        'Davao Occidental' => ['lat' => 6.4144, 'lng' => 125.6109],   // Malita
    ];

    /** Maps tourist-facing interest/activity options to the free-form category tags seeded on destinations. */
    private const INTEREST_TAG_MAP = [
        'Beach & Island' => ['beach', 'island hopping', 'surfing', 'turtle sanctuary'],
        'Nature & Adventure' => ['nature', 'zipline', 'cool climate', 'garden', 'adventure'],
        'Cultural Heritage' => ['cultural heritage', 'city center'],
        'Wildlife' => ['wildlife', 'conservation'],
        'Food Tourism' => ['food', 'culinary'],
        'Shopping & Souvenirs' => ['shopping', 'souvenir'],
        'Hiking & Trekking' => ['hiking', 'highest peak', 'trekking'],
        'Relaxation & Wellness' => ['chocolate experience', 'family friendly', 'relaxation'],
    ];

    private const BUDGET_ORDER = ['Free' => 0, 'Budget-Friendly' => 1, 'Mid-range' => 2, 'Premium' => 3];

    /**
     * Rank candidate destinations for a stated set of travel preferences.
     *
     * Two stages, in order (see the class docblock): first candidatesWithinRange()
     * narrows the pool to the traveller's chosen distance_pref range of their
     * baseline -- a hard geographic filter -- then every destination that
     * survives is scored against everything else they asked for. Distance is
     * therefore never allowed to be outscored by popularity: a far, highly
     * rated destination is not merely penalised, it is not a candidate at all
     * unless the range itself had to widen to find enough places to visit.
     *
     * The health/accessibility answers come off the preference itself: they
     * are given while planning the trip, and there is no account to hang them
     * on. A visitor who skips those questions simply scores that dimension as
     * "no structured need".
     *
     * @return Collection<int, array{destination: Destination, pm: float, rs: float, ps: float, ds: float, as: float, drs: float}>
     */
    public function rank(TouristPreference $preference, ?Collection $candidates = null): Collection
    {
        // Places closed on the traveller's dates (their own status, or a danger
        // advisory) are not candidates at all: a closed place must not be recommended.
        // The whole catalogue is being ranked to plan a trip (not a given list of places to score).
        $planning = $candidates === null;
        $candidates ??= \App\Support\OfficialOnlyMode::apply(Destination::query()
            ->where('is_accredited', true)
            ->whereNull('archived_at')
            ->availableDuring(...$preference->travelWindow())
            ->with('tags'))
            ->get();

        if ($candidates->isEmpty()) {
            return collect();
        }

        // Before anything is scored: drop what is not somewhere to sightsee.
        $candidates = $this->sightseeingCandidates($candidates, $preference);

        // Then what the traveller did not ask for. Before the range below, so that a range with too few beaches widens
        // to reach more beaches instead of filling the trip with whatever else is near.
        if ($planning) {
            $candidates = $this->candidatesOfInterest($candidates, $preference);
        }

        if ($candidates->isEmpty()) {
            return collect();
        }

        // STAGE 1: where can this trip go, before asking what it should
        // contain. See candidatesWithinRange().
        $candidates = $this->candidatesWithinRange($candidates, $preference);
        if ($planning && $this->lastRangeWidened) {
            $candidates = $this->nearestOfInterest($candidates, $preference);
        }

        if ($candidates->isEmpty()) {
            return collect();
        }

        // STAGE 2, from here on: match what survived Stage 1 against every
        // other preference. $maxReviewCount and $catalogueMean are computed
        // over the range-filtered pool, not the whole catalogue -- "most
        // popular among what's actually in range" is the honest comparison.
        $maxReviewCount = max($candidates->max('review_count'), 1);

        // The mean of the listings that actually have reviews. An unrated
        // listing rests here rather than at zero.
        $rated = $candidates->filter(fn (Destination $d) => (int) $d->review_count > 0);
        $catalogueMean = $rated->isEmpty()
            ? self::NEUTRAL_SCORE
            : (float) $rated->avg('rating');
        $selectedActivities = $preference->activities->pluck('activity')->all();
        $selectedAmenities = $preference->amenities->pluck('amenity')->all();
        $healthProfile = $preference->healthProfile()->with('conditions')->first();
        // A traveller with a condition where exertion is a risk (and who did not pick Hiking & Trekking) gets strenuous
        // places last: still there if nothing else is in range, but never ahead of a gentler one. Outside the DRS.
        $avoidStrenuous = \App\Support\HealthNeeds::avoidsStrenuous(\App\Support\HealthNeeds::conditions($healthProfile), $preference);
        $healthConditions = \App\Support\HealthNeeds::conditions($healthProfile);

        // How well each place matches the picked interests by meaning (the embedding model), or null when
        // the vectors are not there, in which case the keyword method below is used for everything.
        $semanticFit = app(InterestEmbeddingService::class)->fitFor($selectedActivities, $candidates);

        $this->visitShare = $this->visitShares($candidates);
        $this->foodMatch = new FoodRestrictionMatch(\App\Support\FoodRestrictions::for($preference),
            app(\App\Services\Recommendation\FoodRestrictionContext::class)->forPreference($preference), $preference->travelWindow()[0]);

        return $candidates
            ->map(function (Destination $destination) use ($preference, $maxReviewCount, $catalogueMean, $selectedActivities, $selectedAmenities, $healthProfile, $semanticFit, $avoidStrenuous, $healthConditions) {
                $pm = $this->preferenceMatch($destination, $preference, $selectedActivities, $healthProfile, $semanticFit?->get($destination->id));
                $rs = $this->ratingsScore($destination, $catalogueMean);
                $ps = $this->popularityScore($destination, $maxReviewCount);
                $ds = $this->distanceScore($destination, $preference);
                $as = $this->amenitiesScore($destination, $selectedAmenities);

                $drs = ($pm * self::DRS_WEIGHTS['pm'])
                    + ($rs * self::DRS_WEIGHTS['rs'])
                    + ($ps * self::DRS_WEIGHTS['ps'])
                    + ($ds * self::DRS_WEIGHTS['ds'])
                    + ($as * self::DRS_WEIGHTS['as']);

                return [
                    'strenuous' => $healthConditions !== [] && \App\Support\HealthNeeds::isHardFor($destination, $healthConditions, $preference),
                    // How well this place fits the interests the traveller picked (1 when none were
                    // picked). Not part of the DRS; it orders the ranking, see the sort below.
                    'interest_fit' => $semanticFit?->get($destination->id) ?? $this->interestSimilarity(
                        $destination->tags->where('kind', 'category')->pluck('value')->map(fn ($v) => strtolower($v))->all(),
                        $selectedActivities,
                        $destination->type,
                    ),
                    // Which method produced interest_fit: 'semantic' is relative to the other candidates
                    // (best match 1, worst 0), 'keyword' is the share of picked interests the place covers.
                    'interest_source' => $semanticFit?->has($destination->id) ? 'semantic' : 'keyword',
                    'destination' => $destination,
                    'pm' => round($pm, 2),
                    'rs' => round($rs, 2),
                    'ps' => round($ps, 2),
                    'ds' => round($ds, 2),
                    'as' => round($as, 2),
                    'drs' => round($drs, 2),
                ];
            })
            /*
             * Sort by score, then break ties deterministically on a seed that
             * changes when the traveller asks for a fresh plan.
             *
             * Large groups of destinations score identically because nothing
             * has been recorded to tell them apart, and resolving those by
             * database id handed the win to the same listing every time. Only
             * equals are reordered: anything the score can distinguish keeps
             * its place, and a given seed always produces the same ranking, so
             * a plan is still reproducible.
             */
            ->sortBy([
                /*
                 * What the traveller asked for comes first. A ten-point distance
                 * score is worth more than any interest match in the DRS, so a
                 * nearby nature park outranked the beach a traveller had picked
                 * (Samal Island scored 4.25 on preference match against Eden's
                 * 3.5, and still finished below it). Ordering by interest fit
                 * first, then by DRS, puts places that fit the chosen interests
                 * ahead of those that do not, and DRS still decides the order
                 * within each group. With no interests picked every place fits
                 * equally, so this changes nothing.
                 *
                 * The groups are tiers (fits well, fits somewhat, does not fit), not the raw fit. Sorting on the
                 * raw fit, which is a different number for almost every place, made it the only thing that ever
                 * mattered and left no room for the other answers (purpose, visitor type, stay length, budget,
                 * distance) to change the order of places that fit the interests about equally well.
                 */
                fn (array $a, array $b) => $a['strenuous'] <=> $b['strenuous'],
                fn (array $a, array $b) => $this->interestTier($b['interest_fit']) <=> $this->interestTier($a['interest_fit']),
                fn (array $a, array $b) => $b['drs'] <=> $a['drs'],
                fn (array $a, array $b) => $this->tieBreak($a['destination'], $preference)
                    <=> $this->tieBreak($b['destination'], $preference),
            ])
            ->values();
    }

    /**
     * Keeps the destinations a generated plan may offer as a stop.
     *
     * 'excluded' (event venues, members' clubs) is never offered. 'optional'
     * (spas) is offered only when the traveller picked the interest the
     * listing's type implies, so a day spa is a stop for someone who asked for
     * relaxation and not for someone who asked for the beach. Everything else
     * is a sightseeing attraction.
     */
    private function sightseeingCandidates(Collection $candidates, TouristPreference $preference): Collection
    {
        $selected = $preference->activities->pluck('activity')->all();

        return $candidates->filter(fn (Destination $d) => match ($d->itinerary_role ?? 'sightseeing') {
            'excluded' => false,
            'optional' => in_array(self::TYPE_TO_INTEREST[$d->type] ?? null, $selected, true),
            default => true,
        })->values();
    }

    /**
     * Keeps only the places that cover at least one interest the traveller picked, so a trip for the beach never holds a
     * nature park. Being only near in meaning (the embedding fit, which is relative to the other candidates) is not
     * enough: it orders the places that match, it does not let others in. With no interest picked everything stays, and
     * when the catalogue has no place at all for the picks the pool is left as it was: the itinerary page then says so.
     */
    private function candidatesOfInterest(Collection $candidates, TouristPreference $preference): Collection
    {
        $interests = $preference->activities->pluck('activity')->filter()->unique()->values();

        if ($interests->isEmpty()) {
            return $candidates;
        }

        $matching = $candidates->filter(
            fn (Destination $d) => $interests->contains(fn ($interest) => InterestCoverage::covers($d, (string) $interest))
        )->values();

        return $matching->isEmpty() ? $candidates : $matching;
    }

    /** How many places of each interest a widened range keeps, as a multiple of the stops the trip needs. */
    private const WIDENED_POOL_FACTOR = 3;

    /**
     * A range that had to widen reaches only as far as it needs to: the nearest places of each interest, a few times as
     * many as the trip has stops. The next range is ten times wider, and taking all of it scatters a short trip over
     * towns that no single place to stay is near. A place whose distance is unknown is kept, as everywhere else.
     */
    private function nearestOfInterest(Collection $candidates, TouristPreference $preference): Collection
    {
        $interests = $preference->activities->pluck('activity')->filter()->unique()->values();

        if ($interests->isEmpty()) {
            return $candidates;
        }

        $keep = self::WIDENED_POOL_FACTOR * max(self::TARGET_STOPS_PER_DAY, (int) $preference->travel_days * self::TARGET_STOPS_PER_DAY);
        $distances = $candidates->mapWithKeys(fn (Destination $d) => [$d->id => $this->distanceKmFor($d, $preference)['km'] ?? null]);
        $known = $candidates->filter(fn (Destination $d) => $distances[$d->id] !== null)->sortBy(fn (Destination $d) => [$distances[$d->id], $d->id]);

        $nearest = [];
        foreach ($interests as $interest) {
            foreach ($known->filter(fn (Destination $d) => InterestCoverage::covers($d, (string) $interest))->take($keep) as $d) {
                $nearest[$d->id] = true;
            }
        }

        // Nothing in the catalogue covers the picks (see candidatesOfInterest()): the pool is not theirs to narrow.
        if ($nearest === []) {
            return $candidates;
        }

        return $candidates->filter(fn (Destination $d) => $distances[$d->id] === null || isset($nearest[$d->id]))->values();
    }

    /** fits well (the upper half of the fit), fits somewhat (any fit at all), or does not fit. */
    private function interestTier(float $fit): int
    {
        return $fit >= 0.5 ? 2 : ($fit > 0 ? 1 : 0);
    }

    /**
     * Each candidate's survey visits as a fraction of the most visited candidate. Surveys from every source count
     * except trial ones (the survey model's own scope leaves those out).
     *
     * @return array<int, float>
     */
    private function visitShares(Collection $candidates): array
    {
        // Read from the precomputed counts when the association_rules_table switch is on and they have been built:
        // counting from every recorded visit on each plan slows down as the visits pile up. Same numbers either way.
        $counts = app(AprioriService::class)->precomputedVisitCounts('destination', $candidates->pluck('id'))
            ?? \App\Models\ExitSurveyVisit::query()
                ->where('listing_kind', 'destination')
                ->whereIn('listing_id', $candidates->pluck('id'))
                ->whereIn('exit_survey_id', \App\Models\ExitSurvey::query()->select('id'))
                ->selectRaw('listing_id, count(*) as visits')
                ->groupBy('listing_id')
                ->pluck('visits', 'listing_id');

        $max = (int) $counts->max();

        return $max > 0 ? $counts->map(fn ($n) => $n / $max)->all() : [];
    }

    /** Equation 1-2: weighted Preference Match, scaled to 1-5. */
    private function preferenceMatch(Destination $destination, TouristPreference $preference, array $selectedActivities, ?TouristHealthProfile $healthProfile, ?float $semanticInterest = null): float
    {
        $categoryTags = $destination->tags->where('kind', 'category')->pluck('value')
            ->map(fn ($v) => strtolower($v))->all();

        $similarities = [
            'travel_purpose' => PreferenceFit::purpose($destination->type, $destination->name, $preference->travel_purpose),
            'visitor_type' => PreferenceFit::visitor($this->visitShare[$destination->id] ?? 0.0, $preference->visitor_type),
            'budget' => $this->budgetSimilarity($destination->price_tier, $preference->budget),
            'accommodation_type' => $preference->accommodation_pref === 'Any' ? 1.0 : 0.7,
            'duration_of_stay' => PreferenceFit::duration($destination->type, $destination->visit_duration, (int) $preference->travel_days),
            'distance' => $this->distanceSimilarity($destination, $preference),
            'health_accessibility' => $this->healthAccessibilitySimilarity($destination, $preference, $healthProfile),
            // By meaning when the embedding vectors are available; by the typed keyword lists otherwise.
            'interest' => $semanticInterest ?? $this->interestSimilarity($categoryTags, $selectedActivities, $destination->type),
            'demographic' => 1.0, // multi-select demographic groups are not part of the current schema; neutral
            // Binary food matching near the place, or null where it does not apply (then left out, see PM_WEIGHTS).
            'food_restrictions' => $this->foodMatch?->forDestination($destination),
        ];

        $weightedSum = 0;
        $weightTotal = 0;
        foreach (self::PM_WEIGHTS as $category => $weight) {
            if ($similarities[$category] === null) {
                continue;
            }
            $weightedSum += $weight * $similarities[$category];
            $weightTotal += $weight;
        }

        $pm = $weightedSum / $weightTotal;

        return $pm * 5; // Equation 2: scale 0-1 to 1-5 range
    }

    /**
     * A stable pseudo-random ordinal for one destination under one plan.
     *
     * crc32 of the pair spreads ids evenly, so the winner among tied listings
     * varies with the seed rather than always being the lowest id.
     */
    private function tieBreak(Destination $destination, TouristPreference $preference): int
    {
        return crc32($destination->id.':'.((int) $preference->variation));
    }

    /** The PM "Distance" category, sharing the DS factor's unknown handling. */
    private function distanceSimilarity(Destination $destination, TouristPreference $preference): float
    {
        $distance = $this->distanceKmFor($destination, $preference);

        if ($distance === null) {
            return self::NEUTRAL_SIMILARITY;
        }

        $matches = $this->distanceBucket($distance['km'], $preference->transport_pref) === $preference->distance_pref;

        if (! $distance['approximate']) {
            return $matches ? 1.0 : 0.0;
        }

        // Halfway between the neutral value and the confident one.
        return self::NEUTRAL_SIMILARITY + (($matches ? 1.0 : 0.0) - self::NEUTRAL_SIMILARITY) * self::APPROXIMATION_TRUST;
    }

    /** Pulls a score back towards neutral in proportion to how rough its evidence is. */
    private function damped(float $score): float
    {
        return self::NEUTRAL_SCORE + ($score - self::NEUTRAL_SCORE) * self::APPROXIMATION_TRUST;
    }

    private function budgetSimilarity(?string $destinationTier, string $preferredBudget): float
    {
        if ($destinationTier === 'Free') {
            return 1.0; // free destinations fit any budget
        }
        if (! isset(self::BUDGET_ORDER[$destinationTier]) || ! isset(self::BUDGET_ORDER[$preferredBudget])) {
            return 0.5;
        }
        $diff = abs(self::BUDGET_ORDER[$destinationTier] - self::BUDGET_ORDER[$preferredBudget]);

        return match (true) {
            $diff === 0 => 1.0,
            $diff === 1 => 0.5,
            default => 0.0,
        };
    }

    /**
     * The PM "Health & accessibility" category. No need stated: 1. Otherwise each consented condition looks for the
     * amenities that help with it (1 when one is recorded, 0.3 when none is), and a strenuous place scores 0 for the
     * conditions where exertion is a risk. An access note alone looks for step-free access, as before. See HealthNeeds.
     */
    private function healthAccessibilitySimilarity(Destination $destination, TouristPreference $preference, ?TouristHealthProfile $healthProfile): float
    {
        return \App\Support\HealthNeeds::similarity($destination, $preference, $healthProfile);
    }

    /**
     * @param  array<int, string>  $categoryTags  lower-cased category tags, may be empty
     */
    private function interestSimilarity(array $categoryTags, array $selectedActivities, ?string $type = null): float
    {
        if (empty($selectedActivities)) {
            return 1.0;
        }

        /*
         * Most of the catalogue carries no category tags at all -- only 8 of 25
         * destinations have any -- and an untagged listing scored 0 here, which
         * read as "matches none of your interests" when it actually meant "we
         * never recorded what this place is". Its type is recorded for every
         * listing, so use that as the coarse signal instead.
         */
        if (empty($categoryTags)) {
            $implied = self::TYPE_TO_INTEREST[$type] ?? null;

            /*
             * A type we know and that does not fit what was asked for is a
             * mismatch, not a shrug. It used to score the neutral 0.5, which
             * let a nearby nature park outrank a beach for someone who picked
             * Beach & Island once the distance factor tipped the balance, and
             * it was inconsistent with the tagged path below, where a place
             * matching none of the interests scores 0. Only a type we cannot
             * place stays neutral.
             */
            return $implied === null
                ? self::NEUTRAL_SIMILARITY
                : (in_array($implied, $selectedActivities, true) ? 1.0 : 0.0);
        }

        $matched = 0;
        foreach ($selectedActivities as $activity) {
            $keywords = self::INTEREST_TAG_MAP[$activity] ?? [];
            foreach ($keywords as $keyword) {
                if (collect($categoryTags)->contains(fn ($tag) => str_contains($tag, $keyword))) {
                    $matched++;
                    break;
                }
            }
        }

        return $matched / count($selectedActivities);
    }

    /** Equation 4: Ratings Score = the destination's average rating (already on a 1-5 scale). */
    /**
     * Equation 4, with the unrated case handled honestly.
     *
     * A listing with no reviews used to score 0 -- the worst possible rating --
     * purely for being new to the platform. It now sits at the catalogue mean
     * and moves towards its own rating as real reviews arrive, so evidence,
     * not its absence, is what moves the score.
     */
    private function ratingsScore(Destination $destination, float $catalogueMean): float
    {
        $reviews = (int) $destination->review_count;

        if ($reviews < 1) {
            return $catalogueMean;
        }

        $confidence = $reviews / ($reviews + self::REVIEW_PRIOR);

        return $catalogueMean + (((float) $destination->rating) - $catalogueMean) * $confidence;
    }

    /** Equation 5: Popularity Score = review count relative to the highest in the candidate set, scaled to 1-5. */
    /**
     * Equation 5, shrunk the same way as the ratings factor.
     *
     * Review coverage is very thin (13 reviews across the whole catalogue), so
     * a raw proportion of the busiest listing made "nobody has reviewed this"
     * indistinguishable from "nobody wants to go here". The observed share is
     * still what drives the score once reviews exist; before that it rests at
     * the neutral value.
     */
    private function popularityScore(Destination $destination, int $maxReviewCount): float
    {
        $reviews = (int) $destination->review_count;

        if ($reviews < 1) {
            return self::NEUTRAL_SCORE;
        }

        $observed = ($reviews / $maxReviewCount) * 5;
        $confidence = $reviews / ($reviews + self::REVIEW_PRIOR);

        return self::NEUTRAL_SCORE + ($observed - self::NEUTRAL_SCORE) * $confidence;
    }

    /** Whether enough of these places are open in the morning for each morning the trip has (always true without a start date). */
    private function hasEnoughMornings(Collection $eligible, TouristPreference $preference): bool
    {
        $needed = \App\Support\MorningAccess::mornings($preference);

        if ($needed <= 0) {
            return true;
        }

        $date = $preference->start_date->copy()->startOfDay();

        return $eligible->filter(fn (Destination $d) => \App\Support\MorningAccess::opensInMorning($d, $date))->count() >= $needed;
    }

    /**
     * Stage 1 of the pipeline: which destinations are even in play, given the
     * traveller's baseline and how far they said they are willing to go.
     *
     * Widens progressively -- near -> moderate -> uncapped -- but ONLY when
     * the requested range genuinely does not hold enough destinations to fill
     * the trip; a range that already has enough is never loosened just
     * because a wider one exists. A destination whose distance cannot be
     * determined at all (no coordinates, no stored figure, no mapped
     * neighbours in its own region) is never excluded here -- see
     * distanceKmFor() -- the same "unknown means cannot judge, not too far"
     * principle already applied to every other missing-data case in this
     * class.
     *
     * Sets lastRangeTierUsed / lastRangeWidened as a side effect so a caller
     * (or a test) can see whether this happened, without rank() having to
     * change what it returns.
     */
    private function candidatesWithinRange(Collection $candidates, TouristPreference $preference): Collection
    {
        $tiers = array_keys(self::RANGE_RADIUS_KM);
        $start = array_search($preference->distance_pref, $tiers, true);
        $start = $start === false ? 0 : $start;

        $target = max(self::TARGET_STOPS_PER_DAY, (int) $preference->travel_days * self::TARGET_STOPS_PER_DAY);

        $this->lastRangeCappedCount = 0;

        for ($i = $start; $i < count($tiers); $i++) {
            $tier = $tiers[$i];
            $radius = self::radiusKm($tier, $preference->transport_pref);

            $eligible = $radius === null
                ? $candidates
                : $candidates->filter(function (Destination $destination) use ($preference, $radius) {
                    $distance = $this->distanceKmFor($destination, $preference);

                    return $distance === null || $distance['km'] <= $radius;
                })->values();

            // A range that holds enough places is still too small when too few of them are open in the morning: the
            // trip would start with empty hours. Widen then too, so the nearest places that are open take part.
            if (($eligible->count() >= $target && $this->hasEnoughMornings($eligible, $preference)) || $radius === null) {
                $this->lastRangeTierUsed = $tier;
                $this->lastRangeWidened = $i > $start;

                // A Close or Commutable trip that had to widen never reaches a place it could not drive to and back in a day.
                // Remote (the traveller asked for the whole region) keeps them; the schedule warns where one is alone on its day.
                if ($i > $start && $preference->distance_pref !== 'far') {
                    $reachable = $eligible->filter(fn (Destination $d) => $this->roundTripMinutes($d, $preference) <= ItineraryScheduleBuilder::MAX_DAILY_DRIVE_MINUTES)->values();

                    if ($reachable->isNotEmpty()) {
                        $this->lastRangeCappedCount = $eligible->count() - $reachable->count();

                        return $reachable;
                    }
                }

                return $eligible;
            }
        }

        // Unreachable in practice: the last tier is always uncapped, and the
        // loop always returns on an uncapped tier.
        return $candidates;
    }

    /** Slow-end driving time there and back from where the traveller starts, by their way of getting about; 0 when the place cannot be measured. */
    public function roundTripMinutes(Destination $destination, TouristPreference $preference): int
    {
        $distance = $this->distanceKmFor($destination, $preference);

        if ($distance === null) {
            return 0;
        }

        return 2 * (new TravelTimeEstimator())->estimate($distance['km'], null, null, $preference->transport_pref)['max_minutes'];
    }

    /** Table 6: Distance Score, graded by how close the destination's distance is to the preferred bucket. */
    /**
     * Equation 7. Measured from where the traveller actually is, when they told
     * us, rather than always from the city centre.
     */
    private function distanceScore(Destination $destination, TouristPreference $preference): float
    {
        $distance = $this->distanceKmFor($destination, $preference);

        // No coordinates, no recorded distance, no mapped neighbours: unknown,
        // not "next door". Casting a null distance to 0.0 silently filed every
        // unmapped listing in the "near" bucket.
        if ($distance === null) {
            return self::NEUTRAL_SCORE;
        }

        $bucket = $this->distanceBucket($distance['km'], $preference->transport_pref);
        $order = ['near' => 0, 'moderate' => 1, 'far' => 2];
        $diff = abs($order[$bucket] - $order[$preference->distance_pref]);

        $score = match (true) {
            $diff === 0 => 5.0,
            $diff === 1 => 3.0, // one bucket off (e.g. preferred near, destination moderate)
            default => 1.0,     // two buckets off (preferred near, destination far)
        };

        return $distance['approximate']
            ? $this->damped($score)
            : $score;
    }

    /**
     * How far this destination is, and how much that figure can be trusted.
     *
     * Preference order: a real Haversine distance from the position the
     * traveller shared, then the listing's recorded distance-from-city-centre,
     * then a Haversine distance from the city centre (the default starting
     * point) for a listing that has coordinates but no recorded figure, then
     * the centre of its region. The stored column is a fixed figure that
     * cannot know where the traveller is, which is the whole point of asking.
     *
     * The city-centre step matters because the imported accredited places have
     * coordinates but no stored distance. Without it their distance counted as
     * unknown whenever the traveller had not shared a position, so they all
     * scored the same and the "near" limit never excluded one seventy
     * kilometres out -- a traveller who asked for nearby got a day of driving.
     *
     * The `approximate` flag matters: a region centroid can be kilometres out
     * for a city the size of Davao, so a listing placed that way must not score
     * as confidently as one we have actual coordinates for. Without the flag,
     * unmapped listings took the maximum distance score and displaced
     * destinations whose position is known exactly.
     *
     * @return array{km: float, approximate: bool}|null
     */
    /** @var array<string, float> road distances already measured in this request, by origin and place */
    private array $roadKm = [];

    private function distanceKmFor(Destination $destination, TouristPreference $preference): ?array
    {
        $origin = $preference->origin();

        if ($origin && $destination->latitude !== null && $destination->longitude !== null) {
            // By road, not across the map: a place 10 km away over a mountain can be three hours' drive (found in QA from
            // Tibolo, Sta. Cruz). The figure stays on the straight-line scale (road km / 1.3, see SamalCrossing::km), so a
            // place along an ordinary road keeps its distance and only the long way round counts as farther; a ferry
            // between Samal and the mainland counts as well.
            // Asked several times per place in one ranking (range, score, round trip), so kept for the life of the request.
            $key = $origin['lat'].'|'.$origin['lng'].'|'.$destination->latitude.'|'.$destination->longitude;

            return [
                'km' => $this->roadKm[$key] ??= \App\Support\Geo\SamalCrossing::kmWithWait($origin['lat'], $origin['lng'], (float) $destination->latitude, (float) $destination->longitude),
                'approximate' => false,
            ];
        }

        if ($destination->distance_km !== null) {
            return ['km' => (float) $destination->distance_km, 'approximate' => false];
        }

        // No position shared and no recorded figure: measure from the city centre, which is where the plan starts.
        $origin ??= ['lat' => self::DEFAULT_ORIGIN_LAT, 'lng' => self::DEFAULT_ORIGIN_LNG];

        if ($destination->latitude !== null && $destination->longitude !== null) {
            return [
                'km' => $this->haversineKm(
                    $origin['lat'],
                    $origin['lng'],
                    (float) $destination->latitude,
                    (float) $destination->longitude,
                ),
                'approximate' => false,
            ];
        }

        /*
         * Last resort: the centre of the destination's own region. Most of the
         * imported catalogue has no coordinates, so without this a traveller
         * standing in Davao City gets "distance unknown" for the eighteen
         * Davao City destinations -- the exact case where proximity should be
         * doing the most work. A region centroid is coarse and is only ever
         * used to place a listing in a near/moderate/far bucket, never to give
         * a figure to the traveller.
         */
        if ($origin && $destination->region_id) {
            $centroid = $this->regionCentroid($destination->region_id);

            if ($centroid) {
                return [
                    'km' => $this->haversineKm($origin['lat'], $origin['lng'], $centroid['lat'], $centroid['lng']),
                    'approximate' => true,
                ];
            }
        }

        return null;
    }

    /**
     * The mean position of everything mapped in a region.
     *
     * Memoised for the life of the request: rank() asks once per candidate and
     * the answer cannot change mid-ranking.
     *
     * @return array{lat: float, lng: float}|null
     */
    private function regionCentroid(int $regionId): ?array
    {
        if (array_key_exists($regionId, $this->regionCentroids)) {
            return $this->regionCentroids[$regionId];
        }

        $mapped = Destination::query()
            ->where('region_id', $regionId)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->get(['latitude', 'longitude']);

        if ($mapped->isNotEmpty()) {
            return $this->regionCentroids[$regionId] = [
                'lat' => (float) $mapped->avg('latitude'),
                'lng' => (float) $mapped->avg('longitude'),
            ];
        }

        // Nothing in this region has coordinates to average -- fall back to
        // the province/city's own real centre, when one is on file.
        $name = Region::find($regionId)?->name;

        return $this->regionCentroids[$regionId] = self::REGION_FALLBACK_CENTRE[$name] ?? null;
    }

    private function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 6371.0 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /** Which choice a distance falls under, by the same radii that decide who is let into the trip. */
    private function distanceBucket(float $km, ?string $mode = null): string
    {
        return match (true) {
            $km <= self::RANGE_RADIUS_KM['near'] => 'near',
            $km <= self::radiusKm('moderate', $mode) => 'moderate',
            default => 'far',
        };
    }

    /** Equation 6: Amenities Score = proportion of tourist-selected amenities present at the destination, scaled to 1-5. */
    private function amenitiesScore(Destination $destination, array $selectedAmenities): float
    {
        if (empty($selectedAmenities)) {
            return 5.0; // no preference stated, don't penalize
        }

        $destinationAmenities = $destination->tags->where('kind', 'amenity')->pluck('value')->all();
        $matched = count(array_intersect($selectedAmenities, $destinationAmenities));

        /*
         * An amenity that is not listed is not a confirmed missing amenity.
         * Tag coverage is very thin -- only 8 of 25 destinations carry any tags
         * at all -- so treating "not recorded" as "does not have it" scored
         * listings on how completely somebody had filled in their record.
         *
         * It also produced a perverse result: a place whose one recorded
         * amenity was a wheelchair ramp scored 0 against a request for parking,
         * while a place with nothing recorded scored neutral, so the better
         * documented listing lost. Confirmed matches lift the score above
         * neutral; nothing else moves it.
         */
        if ($matched === 0) {
            return self::NEUTRAL_SCORE;
        }

        $proportion = $matched / count($selectedAmenities);

        return self::NEUTRAL_SCORE + $proportion * (5.0 - self::NEUTRAL_SCORE);
    }
}
