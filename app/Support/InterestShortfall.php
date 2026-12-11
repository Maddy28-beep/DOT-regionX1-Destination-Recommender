<?php

namespace App\Support;

use App\Models\Destination;
use App\Models\Itinerary;
use App\Models\TouristPreference;
use App\Services\Recommendation\ContentBased\ContentBasedRecommendationService;
use App\Services\Recommendation\ContentBased\InterestCoverage;
use Illuminate\Support\Collection;

/**
 * The notice shown above an itinerary when the distance the traveller chose holds too few places of their interests,
 * so some days use other nearby places: "Only 1 place matching Beach & Island is within 5 km of your starting point ...".
 *
 * Without it, a Close Proximity trip that starts in the city centre fills its days with churches and museums and the
 * traveller who asked for beaches cannot tell why. The planner itself is unchanged: this only says what it did. The count
 * is of the places a trip could use (accredited, not archived, open on the travel dates, not excluded from itineraries)
 * that lie within the range in force and cover at least one ticked interest, by the same test the ranking uses.
 */
final class InterestShortfall
{
    /** What to call more places of a single interest, for the suggestion to widen the range. */
    private const NOUNS = [
        'Beach & Island' => 'beaches',
        'Nature & Adventure' => 'nature spots',
        'Cultural Heritage' => 'heritage sites',
        'Wildlife' => 'wildlife places',
        'Food Tourism' => 'food places',
        'Shopping & Souvenirs' => 'shopping places',
        'Hiking & Trekking' => 'trails',
        'Relaxation & Wellness' => 'wellness places',
    ];

    /** The next wider distance choice, by its label on the form. */
    private const WIDER = ['near' => 'Commutable', 'moderate' => 'Remote'];

    /**
     * @param  Collection<int, mixed>  $activityItems  the itinerary's sightseeing items (kind "activity")
     * @return array{count: int, interests: string, radius: string, wider: ?string, noun: string}|null  null when there is nothing to say
     */
    public static function for(Itinerary $itinerary, ?TouristPreference $preference, Collection $activityItems): ?array
    {
        if (! $preference) {
            return null;
        }

        $interests = $preference->activities->pluck('activity')->filter()->unique()->values()->all();
        $stops = $activityItems->map(fn ($item) => $item->destination)->filter(fn ($d) => $d instanceof Destination)->unique('id')->values();

        if ($interests === [] || $stops->isEmpty()) {
            return null;
        }

        $covers = fn (Destination $d) => collect($interests)->contains(fn ($i) => InterestCoverage::covers($d, (string) $i));

        // Every stop fits an interest: nothing to explain.
        if ($stops->every($covers)) {
            return null;
        }

        $tier = $itinerary->range_tier_used ?: $preference->distance_pref;
        $radius = ContentBasedRecommendationService::radiusKm($tier, $preference->transport_pref);

        // Remote has no range, so a stop outside the interests is not the range's doing.
        if ($radius === null) {
            return null;
        }

        $origin = $preference->origin() ?? ['lat' => ContentBasedRecommendationService::DEFAULT_ORIGIN_LAT, 'lng' => ContentBasedRecommendationService::DEFAULT_ORIGIN_LNG];
        [$from, $to] = $preference->travelWindow();

        $matching = OfficialOnlyMode::apply(Destination::query()
            ->where('is_accredited', true)
            ->whereNull('archived_at')
            ->where(fn ($q) => $q->whereNull('itinerary_role')->orWhere('itinerary_role', '!=', 'excluded'))
            ->whereNotNull('latitude')->whereNotNull('longitude')
            ->availableDuring($from, $to)
            ->with('tags'))
            ->get()
            ->filter(fn (Destination $d) => self::km($origin['lat'], $origin['lng'], (float) $d->latitude, (float) $d->longitude) <= $radius)
            ->filter($covers)
            ->count();

        // As many matching places in range as the plan has stops: the range was not what held the plan back.
        if ($matching >= $stops->count()) {
            return null;
        }

        return [
            'count' => $matching,
            'interests' => self::list($interests, 'or'),
            'radius' => rtrim(rtrim(number_format($radius, 1), '0'), '.').' km',
            'wider' => self::WIDER[$tier] ?? null,
            'noun' => count($interests) === 1 ? (self::NOUNS[$interests[0]] ?? 'places of your interests') : 'places of your interests',
        ];
    }

    /** The bold first line of the notice. */
    public static function headline(array $s): string
    {
        return $s['count'] === 0
            ? "No place matching {$s['interests']} is within {$s['radius']} of your starting point."
            : 'Only '.$s['count'].' '.($s['count'] === 1 ? 'place' : 'places')." matching {$s['interests']} "
                .($s['count'] === 1 ? 'is' : 'are')." within {$s['radius']} of your starting point.";
    }

    /** The line under it: what the planner did instead. */
    public static function detail(array $s): string
    {
        return $s['count'] === 0
            ? 'Your days use the best nearby places instead. Each one says why under “Why this pick?”.'
            : 'Your other days use the best nearby places instead. Each one says why under “Why this pick?”.';
    }

    /** The button text that widens the range, or null on the widest range that has a limit. */
    public static function action(array $s): ?string
    {
        return $s['wider'] ? "Choose {$s['wider']} to include more {$s['noun']}" : null;
    }

    /** The whole notice as plain text (headline, detail and the suggestion). */
    public static function sentence(array $s): string
    {
        return trim(self::headline($s).' '.self::detail($s).' '.(self::action($s) ? self::action($s).'.' : ''));
    }

    /** @param  array<int, string>  $items */
    public static function list(array $items, string $joiner): string
    {
        $items = array_values($items);

        return count($items) <= 1 ? (string) ($items[0] ?? '')
            : implode(', ', array_slice($items, 0, -1)).' '.$joiner.' '.end($items);
    }

    private static function km(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1.0, sqrt($a)));
    }
}
