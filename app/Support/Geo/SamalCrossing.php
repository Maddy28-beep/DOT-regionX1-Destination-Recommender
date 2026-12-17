<?php

namespace App\Support\Geo;

/**
 * The sea between Davao City and the Island Garden City of Samal.
 *
 * A beach on the mainland can be 7 km from one on Samal in a straight line, yet the journey goes to the Babak wharf, over
 * by ferry to Sasa and up the road again: some 19 km. Distances between the two sides are therefore measured through the
 * wharves. Which side a place is on comes from its position, because some island places are filed under the province
 * (Davao del Norte) and a starting point has no region at all.
 */
final class SamalCrossing
{
    public const REGION = 'Island Garden City of Samal';

    /** Road distance over straight line where nothing better is known (TravelTimeEstimator). */
    public const ROAD_FACTOR = 1.3;

    /** The two ends of the Sasa - Babak ferry (OpenStreetMap). */
    private const SASA = [7.131731, 125.663388];

    private const BABAK = [7.121534, 125.672778];

    /** Samal, Talikud and the islets beside them: a box whose west side steps in where the Sasa shore comes close. */
    public static function onIsland(float $lat, float $lng): bool
    {
        return $lat >= 6.88 && $lat <= 7.20 && $lng <= 125.80 && $lng >= ($lat < 7.12 ? 125.662 : 125.668);
    }

    /** The region a place belongs to for travelling: the island's when it is on it, whatever region it is filed under. */
    public static function region(?float $lat, ?float $lng, ?string $region): ?string
    {
        return $lat !== null && $lng !== null && self::onIsland($lat, $lng) ? self::REGION : $region;
    }

    /**
     * Planning distance between two positions, on the scale of a straight line: the travel estimate multiplies it by
     * ROAD_FACTOR, so the kilometres a traveller sees are the road kilometres of RoadDistances. Without that table it is the
     * straight line, by way of the wharves when the sea is in between.
     */
    public static function km(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $road = RoadDistances::km($lat1, $lng1, $lat2, $lng2);
        if ($road !== null) {
            return max($road / self::ROAD_FACTOR, self::straight($lat1, $lng1, $lat2, $lng2));
        }

        $first = self::onIsland($lat1, $lng1);
        if ($first === self::onIsland($lat2, $lng2)) {
            return self::straight($lat1, $lng1, $lat2, $lng2);
        }
        [$near, $far] = $first ? [self::BABAK, self::SASA] : [self::SASA, self::BABAK];

        return self::straight($lat1, $lng1, $near[0], $near[1]) + self::straight($far[0], $far[1], $lat2, $lng2);
    }

    /** The half hour a crossing takes, as the planning distance driven in that time at 30 km/h. */
    private const CROSSING_KM = 11.5;

    /** km(), with the crossing's half hour counted as distance: what a place over the water costs somebody choosing where to go. */
    public static function kmWithWait(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        return self::km($lat1, $lng1, $lat2, $lng2) + (self::onIsland($lat1, $lng1) === self::onIsland($lat2, $lng2) ? 0.0 : self::CROSSING_KM);
    }

    private static function straight(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lng2 - $lng1) / 2) ** 2;

        return 6371.0 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
