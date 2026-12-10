<?php

namespace App\Services\Recommendation;

use App\Support\OpeningHours;
use Illuminate\Support\Carbon;

/** Parse explicit 12-hour or 24-hour restaurant schedules; never fill in unknown hours. */
final class MealOpeningHours
{
    public function windows(?string $hours, Carbon $date): ?array
    {
        if ($hours === null) {
            return null;
        }
        $normalized = preg_replace_callback('/(?<![\d:])([01]?\d|2[0-3]):([0-5]\d)\s*(?:–|—|-|to)\s*([01]?\d|2[0-3]):([0-5]\d)(?!\s*[ap]m)(?![\d:])/iu', function ($m) {
            $format = fn ($hour, $minute) => ((int) $hour % 12 ?: 12).':'.$minute.' '.((int) $hour < 12 ? 'AM' : 'PM');

            return $format($m[1], $m[2]).'–'.$format($m[3], $m[4]);
        }, $hours);

        return OpeningHours::windowsOn($normalized, $date);
    }
}
