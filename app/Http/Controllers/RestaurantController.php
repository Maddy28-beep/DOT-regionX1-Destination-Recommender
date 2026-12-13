<?php

namespace App\Http\Controllers;

use App\Models\Region;
use App\Models\Restaurant;
use App\Support\MealTimes;
use App\Support\OpeningHours;
use Illuminate\Support\Carbon;
use Illuminate\Http\Request;
use Illuminate\View\View;

class RestaurantController extends Controller
{
    public function index(Request $request): View
    {
        $query = $this->listing($request);

        $restaurants = $query->paginate(12)->withQueryString();
        \App\Support\SearchLog::record($request, 'restaurants', $restaurants->total());
        $closest = $restaurants->total() === 0 ? \App\Support\ClosestAlternatives::find($request, fn ($r) => $this->listing($r)) : null;

        $regions = Region::orderBy('name')->get();
        $cuisineTypes = \App\Support\CategoryChips::cuisines($request->input('cuisine_type'));

        return view('restaurants.index', compact('restaurants', 'regions', 'cuisineTypes', 'closest'));
    }

    /** The page's query for a request: every filter and the sort, before paging. Also rebuilt with fewer filters for the closest alternatives. */
    private function listing(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        $query = Restaurant::publiclyVisible()->with('region', 'photos')->withCount('reviews');

        // Keywords, not one exact phrase: budget words fill the budget, the other words are matched in any of these columns.
        \App\Support\KeywordSearch::prepare($request, 'restaurants');
        if ($request->filled('q')) {
            \App\Support\KeywordSearch::apply($query, (string) $request->string('q'), ['restaurants.name', 'restaurants.location', 'restaurants.cuisine_type', 'restaurants.description'], ! $request->filled('sort'));
        }

        if ($request->filled('region_id')) {
            $query->where('region_id', $request->integer('region_id'));
        }

        if ($request->filled('cuisine_type')) {
            // A chip such as "Filipino" stands for every stored cuisine that carries the word (Filipino Seafood, Cafe & Filipino...).
            $cuisine = $request->string('cuisine_type')->toString();
            $members = \App\Support\CategoryChips::cuisineMembers($cuisine);
            $members === null ? $query->where('cuisine_type', $cuisine) : $query->whereIn('cuisine_type', $members);
        }

        if ($request->filled('price_tier')) {
            $query->where('price_tier', $request->string('price_tier'));
        }

        // A meal (and, optionally, a date): the restaurants open at the hour the planner schedules that meal.
        // Opening hours are free text, so this is read in PHP and kept to the matching ids. See MealTimes.
        $meal = $request->string('meal')->toString();
        if (MealTimes::valid($meal)) {
            $date = null;
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->input('date'))) {
                try {
                    $date = Carbon::createFromFormat('Y-m-d', (string) $request->input('date'), OpeningHours::TIMEZONE)->startOfDay();
                } catch (\Throwable) {
                    $date = null;
                }
            }
            $ids = (clone $query)->reorder()->get(['restaurants.id', 'restaurants.slug', 'restaurants.opening_hours'])
                ->filter(fn ($r) => MealTimes::servedAt($r->effectiveHours(), $meal, $date))
                ->pluck('id');
            $query->whereIn('restaurants.id', $ids);
        }

        // The filters this page's panel offers beyond search, province and budget: rating, amenities, and its own extras.
        \App\Support\ListingFilters::apply($query, $request, 'restaurant');

        match ($request->string('sort')->toString()) {
            'rating' => $query->orderByDesc('rating'),
            'name' => $query->orderBy('name'),
            default => $query->orderByDesc('rating'),
        };

        // Last, so rows that tie on the chosen sort keep one fixed order: without it a page can repeat or skip a place.
        $query->orderBy('id');

        return $query;
    }

    public function show(Request $request, Restaurant $restaurant): View
    {
        abort_if($restaurant->archived_at || ! $restaurant->is_accredited, 404);

        $restaurant->load(['region', 'photos', 'foodPreferences', 'reviews' => fn ($q) => $q->latest()->take(10)]);

        $nearbyQuery = Restaurant::publiclyVisible()->with('region', 'photos', 'foodPreferences')
            ->where('region_id', $restaurant->region_id)
            ->where('id', '!=', $restaurant->id)
            ->orderByDesc('rating');
        $preference = $request->hasSession() ? \App\Models\TouristPreference::find($request->session()->get(TripPlannerController::PREFERENCE_KEY)) : null;
        $food = $preference ? app(\App\Services\Recommendation\FoodRestrictionContext::class)->forPreference($preference) : [];
        $restricted = app(\App\Services\Recommendation\FoodRestrictionContext::class)->active($food);
        $nearby = ($restricted ? $nearbyQuery->get() : $nearbyQuery->take(12)->get())->filter(fn ($candidate) => !$restricted
            || app(\App\Services\Recommendation\RestaurantFoodEligibility::class)->assess($candidate, $food)['eligible'])
            ->take(12)
            ->pipe(fn ($found) => \App\Support\RelatedListings::pick($found));

        return view('restaurants.show', compact('restaurant', 'nearby'));
    }
}
