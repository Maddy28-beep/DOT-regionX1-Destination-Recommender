<?php

namespace App\Http\Controllers;

use App\Models\Destination;
use App\Models\Region;
use App\Services\Recommendation\ContentBased\ContentBasedRecommendationService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DestinationController extends Controller
{
    public function index(Request $request): View
    {
        $query = $this->listing($request);

        // Map results use the same filters, across all pages of the catalogue.
        $sampleData = app(\App\Support\SampleData::class);
        $mapDestinations = (clone $query)->get()->map(fn (Destination $destination) => [
            'id' => $destination->id,
            'name' => $sampleData->labelledName($destination),
            'location' => $destination->location,
            'type' => $destination->type,
            'latitude' => $destination->latitude,
            'longitude' => $destination->longitude,
            'url' => route('destinations.show', $destination),
        ]);
        $destinations = $query->paginate(12)->withQueryString();
        \App\Support\SearchLog::record($request, 'destinations', $destinations->total());
        $closest = $destinations->total() === 0 ? \App\Support\ClosestAlternatives::find($request, fn ($r) => $this->listing($r)) : null;

        $regions = Region::orderBy('name')->get();
        $types = \App\Support\CategoryChips::visible(Destination::publiclyVisible(), 'type', $request->input('type'));

        return view('destinations.index', compact('destinations', 'regions', 'types', 'mapDestinations', 'closest'));
    }

    /** The page's query for a request: every filter and the sort, before paging. Also rebuilt with fewer filters for the closest alternatives. */
    private function listing(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        $query = Destination::publiclyVisible()->with('region', 'tags', 'photos')->withCount('reviews');

        // Keywords, not one exact phrase: budget words fill the budget, the other words are matched in any of these columns.
        \App\Support\KeywordSearch::prepare($request, 'destinations');
        if ($request->filled('q')) {
            \App\Support\KeywordSearch::apply($query, (string) $request->string('q'), ['destinations.name', 'destinations.location', 'destinations.type', 'destinations.description'], ! $request->filled('sort'));
        }

        if ($request->filled('region_id')) {
            $query->where('region_id', $request->integer('region_id'));
        }

        if ($request->filled('type')) {
            $query->where('type', $request->string('type'));
        }

        /*
         * A tourist-facing interest from the homepage search bar, which spans
         * several stored types -- "Beach & Island" is filed as both "Beach &
         * Leisure" and "Beach & Surfing". Resolved through the recommender so
         * browsing for an interest and being recommended for it can never
         * disagree about what counts.
         */
        if ($request->filled('interest')) {
            $query->whereIn('type', ContentBasedRecommendationService::typesForInterest(
                (string) $request->string('interest')
            ));
        }

        if ($request->filled('price_tier')) {
            $query->where('price_tier', $request->string('price_tier'));
        }

        // A peso range from the hero search's Budget dropdown: the entry fee on file overlaps it. A place with
        // no fee on file is left out only while a budget is set.
        [$priceMin, $priceMax] = \App\Support\BudgetRanges::bounds($request);
        if ($priceMin !== null || $priceMax !== null) {
            $query->whereNotNull('entry_fee_max');
            if ($priceMax !== null) {
                $query->where('entry_fee_min', '<=', $priceMax);
            }
            if ($priceMin !== null) {
                $query->where('entry_fee_max', '>=', $priceMin);
            }
        }

        // The filters this page's panel offers beyond search, province and budget: rating, amenities, and its own extras.
        \App\Support\ListingFilters::apply($query, $request, 'destination');

        match ($request->string('sort')->toString()) {
            // Weighted, so "no reviews yet" sorts as average rather than as
            // nought stars -- see RanksByRating. Raw rating buried all 17
            // accredited imports below every hand-written entry.
            'rating' => $query->orderByWeightedRating(),
            'name' => $query->orderBy('name'),
            'nearest' => $query->orderBy('distance_km'),
            default => $query->orderByDesc('featured')->orderByDesc('rating'),
        };

        // Last, so rows that tie on the chosen sort keep one fixed order: without it a page can repeat or skip a place.
        $query->orderBy('id');

        return $query;
    }

    public function show(Destination $destination): View
    {
        abort_if($destination->archived_at || ! $destination->is_accredited, 404);

        $destination->load(['region', 'tags', 'photos', 'reviews' => fn ($q) => $q->latest()->take(10)]);

        $nearby = Destination::publiclyVisible()->with('region', 'tags', 'photos')
            ->where('region_id', $destination->region_id)
            ->where('id', '!=', $destination->id)
            ->orderByDesc('rating')
            ->take(12)
            ->get()
            ->pipe(fn ($found) => \App\Support\RelatedListings::pick($found));
        $nearbyIsSameRegion = $nearby->isNotEmpty();

        // Some regions (e.g. Samal, which is the only destination seeded in
        // Island Garden City of Samal) have no other same-region listing at
        // all -- fall back to top-rated destinations elsewhere rather than
        // silently hiding the section for those.
        if ($nearby->isEmpty()) {
            $nearby = Destination::publiclyVisible()->with('region', 'tags', 'photos')
                ->where('id', '!=', $destination->id)
                ->orderByDesc('rating')
                ->take(12)
                ->get()
                ->pipe(fn ($found) => \App\Support\RelatedListings::pick($found));
        }

        return view('destinations.show', compact('destination', 'nearby', 'nearbyIsSameRegion'));
    }
}
