<?php

namespace App\Http\Controllers;

use App\Models\Region;
use App\Models\TourOperator;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TourOperatorController extends Controller
{
    public function index(Request $request): View
    {
        $query = $this->listing($request);

        $tourOperators = $query->paginate(12)->withQueryString();
        \App\Support\SearchLog::record($request, 'tour-operators', $tourOperators->total());
        $closest = $tourOperators->total() === 0 ? \App\Support\ClosestAlternatives::find($request, fn ($r) => $this->listing($r)) : null;

        $regions = Region::orderBy('name')->get();
        // "Tour Operator" is what every one of them is, not a kind; the catch-all "General Travel & Tours" goes after the specific kinds.
        $specializations = \App\Support\CategoryChips::visible(TourOperator::publiclyVisible(), 'specialization', $request->input('specialization'), ['Tour Operator'], ['General Travel & Tours']);

        return view('tour-operators.index', compact('tourOperators', 'regions', 'specializations', 'closest'));
    }

    /** The page's query for a request: every filter and the sort, before paging. Also rebuilt with fewer filters for the closest alternatives. */
    private function listing(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        $query = TourOperator::publiclyVisible()->with('region', 'photos')->withCount('reviews')->withCount(['packages' => fn ($q) => $q->whereNull('archived_at')->where('is_accredited', true)]);

        // Keywords, not one exact phrase: budget words fill the budget, the other words are matched in any of these columns.
        \App\Support\KeywordSearch::prepare($request, 'tour_operators');
        if ($request->filled('q')) {
            \App\Support\KeywordSearch::apply($query, (string) $request->string('q'), ['tour_operators.name', 'tour_operators.location', 'tour_operators.specialization', 'tour_operators.description'], ! $request->filled('sort'));
        }

        if ($request->filled('region_id')) {
            $query->where('region_id', $request->integer('region_id'));
        }

        if ($request->filled('specialization')) {
            $query->where('specialization', $request->string('specialization'));
        }

        if ($request->filled('price_tier')) {
            $query->where('price_tier', $request->string('price_tier'));
        }

        // The filters this page's panel offers beyond search, province and budget: rating, amenities, and its own extras.
        \App\Support\ListingFilters::apply($query, $request, 'tour_operator');

        match ($request->string('sort')->toString()) {
            'rating' => $query->orderByDesc('rating'),
            'name' => $query->orderBy('name'),
            default => $query->orderByDesc('rating'),
        };

        // Last, so rows that tie on the chosen sort keep one fixed order: without it a page can repeat or skip a place.
        $query->orderBy('id');

        return $query;
    }

    public function show(TourOperator $tourOperator): View
    {
        abort_if($tourOperator->archived_at || ! $tourOperator->is_accredited, 404);

        $tourOperator->load(['region', 'photos', 'reviews' => fn ($q) => $q->latest()->take(10), 'packages' => fn ($q) => $q->whereNull('archived_at')->where('is_accredited', true)]);

        $nearby = TourOperator::publiclyVisible()->with('region', 'photos')->withCount(['packages' => fn ($q) => $q->whereNull('archived_at')->where('is_accredited', true)])
            ->where('region_id', $tourOperator->region_id)
            ->where('id', '!=', $tourOperator->id)
            ->orderByDesc('rating')
            ->take(12)
            ->get()
            ->pipe(fn ($found) => \App\Support\RelatedListings::pick($found));

        return view('tour-operators.show', compact('tourOperator', 'nearby'));
    }
}
