<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fills details a listing does not have (opening hours, visit length, best time, map position, an operator's number or price tier) from a reviewed file, for the thesis
 * demonstration. Only an empty field is ever written, so a value from DOT, a partner or an admin always wins; --undo empties only the
 * fields that still hold the file's value. A dry run unless --apply is given.
 */
class FillDemoListingGaps extends Command
{
    public const FILE = 'database/data/demo-listing-gaps-2026-12-13.json';

    private const TABLES = [
        'destination' => ['destinations', ['hours' => 'hours', 'visit_duration' => 'visit_duration', 'best_time' => 'best_time', 'latitude' => 'latitude', 'longitude' => 'longitude']],
        'restaurant' => ['restaurants', ['latitude' => 'latitude', 'longitude' => 'longitude']],
        'tour_operator' => ['tour_operators', ['contact_number' => 'contact_number', 'price_tier' => 'price_tier']],
        'souvenir_center' => ['souvenir_centers', ['latitude' => 'latitude', 'longitude' => 'longitude']],
    ];

    protected $signature = 'listings:fill-demo-gaps {--file='.self::FILE.'} {--undo : Empty the fields that still hold the file\'s value} {--apply : Write the changes}';

    protected $description = 'Fill missing hours, visit lengths and positions of listings for the demonstration (dry run by default)';

    public function handle(): int
    {
        $rows = json_decode((string) @file_get_contents(base_path((string) $this->option('file'))), true)['updates'] ?? null;
        if (! is_array($rows)) {
            $this->error('The file cannot be read.');

            return self::FAILURE;
        }
        $count = ['listings changed' => 0, 'fields changed' => 0, 'fields left alone' => 0, 'listings not found' => 0];

        DB::transaction(function () use ($rows, &$count) {
            foreach ($rows as $row) {
                [$table, $allowed] = self::TABLES[$row['kind']];
                $listing = DB::table($table)->where('slug', $row['slug'])->lockForUpdate()->first();
                if ($listing === null) {
                    $count['listings not found']++;

                    continue;
                }
                $fill = array_intersect_key($row['fill'], $allowed);
                $write = [];
                foreach ($fill as $field => $value) {
                    $now = $listing->{$field};
                    if ($this->option('undo') ? $this->same($now, $value) : blank($now)) {
                        $write[$field] = $this->option('undo') ? null : $value;
                    }
                }
                // A position is one thing: never half of it.
                if (isset($fill['latitude']) && array_key_exists('latitude', $write) !== array_key_exists('longitude', $write)) {
                    unset($write['latitude'], $write['longitude']);
                }
                $count['fields changed'] += count($write);
                $count['fields left alone'] += count($fill) - count($write);
                if ($write !== []) {
                    $count['listings changed']++;
                    if ($this->option('apply')) {
                        DB::table($table)->where('id', $listing->id)->update($write);
                    }
                }
            }
        });

        foreach ($count as $label => $n) {
            $this->line("{$label}: {$n}");
        }
        $this->info($this->option('apply') ? 'Saved.' : 'Dry run: nothing was written. Add --apply to write.');

        return self::SUCCESS;
    }

    private function same(mixed $now, mixed $value): bool
    {
        return is_numeric($value) ? $now !== null && abs((float) $now - (float) $value) < 0.0000005 : $now === $value;
    }
}
