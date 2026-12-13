<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Itinerary extends Model
{
    use HasUuids;

    const CREATED_AT = 'generated_at';

    protected $fillable = [
        'preference_id', 'package_id', 'total_days', 'est_budget_total',
        'est_party_size', 'generated_at', 'range_tier_used', 'range_widened', 'range_capped_places',
        'title', 'swaps', 'day_themes', 'stay_plan',
        'ml_skeleton_applied', 'ml_skeleton_seconds',
        'edit_token_hash', 'share_token_hash', 'kept_at', 'last_opened_at', 'is_demonstration',
    ];

    /**
     * A plan made in demonstration mode is marked when it is created and exists only in demonstration mode, like the demonstration
     * places it may hold: outside it every query (the planner page, a kept or shared link, a swap) finds nothing, so it is never shown
     * or counted as a real recommendation. Nothing is deleted.
     */
    protected static function booted(): void
    {
        static::creating(function (Itinerary $itinerary) {
            if (config('food_restrictions.demo_mode')) {
                $itinerary->is_demonstration = true;
            }
        });

        static::addGlobalScope('demonstration', function (\Illuminate\Database\Eloquent\Builder $query) {
            if (! config('food_restrictions.demo_mode')) {
                $query->where($query->qualifyColumn('is_demonstration'), false);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'est_budget_total' => 'decimal:2',
            'range_widened' => 'boolean',
            'swaps' => 'array',
            'day_themes' => 'array',
            'stay_plan' => 'array',
            'ml_skeleton_applied' => 'boolean',
            'ml_skeleton_seconds' => 'float',
            'kept_at' => 'datetime',
            'last_opened_at' => 'datetime',
            'is_demonstration' => 'boolean',
        ];
    }

    public function preference(): BelongsTo
    {
        return $this->belongsTo(TouristPreference::class, 'preference_id');
    }

    /** Set only when this plan was adopted whole from a tour operator's package rather than generated. */
    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    public function matches(): HasMany
    {
        return $this->hasMany(ItineraryMatch::class);
    }

    /**
     * The top-ranked matches for display, one per real-world business.
     *
     * matches() intentionally keeps every scored candidate, branches of the
     * same accredited business included (Table 8 is the full computed
     * ranking, and a professor auditing it should be able to see that all
     * three Elysia Wellness Spa branches were scored). But several branches
     * of one business routinely tie on every scoring factor -- none of them
     * have their own coordinates, rating, or tags -- and showing "Elysia
     * Wellness Spa" in 1st, 2nd, and 3rd place is not three recommendations,
     * it is one recommendation shown three times. This keeps only the
     * best-ranked branch per business name before taking the top N, so the
     * traveller-facing list is actually N distinct places.
     */
    public function distinctTopMatches(int $limit): \Illuminate\Support\Collection
    {
        return $this->matches
            ->sortBy('rank')
            ->unique(fn (ItineraryMatch $match) => mb_strtolower(trim($match->destination->name)))
            ->take($limit)
            ->values();
    }

    public function items(): HasMany
    {
        return $this->hasMany(ItineraryItem::class);
    }

    /**
     * The places visited each day, in order, ready to map.
     *
     * Built from the whole schedule rather than from the sightseeing stops
     * alone: the restaurant lunch happens at and the hotel the traveller sleeps
     * in are places they have to get to, and leaving them off the map made it
     * describe a day nobody was actually having.
     *
     * Consecutive rows at the same place collapse to one stop -- dinner and the
     * overnight stay are two lines of the schedule but one journey -- and
     * listings without coordinates are kept rather than dropped. They cannot be
     * plotted, but they can still be handed to a maps app by name, and dropping
     * them silently was why a day with four places could show a map of one.
     *
     * @return array<int, array<int, array{label: string, address: string|null, lat: float|null, lng: float|null}>>
     */
    public function routeStops(): array
    {
        $byDay = [];

        foreach ($this->items->sortBy(['day_number', 'sort_order']) as $item) {
            // The row that says where a later day starts is a label, not a stop to visit.
            if ($item->kind === 'baseline') {
                continue;
            }

            $listing = $item->listing();

            if (! $listing) {
                continue;
            }

            $day = (int) $item->day_number;
            $previous = empty($byDay[$day]) ? null : end($byDay[$day]);

            if ($previous && $previous['label'] === $listing->displayName()) {
                continue;
            }

            $byDay[$day][] = [
                'label' => $listing->displayName(),
                'address' => $listing->location,
                'lat' => $listing->latitude === null ? null : (float) $listing->latitude,
                'lng' => $listing->longitude === null ? null : (float) $listing->longitude,
            ];
        }

        return $byDay;
    }

    /**
     * Where a day after the first starts: the stay the traveller slept in the night before. Null on Day 1 (that is
     * the traveller's own starting point), and when the stay has no position on the map.
     *
     * @return array{label: string, lat: float, lng: float}|null
     */
    public function startOfDay(int $day): ?array
    {
        if ($day <= 1) {
            return null;
        }

        $stay = $this->items->where('day_number', $day - 1)->firstWhere('kind', 'overnight')?->accommodation;

        if (! $stay || $stay->latitude === null || $stay->longitude === null) {
            return null;
        }

        return ['label' => $stay->displayName(), 'lat' => (float) $stay->latitude, 'lng' => (float) $stay->longitude];
    }

    /**
     * What a day's route starts from: for a tour package the meeting point on Day 1, then the stay of the night before. A plan built by
     * the planner has its own starting point on Day 1, so this is null there.
     *
     * @return array{label: string, lat: float, lng: float}|null
     */
    public function routeStart(int $day): ?array
    {
        if ($day > 1) {
            return $this->startOfDay($day);
        }

        return $this->package?->meeting_point && $this->package->latitude !== null && $this->package->longitude !== null
            ? ['label' => $this->package->meeting_point, 'lat' => (float) $this->package->latitude, 'lng' => (float) $this->package->longitude]
            : null;
    }

    /**
     * Put the traveller's chosen starting point in front of a day's stops, so that day's route (the OSRM request and
     * the Google Maps link) runs from where they start to the first planned stop. Used for Day 1 only.
     *
     * @param  array<int, array{label: string, address: string|null, lat: float|null, lng: float|null}>  $stops
     * @param  array{lat: float, lng: float}|null  $origin  TouristPreference::origin(); null leaves the stops as they are
     * @return array<int, array{label: string, address: string|null, lat: float|null, lng: float|null}>
     */
    public static function withStartPoint(array $stops, ?array $origin, ?string $label = null): array
    {
        if ($origin === null || $stops === []) {
            return $stops;
        }

        array_unshift($stops, [
            'label' => 'Start: '.(filled($label) ? $label : 'your starting point'),
            'address' => null,
            'lat' => (float) $origin['lat'],
            'lng' => (float) $origin['lng'],
        ]);

        return $stops;
    }

    /**
     * A Google Maps link covering every stop of a day, in order.
     *
     * Uses the keyless Maps URL scheme rather than the JavaScript or Embed
     * APIs, which both need a billing-enabled API key this project has
     * deliberately never required. It costs nothing, needs no account, and on a
     * phone it opens the Google Maps app with live navigation -- more use to a
     * traveller standing at the gate than an embedded picture of a route.
     *
     * A stop is passed as coordinates when we have them and as "name, address"
     * when we do not; Google resolves the text, so listings we could never plot
     * still appear on the route.
     *
     * @param  array<int, array{label: string, address: string|null, lat: float|null, lng: float|null}>  $stops
     */
    public static function googleMapsUrl(array $stops): ?string
    {
        $points = array_map(static function (array $stop): string {
            if ($stop['lat'] !== null && $stop['lng'] !== null) {
                return $stop['lat'].','.$stop['lng'];
            }

            return trim($stop['label'].', '.($stop['address'] ?? ''), ', ');
        }, $stops);

        if ($points === []) {
            return null;
        }

        // One place is not a route between two points: directions to it, from wherever the visitor is.
        if (count($points) === 1) {
            return 'https://www.google.com/maps/dir/?'.http_build_query(['api' => 1, 'destination' => $points[0], 'travelmode' => 'driving']);
        }

        $origin = array_shift($points);
        $destination = array_pop($points);

        $query = [
            'api' => 1,
            'origin' => $origin,
            'destination' => $destination,
            'travelmode' => 'driving',
        ];

        // The URL scheme accepts at most 9 intermediate waypoints.
        if ($points !== []) {
            $query['waypoints'] = implode('|', array_slice($points, 0, 9));
        }

        return 'https://www.google.com/maps/dir/?'.http_build_query($query);
    }
}
