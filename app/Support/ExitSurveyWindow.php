<?php

namespace App\Support;

use App\Models\TouristPreference;
use Carbon\Carbon;

/**
 * When the exit survey opens for a traveller who planned a trip in this browser: on the last day of that trip.
 *
 * The survey records where a visitor actually went, how long they stayed and what they spent; it feeds DOT's
 * statistics, the association rules and the popularity score. A traveller who answers it right after generating a
 * plan for a trip that has not happened yet would report visits that never took place. There are no accounts, so
 * the trip is the one this browser's session holds (the same session that keeps the itinerary). A visitor with no
 * plan in the session (a QR code at the airport or an establishment, another browser) can always answer.
 */
final class ExitSurveyWindow
{
    /** The day the survey opens for this trip, or null when there is no trip to wait for. */
    public static function opensOn(?TouristPreference $preference): ?Carbon
    {
        $end = $preference?->tripEnd();

        return $end?->copy()->startOfDay();
    }

    /** Whether a visitor with this plan may answer the survey now. */
    public static function isOpen(?TouristPreference $preference, ?Carbon $now = null): bool
    {
        $opens = self::opensOn($preference);

        return $opens === null || ($now ?? TripWindow::now())->greaterThanOrEqualTo($opens);
    }

    /** "Saturday, 17 January 2027", for the page and the error message. */
    public static function label(Carbon $day): string
    {
        return $day->format('l, j F Y');
    }

    /** The plan held in this browser's session, if any. */
    public static function sessionPreference(\Illuminate\Http\Request $request): ?TouristPreference
    {
        $id = ! $request->hasSession() ? null : $request->session()->get(\App\Http\Controllers\TripPlannerController::PREFERENCE_KEY);

        return $id ? TouristPreference::find($id) : null;
    }
}
