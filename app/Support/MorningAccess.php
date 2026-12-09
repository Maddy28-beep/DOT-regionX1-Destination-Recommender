<?php

namespace App\Support;

use App\Models\Destination;
use App\Models\TouristPreference;
use Carbon\CarbonInterface;

/**
 * Whether a place can be visited in the morning, so the planner does not count a place that only opens at 1 PM as one
 * that fills the traveller's morning. Hours that cannot be read count as open: "unknown" never excludes a place.
 */
final class MorningAccess
{
    /** A place that opens by this minute of the day (10:00) can anchor a morning. */
    public const LATEST_OPENING = 600;

    /** From this hour on (11:00) a first day starting is no longer a morning to fill. */
    public const LAST_MORNING_ARRIVAL_HOUR = 11;

    public static function opensInMorning(Destination $destination, CarbonInterface $date): bool
    {
        $windows = OpeningHours::windowsOn($destination->hours, $date);

        if ($windows === null) {
            return true;
        }

        foreach ($windows as [$open, $close]) {
            if ($open <= self::LATEST_OPENING && $close > 540) {
                return true;
            }
        }

        return false;
    }

    /**
     * How many mornings of the trip need a place that is open in them: one per day, less the first when the traveller
     * arrives at 11:00 or later. Zero when the trip has no start date (no weekday to judge by).
     */
    public static function mornings(TouristPreference $preference): int
    {
        if ($preference->start_date === null) {
            return 0;
        }

        $days = max(1, (int) $preference->travel_days);
        $arrivalHour = $preference->arrival_time ? (int) substr((string) $preference->arrival_time, 0, 2) : 0;

        return $arrivalHour >= self::LAST_MORNING_ARRIVAL_HOUR ? $days - 1 : $days;
    }
}
