<?php

namespace App\Support;

use App\Models\Package;
use Illuminate\Validation\ValidationException;

/** The day by day of a package as its forms send it: one day per line, "Title | Description". */
final class ItineraryText
{
    public const TITLE_MAX = 150;

    public const DESCRIPTION_MAX = 500;

    /** @return list<array{title: string, description: string|null}> */
    public static function parse(?string $text): array
    {
        return collect(preg_split('/\R/u', (string) $text))->map(fn ($line) => trim($line))->filter()
            ->map(function (string $line) {
                [$title, $description] = array_pad(explode('|', $line, 2), 2, null);

                return ['title' => trim($title), 'description' => $description !== null ? (trim($description) ?: null) : null];
            })->filter(fn (array $day) => $day['title'] !== '')->values()->all();
    }

    /**
     * The same, refusing a day that does not fit, in words the operator can act on.
     *
     * @return list<array{title: string, description: string|null}>
     *
     * @throws ValidationException
     */
    public static function validated(?string $text): array
    {
        $days = self::parse($text);
        foreach ($days as $i => $day) {
            $problem = match (true) {
                mb_strlen($day['title']) > self::TITLE_MAX => 'the title is too long. Keep it to '.self::TITLE_MAX.' characters and put the rest in the detail.',
                mb_strlen((string) $day['description']) > self::DESCRIPTION_MAX => 'the detail is too long. Keep it to '.self::DESCRIPTION_MAX.' characters.',
                default => null,
            };
            if ($problem) {
                throw ValidationException::withMessages(['itinerary' => 'Day '.($i + 1).': '.$problem]);
            }
        }

        return $days;
    }

    /** The saved days as that text. A line break inside a detail would read back as another day, so it becomes a space. */
    public static function of(Package $package): string
    {
        $flat = fn (?string $text) => trim((string) preg_replace('/\s*\R\s*/u', ' ', (string) $text));

        return $package->itineraryDays
            ->map(fn ($day) => str_replace('|', '/', $flat($day->title)).($day->description ? ' | '.$flat($day->description) : ''))->implode("\n");
    }
}
