<?php

namespace App\Console\Commands;

use App\Models\Restaurant;
use App\Models\RestaurantFoodPreference as Record;
use App\Support\DemoDietaryDataset;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The demonstration dietary dataset (App\Support\DemoDietaryDataset) gives every existing restaurant made-up dietary answers, computed in
 * memory and never stored: there is nothing to seed, so nothing can be duplicated, left behind or leak into the live data. This command
 * shows what the dataset holds (coverage, distribution, geography, breakfast/lunch/dinner availability) and, only on request, clears
 * the rows and "[DEMO]" restaurants an earlier version of the demonstration wrote into a local database.
 *
 *   php artisan restaurants:dietary-demo                  the coverage report (read-only, safe anywhere)
 *   php artisan restaurants:dietary-demo --json           the same, as JSON
 *   php artisan restaurants:dietary-demo --remove         dry run of the cleanup of the earlier version's rows
 *   php artisan restaurants:dietary-demo --remove --apply do it (refused on a live server)
 */
class SeedDietaryDemo extends Command
{
    protected $signature = 'restaurants:dietary-demo {--json : Print the report as JSON} {--remove : Clean up demonstration rows and [DEMO] restaurants written by an earlier version} {--apply : With --remove, actually delete}';

    protected $description = 'Report the demonstration dietary dataset (every restaurant, in memory only); optionally clean up the earlier stored version.';

    public function handle(): int
    {
        if ($this->option('remove')) {
            return $this->cleanup();
        }

        DemoDietaryDataset::flush();
        $report = $this->report();

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info("Existing restaurants: {$report['restaurants']}; with a demonstration profile: {$report['profiled']} ({$report['coverage_percent']}%).");
        $this->line("Deliberately unknown (fallback fixtures): {$report['unknown_fixtures']}. Stored in the database: nothing (computed when demonstration mode is on).");
        $this->table(['Attribute', 'Supported', 'Not supported'], collect($report['attributes'])->map(fn ($a, $k) => [$k, $a['supported'], $a['not_supported']])->values()->all());
        $this->table(['Region', 'Restaurants', 'Halal', 'Vegan', 'Vegetarian', 'Open breakfast', 'Open lunch', 'Open dinner'], array_map('array_values', $report['regions']));
        $this->line('Profiles: '.json_encode($report['profiles']));

        return self::SUCCESS;
    }

    /** @return array<string, mixed> */
    public function report(): array
    {
        $summary = DemoDietaryDataset::summary();
        $all = DemoDietaryDataset::all();
        $regions = [];

        foreach (Restaurant::withoutGlobalScopes()->with('region:id,name')->whereNull('archived_at')->orderBy('id')->get() as $r) {
            $name = $r->region?->name ?? '(no region)';
            $states = $all[$r->id]['states'] ?? [];
            $row = $regions[$name] ?? ['region' => $name, 'restaurants' => 0, 'halal' => 0, 'vegan' => 0, 'vegetarian' => 0, 'breakfast' => 0, 'lunch' => 0, 'dinner' => 0];
            $row['restaurants']++;
            $row['halal'] += ($states['halal_certified']['support'] ?? null) === Record::SUPPORTED ? 1 : 0;
            $row['vegan'] += ($states['vegan']['support'] ?? null) === Record::SUPPORTED ? 1 : 0;
            $row['vegetarian'] += ($states['vegetarian']['support'] ?? null) === Record::SUPPORTED ? 1 : 0;

            foreach (['breakfast' => 8 * 60, 'lunch' => 12 * 60, 'dinner' => 18 * 60 + 30] as $meal => $minute) {
                $windows = \App\Support\OpeningHours::windows($r->opening_hours);
                $open = $windows === null || collect($windows)->contains(fn ($w) => $minute >= $w[0] && $minute + 30 <= $w[1]);
                $row[$meal] += $open ? 1 : 0;
            }

            $regions[$name] = $row;
        }

        ksort($regions);

        return [
            'restaurants' => $summary['restaurants'],
            'profiled' => $summary['profiled'],
            'coverage_percent' => $summary['restaurants'] > 0 ? round(100 * $summary['profiled'] / $summary['restaurants'], 1) : 0,
            'unknown_fixtures' => $summary['unknown_fixtures'],
            'profiles' => $summary['profiles'],
            'attributes' => array_map(fn ($k) => ['supported' => $summary['supported'][$k], 'not_supported' => $summary['not_supported'][$k]], array_combine(array_keys($summary['supported']), array_keys($summary['supported']))),
            'regions' => $regions,
        ];
    }

    private function cleanup(): int
    {
        $rows = Record::query()->where('data_origin', Record::DEMONSTRATION)->count();
        // The Region XI demonstration expansion (slug ending -r11demo) has its own rollback (demo:region11-expansion --rollback).
        $restaurants = Restaurant::withoutGlobalScopes()->where('is_demonstration', true)->where('slug', 'not like', '%-r11demo')->count();

        if (! $this->option('apply')) {
            $this->info("Dry run: would delete $restaurants [DEMO] restaurants and $rows stored demonstration rows. Add --apply to do it.");

            return self::SUCCESS;
        }

        if (app()->environment('production')) {
            $this->error('Refusing to change data on a live server. Nothing changed.');

            return self::FAILURE;
        }

        DB::transaction(function () {
            Record::query()->where('data_origin', Record::DEMONSTRATION)->delete();
            Restaurant::withoutGlobalScopes()->where('is_demonstration', true)->where('slug', 'not like', '%-r11demo')->delete();
        });
        $this->info("Removed $restaurants [DEMO] restaurants and $rows demonstration rows.");

        return self::SUCCESS;
    }
}
