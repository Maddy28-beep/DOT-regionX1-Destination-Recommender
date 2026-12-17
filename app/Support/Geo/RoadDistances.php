<?php

namespace App\Support\Geo;

/**
 * Road kilometres between any two places in Region XI, from a table built ahead of time out of OpenStreetMap's roads
 * (tools/road_distances/build.mjs). The table knows the road distance between some 2,000 points spread over the region; a
 * journey goes from a place to one of the three points nearest to it, along the table, and on to the other place.
 *
 * Checked against a road router on 1,755 pairs: the middle error is about 1.5 km for journeys up to 100 km.
 */
final class RoadDistances
{
    /** From a place to its road point, and for short hops: a little more than the straight line. */
    private const LOCAL_DETOUR = 1.3;

    /** Below this the points are too coarse to say more than the local detour does. */
    private const SHORT_KM = 2.0;

    private const CELL = 0.05;

    private static ?string $data = null;

    private static int $stops = 0;

    /** @var array<string, list<array{int, float, float}>> */
    private static array $cells = [];

    /** @var array<string, list<array{int, float}>> */
    private static array $near = [];

    /** Road km between two places; null when the table is switched off or a place is far from every known road. */
    public static function km(float $lat1, float $lng1, float $lat2, float $lng2): ?float
    {
        if (! self::enabled() || ! self::load()) {
            return null;
        }
        $straight = self::straight($lat1, $lng1, $lat2, $lng2);
        if ($straight < self::SHORT_KM && SamalCrossing::onIsland($lat1, $lng1) === SamalCrossing::onIsland($lat2, $lng2)) {
            return $straight * self::LOCAL_DETOUR;
        }
        $best = null;
        foreach (self::nearest($lat1, $lng1) as [$i, $toRoad]) {
            foreach (self::nearest($lat2, $lng2) as [$j, $fromRoad]) {
                $km = ($toRoad + $fromRoad) * self::LOCAL_DETOUR + self::table($i, $j);
                if ($best === null || $km < $best) {
                    $best = $km;
                }
            }
        }

        return $best === null ? null : max($best, $straight);
    }

    /** Whether planning uses the table (config/travel.php). */
    public static function enabled(): bool
    {
        return app()->bound('config') && config('travel.road_distances', true);
    }

    /** @return list<array{int, float}> the three nearest road points and the km to each */
    private static function nearest(float $lat, float $lng): array
    {
        $key = round($lat, 5).','.round($lng, 5);
        if (isset(self::$near[$key])) {
            return self::$near[$key];
        }
        $row = (int) floor($lat / self::CELL);
        $col = (int) floor($lng / self::CELL);
        $found = [];
        // one ring more than the first that gives three, since a nearer point can be just over a cell's edge
        for ($ring = 0, $last = 8; $ring <= $last; $ring++) {
            for ($r = -$ring; $r <= $ring; $r++) {
                for ($c = -$ring; $c <= $ring; $c++) {
                    if (max(abs($r), abs($c)) !== $ring) {
                        continue;
                    }
                    foreach (self::$cells[($row + $r).','.($col + $c)] ?? [] as [$i, $a, $b]) {
                        $found[] = [$i, self::straight($lat, $lng, $a, $b)];
                    }
                }
            }
            if (count($found) >= 3) {
                $last = min($last, $ring + 1);
            }
        }
        usort($found, fn (array $x, array $y): int => $x[1] <=> $y[1]);
        if (count(self::$near) > 20000) {
            self::$near = [];
        }

        return self::$near[$key] = array_slice($found, 0, 3);
    }

    private static function table(int $i, int $j): float
    {
        if ($i === $j) {
            return 0.0;
        }
        if ($i < $j) {
            [$i, $j] = [$j, $i];
        }
        $at = 6 + 8 * self::$stops + 2 * (intdiv($i * ($i - 1), 2) + $j);

        return (ord(self::$data[$at]) | ord(self::$data[$at + 1]) << 8) / 10;
    }

    private static function load(): bool
    {
        if (self::$data !== null) {
            return self::$stops > 0;
        }
        $file = database_path('data/road-distances.bin');
        self::$data = is_file($file) ? (string) file_get_contents($file) : '';
        if (! str_starts_with(self::$data, 'RDK1')) {
            return false;
        }
        $stops = unpack('v', self::$data, 4)[1];
        if (strlen(self::$data) !== 6 + 8 * $stops + $stops * ($stops - 1)) {
            return false;
        }
        self::$stops = $stops;
        $at = unpack('V'.(2 * $stops), self::$data, 6);
        for ($i = 0; $i < $stops; $i++) {
            [$lat, $lng] = [$at[2 * $i + 1] / 1e6, $at[2 * $i + 2] / 1e6];
            self::$cells[(int) floor($lat / self::CELL).','.(int) floor($lng / self::CELL)][] = [$i, $lat, $lng];
        }

        return true;
    }

    private static function straight(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lng2 - $lng1) / 2) ** 2;

        return 6371.0 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
