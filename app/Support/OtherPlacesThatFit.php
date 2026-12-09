<?php

namespace App\Support;

use App\Models\Destination;
use App\Models\Itinerary;
use App\Models\ItineraryMatch;
use App\Models\TouristPreference;
use App\Services\Embeddings\SimilarDestinationService;
use App\Services\Recommendation\ContentBased\InterestCoverage;
use Illuminate\Support\Collection;

/**
 * "Other places that fit you" on the itinerary page: well-ranked places that did not make it into the days, each with
 * the stop it could replace ("Use instead of People's Park · Day 2").
 *
 * The stop offered for replacement is the planned stop the place is most similar to, among the stops whose swap
 * suggestions include it. That is the same list ItinerarySwapController checks a swap against (its top 10), so a
 * button shown here is one the swap accepts. A place no planned stop would accept gets no swap button (original is
 * null), only a link to its page, rather than a button the swap would refuse. The swap itself still rebuilds the
 * whole schedule and may refuse if the place does not fit.
 */
final class OtherPlacesThatFit
{
    /** Same depth the swap controller checks a replacement against. */
    private const SWAP_DEPTH = 10;

    /** At most this many suggestions on the page. */
    private const LIMIT = 5;

    /**
     * @param  Collection<int, ItineraryMatch>  $topMatches
     * @return list<array{destination: Destination, matched: list<string>, original: ?Destination, day: ?int}>
     */
    public static function for(Itinerary $itinerary, Collection $topMatches, ?TouristPreference $preference): array
    {
        $similar = app(SimilarDestinationService::class);

        if ($itinerary->package_id) {
            return [];
        }

        $stops = $itinerary->items
            ->filter(fn ($item) => $item->kind === 'activity' && $item->destination_id && $item->destination)
            ->unique('destination_id');
        $plannedIds = $itinerary->items->pluck('destination_id')->filter()->map(fn ($id) => (int) $id)->all();
        $wanted = $topMatches->reject(fn (ItineraryMatch $m) => in_array((int) $m->destination_id, $plannedIds, true));

        if ($wanted->isEmpty()) {
            return [];
        }

        // candidate id => [similarity, the stop it would replace, that stop's day]
        $best = [];
        foreach ($similar->isAvailable() ? $stops : [] as $stop) {
            foreach ($similar->alternatives($stop->destination, $itinerary, self::SWAP_DEPTH, false) as $row) {
                $id = $row['destination']->id;
                if (! isset($best[$id]) || $row['similarity'] > $best[$id][0]) {
                    $best[$id] = [$row['similarity'], $stop->destination, (int) $stop->day_number];
                }
            }
        }

        $interests = $preference ? $preference->activities->pluck('activity')->filter()->unique()->values()->all() : [];
        $out = [];
        foreach ($wanted as $match) {
            if (! $match->destination) {
                continue;
            }
            [, $original, $day] = $best[$match->destination_id] ?? [null, null, null];
            $matched = array_values(array_filter($interests, fn ($interest) => InterestCoverage::covers($match->destination, (string) $interest)));
            $out[] = ['destination' => $match->destination, 'matched' => array_slice($matched, 0, 2), 'original' => $original, 'day' => $day];
            if (count($out) === self::LIMIT) {
                break;
            }
        }

        return $out;
    }
}
