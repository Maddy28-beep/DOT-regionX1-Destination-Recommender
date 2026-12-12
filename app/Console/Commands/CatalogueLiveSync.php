<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Carries catalogue additions made in a local database to another database (the live server), matching records by slug,
 * never by id: the two databases number their rows differently.
 *
 *   export (on the computer that has the additions):
 *     php artisan catalogue:live-sync export --since=2026-12-11 --baseline=storage/app/<copy from before>.sqlite
 *   import (on the server; a dry run unless --apply):
 *     php artisan catalogue:live-sync import
 *     php artisan catalogue:live-sync import --apply
 *
 * The import only adds: destinations and restaurants whose slug is new, their tags, dietary records and photos, and opening
 * hours where a restaurant has none. One exception, listed in the bundle by name: a generic sample photo replaced by a real
 * one is unlinked (the row only; no file is deleted). Running it twice changes nothing the second time.
 */
class CatalogueLiveSync extends Command
{
    protected $signature = 'catalogue:live-sync
        {action : export or import}
        {--since= : export: rows created on or after this date}
        {--baseline= : export: a SQLite copy from before the changes, to find opening hours that were filled in and photos that were unlinked}
        {--file=database/data/live-sync-2026-12-13/bundle.json : the bundle to write or read}
        {--apply : import: write the changes (otherwise only report them)}';

    protected $description = 'Export local catalogue additions to a bundle, or import such a bundle (matching by slug).';

    private const PHOTO_DIR = 'data/listing-photos';

    public function handle(): int
    {
        return match ($this->argument('action')) {
            'export' => $this->export(),
            'import' => $this->import(),
            default => $this->failWith('The action must be export or import.'),
        };
    }

    private function export(): int
    {
        $since = (string) $this->option('since');
        if ($since === '') {
            return $this->failWith('--since is required for export.');
        }
        $regions = DB::table('regions')->pluck('name', 'id');
        $fileIndex = [];
        foreach (glob(database_path(self::PHOTO_DIR.'/*/*')) as $file) {
            $fileIndex[basename($file)][] = substr($file, strlen(database_path()) + 1);
        }

        $destinations = DB::table('destinations')->where('created_at', '>=', $since)->orderBy('id')->get();
        $restaurants = DB::table('restaurants')->where('created_at', '>=', $since)->orderBy('id')->get();
        $destSlugs = DB::table('destinations')->pluck('slug', 'id');
        $restSlugs = DB::table('restaurants')->pluck('slug', 'id');
        $stayslugs = Schema::hasTable('accommodations') ? DB::table('accommodations')->pluck('slug', 'id') : collect();

        $bundle = ['version' => 1, 'since' => $since, 'exported_at' => now()->toIso8601String(), 'destinations' => [], 'restaurants' => [],
            'restaurant_hours' => [], 'food_preferences' => [], 'photos' => [], 'unlink_photos' => []];

        foreach ($destinations as $d) {
            $row = $this->strip((array) $d);
            $row['region'] = $regions[$d->region_id] ?? null;
            unset($row['region_id']);
            $row['tags'] = DB::table('destination_tags')->where('destination_id', $d->id)->get(['kind', 'value', 'display_name'])->map(fn ($t) => (array) $t)->all();
            $bundle['destinations'][] = $row;
        }
        foreach ($restaurants as $r) {
            $row = $this->strip((array) $r);
            $row['region'] = $regions[$r->region_id] ?? null;
            $row['host_destination'] = $r->host_destination_id ? $destSlugs[$r->host_destination_id] ?? null : null;
            $row['host_accommodation'] = $r->host_accommodation_id ? $stayslugs[$r->host_accommodation_id] ?? null : null;
            unset($row['region_id'], $row['host_destination_id'], $row['host_accommodation_id']);
            $bundle['restaurants'][] = $row;
        }
        foreach (DB::table('restaurant_food_preferences')->where('created_at', '>=', $since)->orderBy('id')->get() as $f) {
            $row = $this->strip((array) $f);
            $row['restaurant'] = $restSlugs[$f->restaurant_id] ?? null;
            unset($row['restaurant_id']);
            $bundle['food_preferences'][] = $row;
        }
        foreach (DB::table('listing_photos')->where('created_at', '>=', $since)->orderBy('id')->get() as $p) {
            $slug = $p->listing_kind === 'destination' ? ($destSlugs[$p->listing_id] ?? null) : ($p->listing_kind === 'restaurant' ? ($restSlugs[$p->listing_id] ?? null) : null);
            $files = $fileIndex[basename($p->path)] ?? [];
            if ($slug === null || count($files) !== 1) {
                return $this->failWith("Photo {$p->path}: listing or source file not found exactly once.");
            }
            $row = $this->strip((array) $p);
            unset($row['listing_id']);
            $row['listing_slug'] = $slug;
            $row['source_file'] = str_replace('\\', '/', $files[0]);
            $row['source_sha256'] = hash_file('sha256', database_path($files[0]));
            $bundle['photos'][] = $row;
        }

        if ($baseline = $this->option('baseline')) {
            config(['database.connections.live_sync_baseline' => ['driver' => 'sqlite', 'database' => base_path($baseline), 'foreign_key_constraints' => false]]);
            $old = DB::connection('live_sync_baseline');
            $oldHours = $old->table('restaurants')->pluck('opening_hours', 'slug');
            foreach (DB::table('restaurants')->where('created_at', '<', $since)->whereNotNull('opening_hours')->get(['slug', 'opening_hours']) as $r) {
                if ($oldHours->has($r->slug) && blank($oldHours[$r->slug]) && filled($r->opening_hours)) {
                    $bundle['restaurant_hours'][] = ['slug' => $r->slug, 'opening_hours' => $r->opening_hours];
                }
            }
            $keptIds = DB::table('listing_photos')->pluck('id')->flip();
            $oldRestSlugs = $old->table('restaurants')->pluck('slug', 'id');
            $oldDestSlugs = $old->table('destinations')->pluck('slug', 'id');
            foreach ($old->table('listing_photos')->get(['id', 'listing_kind', 'listing_id', 'path']) as $p) {
                if (! $keptIds->has($p->id) && str_starts_with($p->path, 'listings/samples/')) {
                    $slug = $p->listing_kind === 'restaurant' ? ($oldRestSlugs[$p->listing_id] ?? null) : ($oldDestSlugs[$p->listing_id] ?? null);
                    if ($slug !== null) {
                        $bundle['unlink_photos'][] = ['listing_kind' => $p->listing_kind, 'listing_slug' => $slug, 'path' => $p->path];
                    }
                }
            }
        }

        File::ensureDirectoryExists(dirname(base_path($this->option('file'))));
        File::put(base_path($this->option('file')), json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        $this->info(sprintf('Wrote %s: %d destinations, %d restaurants, %d food records, %d photos, %d hours, %d sample photos to unlink.',
            $this->option('file'), count($bundle['destinations']), count($bundle['restaurants']), count($bundle['food_preferences']),
            count($bundle['photos']), count($bundle['restaurant_hours']), count($bundle['unlink_photos'])));

        return self::SUCCESS;
    }

    private function import(): int
    {
        $path = base_path($this->option('file'));
        if (! is_file($path)) {
            return $this->failWith("Bundle not found: {$this->option('file')}");
        }
        $bundle = json_decode(File::get($path), true);
        if (($bundle['version'] ?? null) !== 1) {
            return $this->failWith('Unknown bundle version.');
        }
        foreach ($bundle['photos'] as $p) {
            $file = database_path($p['source_file']);
            if (! is_file($file) || hash_file('sha256', $file) !== $p['source_sha256']) {
                return $this->failWith("Photo file missing or changed: {$p['source_file']}. Deploy the code first.");
            }
        }

        $apply = (bool) $this->option('apply');
        $regions = DB::table('regions')->pluck('id', 'name');
        $report = ['destinations' => [0, 0], 'tags' => 0, 'restaurants' => [0, 0], 'food_preferences' => [0, 0], 'photos' => [0, 0],
            'restaurant_hours' => [0, 0], 'unlink_photos' => [0, 0], 'problems' => []];

        $run = function () use ($bundle, $regions, &$report) {
            foreach ($bundle['destinations'] as $d) {
                if (DB::table('destinations')->where('slug', $d['slug'])->exists()) {
                    $report['destinations'][1]++;

                    continue;
                }
                if (! isset($regions[$d['region']])) {
                    $report['problems'][] = "Destination {$d['slug']}: unknown region {$d['region']}";

                    continue;
                }
                $tags = $d['tags'];
                $row = $this->fit('destinations', array_diff_key($d, ['tags' => 1, 'region' => 1]) + ['region_id' => $regions[$d['region']]]);
                $id = DB::table('destinations')->insertGetId($row);
                foreach ($tags as $t) {
                    DB::table('destination_tags')->insert(['destination_id' => $id] + $t);
                    $report['tags']++;
                }
                $report['destinations'][0]++;
            }

            foreach ($bundle['restaurants'] as $r) {
                if (DB::table('restaurants')->where('slug', $r['slug'])->exists()) {
                    $report['restaurants'][1]++;

                    continue;
                }
                if (! isset($regions[$r['region']])) {
                    $report['problems'][] = "Restaurant {$r['slug']}: unknown region {$r['region']}";

                    continue;
                }
                $row = array_diff_key($r, ['region' => 1, 'host_destination' => 1, 'host_accommodation' => 1]) + [
                    'region_id' => $regions[$r['region']],
                    'host_destination_id' => $r['host_destination'] ? DB::table('destinations')->where('slug', $r['host_destination'])->value('id') : null,
                    'host_accommodation_id' => $r['host_accommodation'] ? DB::table('accommodations')->where('slug', $r['host_accommodation'])->value('id') : null,
                ];
                DB::table('restaurants')->insert($this->fit('restaurants', $row));
                $report['restaurants'][0]++;
            }

            foreach ($bundle['food_preferences'] as $f) {
                $restaurantId = DB::table('restaurants')->where('slug', $f['restaurant'])->value('id');
                if (! $restaurantId) {
                    $report['problems'][] = "Food record: restaurant {$f['restaurant']} not found";

                    continue;
                }
                $same = DB::table('restaurant_food_preferences')->where('restaurant_id', $restaurantId)->where('preference', $f['preference'])
                    ->where('data_origin', $f['data_origin'])->where('source_url', $f['source_url'])->exists();
                if ($same) {
                    $report['food_preferences'][1]++;

                    continue;
                }
                DB::table('restaurant_food_preferences')->insert($this->fit('restaurant_food_preferences', array_diff_key($f, ['restaurant' => 1]) + ['restaurant_id' => $restaurantId]));
                $report['food_preferences'][0]++;
            }

            foreach ($bundle['photos'] as $p) {
                $table = $p['listing_kind'] === 'destination' ? 'destinations' : 'restaurants';
                $listingId = DB::table($table)->where('slug', $p['listing_slug'])->value('id');
                if (! $listingId) {
                    $report['problems'][] = "Photo {$p['path']}: {$p['listing_kind']} {$p['listing_slug']} not found";

                    continue;
                }
                if (DB::table('listing_photos')->where('listing_kind', $p['listing_kind'])->where('listing_id', $listingId)->where('path', $p['path'])->exists()) {
                    $report['photos'][1]++;

                    continue;
                }
                $disk = Storage::disk('public');
                if (! $this->dryRun && ! $disk->exists($p['path'])) {
                    $disk->put($p['path'], File::get(database_path($p['source_file'])));
                }
                DB::table('listing_photos')->insert($this->fit('listing_photos', array_diff_key($p, ['listing_slug' => 1, 'source_file' => 1, 'source_sha256' => 1]) + ['listing_id' => $listingId]));
                $report['photos'][0]++;
            }

            foreach ($bundle['restaurant_hours'] as $h) {
                $n = DB::table('restaurants')->where('slug', $h['slug'])
                    ->where(fn ($q) => $q->whereNull('opening_hours')->orWhere('opening_hours', ''))
                    ->update(['opening_hours' => $h['opening_hours']]);
                $report['restaurant_hours'][$n ? 0 : 1]++;
            }

            foreach ($bundle['unlink_photos'] as $u) {
                $table = $u['listing_kind'] === 'destination' ? 'destinations' : 'restaurants';
                $listingId = DB::table($table)->where('slug', $u['listing_slug'])->value('id');
                $hasReal = $listingId && DB::table('listing_photos')->where('listing_kind', $u['listing_kind'])->where('listing_id', $listingId)
                    ->where('path', 'not like', 'listings/samples/%')->exists();
                $n = $hasReal ? DB::table('listing_photos')->where('listing_kind', $u['listing_kind'])->where('listing_id', $listingId)->where('path', $u['path'])->delete() : 0;
                $report['unlink_photos'][$n ? 0 : 1]++;
            }
        };

        if ($apply) {
            DB::transaction($run);
        } else {
            // A dry run does the same work inside a transaction that is always rolled back, so the report is exact. Photo files are
            // only copied by --apply.
            DB::beginTransaction();
            try {
                $this->dryRun = true;
                $run();
            } finally {
                DB::rollBack();
            }
        }

        $this->line(json_encode(['apply' => $apply, 'database' => DB::connection()->getDriverName().':'.DB::connection()->getDatabaseName()] + collect($report)->map(
            fn ($v, $k) => is_array($v) && count($v) === 2 && is_int($v[0]) ? ['added' => $v[0], 'already_there' => $v[1]] : $v)->all(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->line($apply ? 'Applied.' : 'Dry run only: nothing was changed. Run again with --apply to write.');

        return $report['problems'] === [] ? self::SUCCESS : self::FAILURE;
    }

    private bool $dryRun = false;

    /** Keeps only the target table's columns and gives booleans and empty values the target's types (PostgreSQL rejects 0/1 for booleans). */
    private function fit(string $table, array $row): array
    {
        static $types = [];
        $types[$table] ??= collect(Schema::getColumns($table))->pluck('type_name', 'name')->all();
        $out = [];
        foreach ($row as $column => $value) {
            if ($column === 'id' || ! array_key_exists($column, $types[$table])) {
                continue;
            }
            $type = strtolower((string) $types[$table][$column]);
            $out[$column] = $value !== null && in_array($type, ['bool', 'boolean'], true) ? (bool) $value : $value;
        }

        return $out;
    }

    private function strip(array $row): array
    {
        unset($row['id']);

        return $row;
    }

    private function failWith(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
