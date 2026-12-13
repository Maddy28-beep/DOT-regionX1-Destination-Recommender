<?php

namespace App\Services\Recommendation;

use App\Models\TouristPreference;

/** Stable variation among already-eligible comparable meals; never another eligibility or scoring weight. */
final class MealVariety
{
    public static function seed(TouristPreference $preference): string
    {
        return (string) $preference->getKey().':'.(int) $preference->variation;
    }

    /** "McDonald's - Bolton" and "McDonald's - Bankerohan" are one place to a traveller choosing where to eat. Lower-cased. */
    public static function brand(string $name): string
    {
        return mb_strtolower(trim(preg_split('/\s+[-–—]\s+/u', $name)[0]));
    }

    public static function tieBreak(int $restaurantId, string $seed, int $day): int
    {
        return (int) hexdec(substr(hash('sha256', $restaurantId.':'.$seed.':'.$day), 0, 8));
    }
}
