<?php

namespace App\Services\Recommendation\Travel;

/**
 * Turns a straight-line distance between two points into the road distance and
 * journey time a traveller can actually plan around.
 *
 * Haversine gives the distance a bird flies. Nobody drives that, so every
 * figure here is derived from it rather than reported as it:
 *
 *   - Road distance is the planning distance times a detour factor. SamalCrossing::km
 *     gives that planning distance from a table of real road kilometres, so the
 *     product is the length of the road. Without the table it is the straight line.
 *   - Time is a RANGE, not a number. Speeds through Davao City traffic and
 *     out on the provincial roads differ by more than a factor of two, and a
 *     single figure would be a promise the plan cannot keep.
 *   - A crossing to Samal adds the ferry, which no distance calculation can
 *     see. That is the one hard-coded special case, and it is named as such.
 *
 * These are planning estimates, not routing. They exist so a schedule can say
 * "leave at 1:15" instead of leaving the traveller to guess.
 */
class TravelTimeEstimator
{
    /** Road distance vs straight line. 1.3 is the usual planning figure for mixed terrain. */
    private const DETOUR_FACTOR = \App\Support\Geo\SamalCrossing::ROAD_FACTOR;

    /*
     * Speeds and per-leg overhead (parking, walking, waiting) come from the traveller's TransportMode. A
     * personal car -- the default when nothing was chosen -- is 40 / 25 km/h and 10 minutes, which is what
     * this class used to hard-code for everyone.
     */

    /**
     * The Island Garden City of Samal is reached by ferry from Davao City.
     * Crossing plus queueing, added whenever exactly one end of a leg is on
     * the island.
     */
    private const FERRY_MINUTES = 30;

    /**
     * A long journey is mostly highway: after the first TOWN_KM the slow end moves at 1.4 times the town speed (35 km/h by
     * car). Davao City to Mati, 156 km, is then 4 to 5 hours instead of 6 and a half.
     */
    private const TOWN_KM = 25.0;

    private const HIGHWAY_PACE = 1.4;

    private const FERRY_REGION = 'Island Garden City of Samal';

    /**
     * @param  string|null  $fromRegion  region name of the origin, when known
     * @param  string|null  $toRegion    region name of the destination, when known
     * @param  string|null  $mode        a TransportMode value; null (or unknown) plans as a personal car
     * @return array{distance_km: float, min_minutes: int, max_minutes: int, ferry: bool}
     */
    public function estimate(float $straightLineKm, ?string $fromRegion = null, ?string $toRegion = null, ?string $mode = null): array
    {
        $roadKm = $straightLineKm * self::DETOUR_FACTOR;

        // A ferry leg is one that starts or ends on the island, not one that
        // stays on it -- travelling between two Samal beaches involves no boat.
        $ferry = ($fromRegion === self::FERRY_REGION) !== ($toRegion === self::FERRY_REGION);
        $ferryMinutes = $ferry ? self::FERRY_MINUTES : 0;

        $overhead = TransportMode::overheadMinutes($mode);
        $fast = ($roadKm / TransportMode::fastKmh($mode)) * 60 + $overhead + $ferryMinutes;
        $slow = ($this->slowHours($roadKm, $mode)) * 60 + $overhead + $ferryMinutes;

        return [
            'distance_km' => round($roadKm, 1),
            'min_minutes' => $this->toQuarterHour($fast),
            'max_minutes' => $this->toQuarterHour($slow),
            'ferry' => $ferry,
        ];
    }

    /** The slow end of the range: town speed for the first kilometres, then the steadier pace of the highway. */
    private function slowHours(float $roadKm, ?string $mode): float
    {
        $town = TransportMode::slowKmh($mode);
        $highway = \App\Support\Geo\RoadDistances::enabled() ? min(TransportMode::fastKmh($mode), $town * self::HIGHWAY_PACE) : $town;

        return min($roadKm, self::TOWN_KM) / $town + max(0.0, $roadKm - self::TOWN_KM) / $highway;
    }

    /** Whether a leg between two regions crosses to or from the island by ferry (the rule estimate() applies). */
    public function isFerryLeg(?string $fromRegion, ?string $toRegion): bool
    {
        return ($fromRegion === self::FERRY_REGION) !== ($toRegion === self::FERRY_REGION);
    }

    /**
     * The longest straight-line distance (km) whose estimate stays within $minutes (its max_minutes), for a leg with
     * or without a ferry. The estimate only grows with distance, so every distance up to this one is within $minutes
     * and every distance beyond it is not; found by bisection on estimate() itself, so it follows any change to it.
     */
    public function reachKm(int $minutes, bool $ferry, ?string $mode = null): float
    {
        $from = $ferry ? self::FERRY_REGION : null;
        $lo = 0.0;
        $hi = 2000.0;
        if ($this->estimate($lo, $from, null, $mode)['max_minutes'] > $minutes) {
            return -1.0;
        }
        for ($i = 0; $i < 80; $i++) {
            $mid = ($lo + $hi) / 2;
            if ($this->estimate($mid, $from, null, $mode)['max_minutes'] <= $minutes) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
        }

        return $lo;
    }

    /**
     * Rounds to a quarter hour, minimum 5 minutes.
     *
     * Journey estimates are read as "about 45 minutes", so presenting them to
     * the minute would imply a precision this does not have.
     */
    private function toQuarterHour(float $minutes): int
    {
        return max(5, (int) (round($minutes / 15) * 15));
    }

    /** "Approx. 17 km (including ferry), 45-60 mins" — the schedule's travel column. */
    public function describe(array $estimate): string
    {
        $ferry = $estimate['ferry'] ? ' (including ferry)' : '';

        $minutes = $estimate['min_minutes'] === $estimate['max_minutes']
            ? $estimate['min_minutes'].' mins'
            : $estimate['min_minutes'].'–'.$estimate['max_minutes'].' mins';

        return sprintf('Approx. %s km%s, %s', $this->trim($estimate['distance_km']), $ferry, $minutes);
    }

    /** 17.0 reads as 17; 3.5 keeps its half. */
    private function trim(float $km): string
    {
        return rtrim(rtrim(number_format($km, 1), '0'), '.');
    }
}
