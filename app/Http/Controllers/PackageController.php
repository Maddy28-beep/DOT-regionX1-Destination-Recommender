<?php

namespace App\Http\Controllers;

use App\Models\Itinerary;
use App\Models\ItineraryItem;
use App\Models\Package;
use App\Models\Region;
use App\Models\TouristPreference;
use App\Services\Packages\PackageTimeline;
use App\Services\Recommendation\ContentBased\ContentBasedRecommendationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use App\Support\Toast;

class PackageController extends Controller
{
    /** Enough for every package on one page for now, so any two can be ticked and compared. */
    private const PER_PAGE = 24;

    /** How many packages can be put side by side. */
    private const COMPARE_MAX = 3;

    /**
     * The day range a duration band covers, as [min, max]; a null max means
     * open-ended. Keyed by the values the homepage search bar submits.
     *
     * @return array{0: int, 1: int|null}
     */
    private static function durationBounds(string $band): array
    {
        return match ($band) {
            '1-2' => [1, 2],
            '3-4' => [3, 4],
            '5-plus' => [5, null],
            default => [1, null],
        };
    }

    public function index(Request $request): View
    {
        $query = $this->listing($request);

        $packages = $query->paginate(self::PER_PAGE)->withQueryString();
        \App\Support\SearchLog::record($request, 'packages', $packages->total());
        $closest = $packages->total() === 0 ? \App\Support\ClosestAlternatives::find($request, fn ($r) => $this->listing($r)) : null;

        $regions = Region::orderBy('name')->get();
        $types = \App\Support\CategoryChips::visible(Package::publiclyVisible(), 'type', $request->input('type'));
        // Category chips only once there are enough packages for a category to mean something.
        $showCategories = Package::publiclyVisible()->count() > \App\Support\CategoryChips::PACKAGES_NEEDED || $request->filled('type');

        return view('packages.index', compact('packages', 'regions', 'types', 'showCategories', 'closest'));
    }

    /** The page's query for a request: every filter and the sort, before paging. Also rebuilt with fewer filters for the closest alternatives. */
    private function listing(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        $query = Package::publiclyVisible()->with(['region', 'photos', 'tourOperator', ...Package::WITH_STOPS])->withCount('reviews');

        // Keywords, not one exact phrase: budget words fill the budget, the other words are matched in any of these columns.
        \App\Support\KeywordSearch::prepare($request, 'packages');
        if ($request->filled('q')) {
            \App\Support\KeywordSearch::apply($query, (string) $request->string('q'), ['packages.name', 'packages.location', 'packages.type', 'packages.description'], ! $request->filled('sort'));
        }

        if ($request->filled('region_id')) {
            $query->where('region_id', $request->integer('region_id'));
        }

        if ($request->filled('type')) {
            $query->where('type', $request->string('type'));
        }

        // See DestinationController::index() -- one interest spans several
        // stored types, resolved through the recommender so both agree.
        if ($request->filled('interest')) {
            $query->whereIn('type', ContentBasedRecommendationService::typesForInterest(
                (string) $request->string('interest')
            ));
        }

        /*
         * How long the traveller wants to be away. Packages are the only
         * listing that records a length, which is why the homepage search
         * bar's duration only ever reaches this catalogue.
         */
        if ($request->filled('duration')) {
            [$min, $max] = self::durationBounds((string) $request->string('duration'));
            $query->whereNotNull('duration_days')->where('duration_days', '>=', $min);

            if ($max !== null) {
                $query->where('duration_days', '<=', $max);
            }
        }

        if ($request->filled('price_tier')) {
            $query->where('price_tier', $request->string('price_tier'));
        }

        // A peso range from the hero search's Budget dropdown, on the total price: the per-person price times
        // the number of travellers asked for (one when none is given).
        [$priceMin, $priceMax] = \App\Support\BudgetRanges::bounds($request);
        if ($priceMin !== null || $priceMax !== null) {
            $travelers = max(1, min(30, $request->integer('travelers')));
            $query->whereNotNull('price_per_pax');
            // Total = per person x travellers, so the range is divided down to a per-person price.
            if ($priceMin !== null) {
                $query->where('price_per_pax', '>=', $priceMin / $travelers);
            }
            if ($priceMax !== null) {
                $query->where('price_per_pax', '<=', $priceMax / $travelers);
            }
        }

        // The filters this page's panel offers beyond search, province and budget: rating, amenities, and its own extras.
        \App\Support\ListingFilters::apply($query, $request, 'package');

        match ($request->string('sort')->toString()) {
            // See RanksByRating / DestinationController::index().
            'rating' => $query->orderByWeightedRating(),
            'price_low' => $query->orderBy('price_per_pax'),
            'price_high' => $query->orderByDesc('price_per_pax'),
            'name' => $query->orderBy('name'),
            default => $query->orderByDesc('featured')->orderByDesc('rating'),
        };

        // Last, so rows that tie on the chosen sort keep one fixed order: without it a page can repeat or skip a place.
        $query->orderBy('id');

        return $query;
    }

    public function show(Package $package): View
    {
        abort_if($package->archived_at || ! $package->is_accredited, 404);

        $package->load(['region', 'inclusions', 'photos', 'tourOperator', ...self::SCHEDULE, 'reviews' => fn ($q) => $q->latest()->take(10)]);

        $nearby = Package::publiclyVisible()->with(['region', 'photos', 'tourOperator', ...Package::WITH_STOPS])
            ->where('region_id', $package->region_id)
            ->where('id', '!=', $package->id)
            ->orderByDesc('rating')
            ->take(12)
            ->get()
            ->pipe(fn ($found) => \App\Support\RelatedListings::pick($found));

        $timeline = $this->timeline($package);
        $mapStops = $this->mapStops($timeline);

        return view('packages.show', compact('package', 'nearby', 'timeline', 'mapStops'));
    }

    /** Two or three packages side by side. */
    public function compare(Request $request): View|RedirectResponse
    {
        $ids = collect((array) $request->query('p', []))->filter(fn ($id) => is_string($id) && ctype_digit($id))->map(fn ($id) => (int) $id)->unique()->take(self::COMPARE_MAX);
        $packages = Package::publiclyVisible()->with(['region', 'photos', 'tourOperator', 'inclusions', ...self::SCHEDULE])
            ->whereIn('id', $ids)->get()->sortBy(fn ($p) => $ids->search($p->id))->values();

        if ($packages->count() < 2) {
            return redirect()->route('packages.index')->with(Toast::success('Choose 2 or 3 packages', 'Tick "Compare" under the packages you like.'));
        }

        $rows = collect([
            'Price per person' => fn (Package $p) => $p->price_per_pax ? '₱'.number_format($p->price_per_pax) : null,
            'How long' => fn (Package $p) => $p->duration_label,
            'Where' => fn (Package $p) => $p->region?->name,
            'Meeting point' => fn (Package $p) => $p->meeting_point,
            'Group size' => fn (Package $p) => $p->group_max ? $p->groupMin().' to '.$p->groupMax().' people' : null,
            'How demanding' => fn (Package $p) => \App\Support\Amenities::DIFFICULTY[$p->difficulty][0] ?? null,
            'Places you visit' => fn (Package $p) => $this->placeNames($p),
            'Included' => fn (Package $p) => $p->inclusions->pluck('item')->all(),
            'Not included' => fn (Package $p) => $p->not_included ?? [],
            'Provided by' => fn (Package $p) => $p->tourOperator?->name ?? $p->provider_name,
        ])->map(fn ($value) => $packages->map($value)->all())->all();

        return view('packages.compare', compact('packages', 'rows'));
    }

    /** The days with their stops and the places behind them, loaded together. */
    private const SCHEDULE = [
        'itineraryDays.stops.destination.photos', 'itineraryDays.stops.destination.region',
        'itineraryDays.stops.restaurant.photos', 'itineraryDays.stops.restaurant.region',
        'itineraryDays.stops.accommodation.photos', 'itineraryDays.stops.accommodation.region',
        'itineraryDays.stops.day',
    ];

    /** @return array<int, array<int, array<string, mixed>>> day number => rows */
    private function timeline(Package $package): array
    {
        return $package->itineraryDays->mapWithKeys(fn ($day) => [$day->day_number => app(PackageTimeline::class)->day($package, $day)])->all();
    }

    /** The places of the trip that have a pin, one entry for each, in the order they are first visited. */
    private function mapStops(array $timeline): array
    {
        $stops = [];
        foreach ($timeline as $day => $rows) {
            foreach ($rows as $row) {
                $place = $row['kind'] === 'baseline' ? null : $row['stop']?->place();
                if ($place && $place->latitude !== null && $place->longitude !== null) {
                    $stops[$place::class.$place->id] ??= ['lat' => (float) $place->latitude, 'lng' => (float) $place->longitude, 'label' => $place->displayName(), 'day' => $day];
                }
            }
        }

        return array_values($stops);
    }

    /** @return array<int, string> */
    private function placeNames(Package $package): array
    {
        return $package->itineraryDays->flatMap->stops->where('kind', 'activity')->map(fn ($stop) => $stop->destination?->displayName())->filter()->unique()->values()->all();
    }

    /**
     * Adopt this package's day-by-day schedule as the traveller's plan, for the date and the number of people they chose,
     * skipping the preference survey and the recommender entirely.
     *
     * It becomes an ordinary Itinerary, so My Itinerary shows it like any other: a timed stop keeps its time and its place (and so its
     * photo and its pin), and the journeys between are added. A day with no timed stops is one plain row with the provider's own words.
     *
     * A fresh TouristPreference is created each time rather than reusing whatever the session already had: this is a deliberate "give me
     * this instead" action, not an edit to an existing custom plan. Apart from the date and the group, its fields exist only to satisfy
     * the session-based plan machinery every other page reads -- they are never scored against anything.
     */
    public function planWith(Request $request, Package $package): RedirectResponse
    {
        abort_if($package->archived_at || ! $package->is_accredited, 404);

        $package->loadMissing(self::SCHEDULE);

        if ($package->itineraryDays->isEmpty()) {
            return back()->with(Toast::success(
                'No itinerary yet',
                'This provider hasn\'t published a day-by-day schedule for this package yet.'
            ));
        }

        $today = now('Asia/Manila');
        $data = $request->validate([
            'start_date' => ['required', 'date_format:Y-m-d', 'after:'.$today->toDateString(), 'before_or_equal:'.$today->copy()->addYear()->toDateString()],
            'people' => ['required', 'integer', 'min:'.$package->groupMin(), 'max:'.$package->groupMax()],
        ], [
            'start_date.required' => 'Choose the date you want to go.',
            'start_date.date_format' => 'Choose a date from the calendar.',
            'start_date.after' => 'Choose a date from tomorrow onwards.',
            'start_date.before_or_equal' => 'Choose a date within one year from today.',
            'people.*' => 'Choose '.$package->groupMin().' to '.$package->groupMax().' people for this package.',
        ]);
        $people = (int) $data['people'];
        $timeline = $this->timeline($package);

        [$preference, $itinerary] = DB::transaction(function () use ($package, $data, $people, $timeline) {
            $preference = TouristPreference::create([
                'travel_days' => $package->itineraryDays->max('day_number'),
                'travel_type' => $people === 1 ? 'Solo' : 'Friends',
                'budget' => $package->price_tier ?? 'Mid-range',
                'accommodation_pref' => 'Any',
                'distance_pref' => 'moderate',
                'start_date' => $data['start_date'],
            ]);

            $itinerary = Itinerary::create([
                'preference_id' => $preference->id,
                'package_id' => $package->id,
                'total_days' => $package->itineraryDays->max('day_number'),
                'est_budget_total' => $package->price_per_pax === null ? null : $package->price_per_pax * $people,
                'est_party_size' => $people,
                'generated_at' => now(),
            ]);

            foreach ($package->itineraryDays as $day) {
                $rows = $timeline[$day->day_number] ?: [['kind' => 'activity', 'title' => $day->title, 'note' => $day->description]];
                foreach ($rows as $order => $row) {
                    ItineraryItem::create(array_diff_key($row, ['stop' => true]) + [
                        'itinerary_id' => $itinerary->id,
                        'day_number' => $day->day_number,
                        'sort_order' => $order,
                        'slot' => 'Full Day',
                    ]);
                }
            }

            return [$preference, $itinerary];
        });

        $request->session()->put(TripPlannerController::PREFERENCE_KEY, $preference->id);
        $request->session()->put(TripPlannerController::ITINERARY_KEY, $itinerary->id);

        return redirect()->route('plan.itinerary')
            ->with(Toast::success('Package added to your plan', "\"{$package->name}\" is now your itinerary below."));
    }
}
