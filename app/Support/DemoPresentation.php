<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * The thesis defense view: while Global Demonstration Mode is on, a listing's picture says where it comes from, and nothing else does: the
 * DOT badge for an official record, the small (i) for seeded data. The panel knows the catalogue is seeded and asked for the repeated
 * banners, tags, name suffixes and sentences to go.
 *
 * Only wording is removed, never a fact: the records keep every marker (the " [SAMPLE]" name, is_placeholder, is_demonstration), nothing
 * is relabelled as official (only a genuine DOT record shows the DOT badge, the rest keep the (i)), and "confirm with the restaurant" / allergy advice stays.
 * With demonstration mode off, for search engines, or with HIDE_SAMPLE_LABELS=false, every label is back.
 */
final class DemoPresentation
{
    /** @var array<string, string>|null  "Sample Western Bay" => "Western Bay" */
    private static ?array $names = null;

    public static function hidesLabels(): bool
    {
        return (bool) config('demo_presentation.hide_labels') && (bool) config('food_restrictions.demo_mode');
    }

    public static function flush(): void
    {
        self::$names = null;
    }

    /** Text as it is shown during the demonstration: stored names, descriptions and saved itinerary notes without their sample wording. */
    public static function clean(string $text): string
    {
        // A made-up dietary match stays something to ask about, never a confirmed fact.
        $text = str_ireplace(' (synthetic data).', '. Please confirm with the restaurant.', $text);

        $text = preg_replace([
            '/(?:\s|%20|\+)*(?:\[|%5B)(?:SAMPLE|DEMO|NOT YET VERIFIED)(?:\]|%5D)/i',
            '/ ?\((?:simulated|synthetic|synthetic data|sample data|synthetic testing attributes[^()<]*)\)/i',
            '/\s*Demonstration record: a fictional (?:place|restaurant), not a real establishment\./i',
            '/\s*Synthetic sample record[^.<"]*, not a verified establishment\./i',
            '/Demonstration data, not verified: /i',
            '/ ?\(sample data, not DOT-verified\)/i',
            '/\s*\bSynth[^.<"]*(?:\.{3}|…)?(?=")/u',                                       // the same sentence cut short in a page description
            '/(?<=photo: ExploreDVO team collection) \(testing\)/i',
            '/Demo account for partner portal testing/i',
            '/(?:Demonstration data only|Simulated opening hours, for demonstration only)\. ?/i',
        ], '', $text) ?? $text;

        $text = preg_replace_callback('/\bSample ([^.<"]{3,90}?) for testing ExploreDVO [a-z ]+\./', fn ($m) => ucfirst($m[1]).'.', $text) ?? $text;

        return strtr($text, self::names());
    }

    /**
     * The fictional catalogue names its places "Sample Western Bay Beach Resort". Only those exact names lose the word, matched on their
     * first words so a shortened name is covered too; "sample" anywhere else is left alone.
     *
     * @return array<string, string>
     */
    private static function names(): array
    {
        if (self::$names !== null) {
            return self::$names;
        }
        self::$names = [];
        foreach (['destinations', 'accommodations', 'restaurants', 'souvenir_centers'] as $table) {
            foreach (DB::table($table)->where('name', 'like', 'Sample % [SAMPLE]')->pluck('name') as $name) {
                $start = implode(' ', array_slice(explode(' ', $name), 0, 3));
                self::$names[$start] = substr($start, 7);
            }
        }

        return self::$names;
    }
}
