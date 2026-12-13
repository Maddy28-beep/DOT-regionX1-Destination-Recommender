<?php

namespace App\Support;

/**
 * The invented phone numbers of the sample tour operators. No network was found using 0902, but that is not proof that nobody has one,
 * so a page shows such a number as text and never as something to tap and call.
 */
final class SampleContact
{
    public const PREFIX = '0902 555 ';

    /** What a tel: link needs, or null when there is no number or it is an invented one. */
    public static function dial(?string $number): ?string
    {
        $number = trim((string) $number);
        $digits = preg_replace('/[^0-9+]/', '', $number);

        return $digits === '' || str_starts_with($number, self::PREFIX) ? null : $digits;
    }
}
