<?php

namespace App\Console\Commands;

use App\Models\RestaurantFoodPreference as Record;
use App\Support\DemoMealEvidence;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Simulated structured meal evidence for the demonstration restaurants (App\Support\DemoMealEvidence).
 * Without options it only builds and checks, writing nothing. --apply replaces the demonstration evidence of the demonstration
 * restaurants (never a real restaurant's), all or nothing; --rollback removes it. Re-running --apply is safe.
 */
class DemoMealEvidenceCommand extends Command
{
    protected $signature = 'demo:meal-evidence {--apply} {--rollback} {--checked-on= : review date written on the rows (default today)} {--json}';

    protected $description = 'Build, check, load or remove the simulated meal evidence of the demonstration restaurants';

    public function handle(): int
    {
        $scope = fn () => Record::query()->where('data_origin', Record::DEMONSTRATION)->whereIn('preference', [DemoMealEvidence::PREFERENCE, 'halal_certified'])
            ->whereIn('restaurant_id', DB::table('restaurants')->where('is_demonstration', true)->select('id'));
        $real = fn () => Record::query()->whereIn('restaurant_id', DB::table('restaurants')->where('is_demonstration', false)->select('id'))->count();

        if ($this->option('rollback')) {
            $before = $real();
            $n = DB::transaction(fn () => $scope()->delete());
            $this->info("Removed {$n} simulated evidence rows. Real restaurants' rows: {$before} before, {$real()} after.");

            return self::SUCCESS;
        }

        $checkedOn = $this->option('checked-on') ?: now('Asia/Manila')->toDateString();
        $built = DemoMealEvidence::build($checkedOn);
        $problems = DemoMealEvidence::validate($built);
        $report = self::coverage($built) + ['checked_on' => $checkedOn, 'problems' => $problems];

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->line("Demonstration restaurants: {$report['restaurants']}, with evidence: {$report['with_evidence']}, left unknown: {$report['without_evidence']}, meal options: {$report['options']}");
            foreach ($report['per_requirement'] as $key => $n) {
                $this->line(sprintf('  %-22s %d', $key, $n));
            }
            $this->line('Problems: '.count($problems));
            foreach (array_slice($problems, 0, 20) as $p) {
                $this->error('  '.$p);
            }
        }

        if ($problems !== []) {
            $this->error('Not loaded: fix the problems first.');

            return self::FAILURE;
        }

        if ($this->option('apply')) {
            $before = $real();
            DB::transaction(function () use ($scope, $built) {
                $scope()->delete();
                foreach ($built as $entry) {
                    foreach ($entry['rows'] as $row) {
                        Record::query()->forceCreate($row + ['created_at' => now(), 'updated_at' => now()]);
                    }
                }
            });
            $after = $real();
            if ($before !== $after) {
                $this->error("Real restaurants' rows changed ({$before} -> {$after}).");

                return self::FAILURE;
            }
            $this->info('Loaded '.$scope()->count()." simulated evidence rows. Real restaurants' rows unchanged ({$after}).");
        }

        return self::SUCCESS;
    }

    /** Coverage of the built evidence: restaurants with one option meeting each requirement, and the combinations met by one option. */
    public static function coverage(array $built): array
    {
        $per = [];
        $combos = [];
        $options = 0;
        $with = 0;
        foreach ($built as $entry) {
            $row = collect($entry['rows'])->firstWhere('preference', DemoMealEvidence::PREFERENCE);
            if ($row === null) {
                continue;
            }
            $with++;
            $seen = [];
            foreach (json_decode($row['evidence'], true)['meal_options'] as $o) {
                $options++;
                $seen = array_merge($seen, $o['supports']);
                $s = $o['supports'];
                sort($s);
                $combos[count($s) >= 3 ? '3+' : (string) count($s)] = ($combos[count($s) >= 3 ? '3+' : (string) count($s)] ?? 0) + 1;
            }
            foreach (array_unique($seen) as $k) {
                $per[$k] = ($per[$k] ?? 0) + 1;
            }
        }
        ksort($per);

        $gaps = collect($built)->flatMap(fn ($e) => $e['gaps'])->countBy()->sortKeys()->all();
        $profiles = collect($built)->countBy(fn ($e) => $e['profile'].($e['rows'] === [] ? ' (no evidence)' : ''))->sortKeys()->all();

        return ['claims_not_evidenced' => $gaps, 'profiles' => $profiles, 'restaurants' => count($built), 'with_evidence' => $with, 'without_evidence' => count($built) - $with, 'options' => $options,
            'per_requirement' => $per, 'options_by_number_of_requirements' => $combos];
    }
}
