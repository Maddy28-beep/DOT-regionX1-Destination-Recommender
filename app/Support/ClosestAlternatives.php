<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * When a list page finds nothing for the filters a visitor chose, this finds the closest things that do exist instead of
 * a dead end: it drops the filters one group at a time, the least essential first, and returns what the first group that
 * yields anything leaves. There is no score and no cut-off; the order IS the ranking: a result that gave up only the
 * rating or amenity choice is closer than one that also gave up the budget, and so on.
 *
 * The food filter (halal, vegetarian, vegan) is never dropped: it is a dietary need, not a taste, and a list that quietly stopped
 * honouring it would show the traveller places that do not meet it. When nothing meets it, the page says so.
 *
 * Only the visitor's own choices are ever dropped. What makes a place listable at all (accredited, public, not archived,
 * open) lives inside the page's own query and stays: the page rebuilds its query through the same code, so it cannot
 * differ from what the page itself would show.
 */
final class ClosestAlternatives
{
    /** Filter groups in the order they are given up, with the words the notice uses for each. */
    private const LADDER = [
        ['label' => 'rating, opening and amenity choices', 'keys' => ['rating_min', 'open_now', 'amenity', 'meal', 'date', 'deals', 'stay_class', 'cuisine', 'difficulty', 'spec', 'days', 'stay_mode']],
        ['label' => 'budget', 'keys' => ['price_min', 'price_max', 'price_tier', 'duration', 'travelers']],
        ['label' => 'distance', 'keys' => ['nearby_origin', 'nearby_km', 'nearby_lat', 'nearby_lng']],
        ['label' => 'category', 'keys' => ['type', 'cuisine_type', 'specialization', 'interest']],
        ['label' => 'province', 'keys' => ['region_id']],
        ['label' => 'search words', 'keys' => ['q']],
    ];

    /** How many closest alternatives are shown. */
    public const LIMIT = 12;

    /**
     * @param  \Closure(Request): Builder  $listing  the page's own query for a request (filters, scope and sort included)
     * @return array{items: Collection, dropped: list<string>, ignored_everything: bool}|null  null when nothing was filtered or nothing exists
     */
    public static function find(Request $request, \Closure $listing): ?array
    {
        $params = $request->all();
        $dropped = [];
        $remove = [];

        foreach (self::LADDER as $step) {
            $active = array_filter($step['keys'], fn (string $key) => self::filled($params[$key] ?? null));

            if ($active === []) {
                continue;
            }

            $dropped[] = $step['label'];
            $remove = array_merge($remove, $step['keys']);

            $data = array_diff_key($params, array_flip($remove));
            $relaxed = $request->duplicate($data, []);
            $items = $listing($relaxed)->limit(self::LIMIT)->get();

            if ($items->isNotEmpty()) {
                return [
                    'items' => $items,
                    'dropped' => $dropped,
                    'ignored_everything' => in_array('search words', $dropped, true),
                ];
            }
        }

        return null;
    }

    private static function filled(mixed $value): bool
    {
        return is_array($value) ? $value !== [] : trim((string) $value) !== '';
    }
}
