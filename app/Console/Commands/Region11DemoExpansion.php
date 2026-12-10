<?php

namespace App\Console\Commands;

use App\Models\AccreditationRecord;
use App\Models\Destination;
use App\Models\DestinationEmbedding;
use App\Models\ListingPhoto;
use App\Models\Restaurant;
use App\Support\OpeningHours;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The Region XI demonstration expansion (docs/REGION11_DEMO_EXPANSION.md): 300 fictional destinations for every destination type and
 * 300 fictional restaurants, each placed on a validated road or trail point inside the Region XI city or municipality it names, with
 * three original illustrations. Every record is is_demonstration: it exists only in demonstration mode (a DOT demo link or the admin
 * switch) and is invisible to ordinary visitors. Every name ends "[SAMPLE]" and every record has a placeholder accreditation record,
 * so the existing "Sample Data" badges label it everywhere.
 *
 *   php artisan demo:region11-expansion                     validate the shipped records and pictures (read-only)
 *   php artisan demo:region11-expansion --apply             insert or update them (idempotent: matched on slug)
 *   php artisan demo:region11-expansion --rollback          remove every record of the expansion and its rows (dry run)
 *   php artisan demo:region11-expansion --rollback --apply  do it; add --files to delete the pictures too
 *   php artisan demo:region11-expansion --export-embeddings write the vectors of the expansion's places to its own JSON file
 *   php artisan demo:region11-expansion --import-embeddings load that file (no embedding model needed)
 */
class Region11DemoExpansion extends Command
{
    protected $signature = 'demo:region11-expansion {--apply} {--rollback} {--files} {--export-embeddings} {--import-embeddings} {--json} {--data= : Another records file (tests)}';

    protected $description = 'Validate, load or remove the Region XI demonstration dataset (demonstration mode only).';

    public const DATA = 'database/data/region11-demo/records.json';

    public const EMBEDDINGS = 'database/data/region11-demo/embeddings.json.gz';

    public const PHOTO_DIR = 'listings/region11-demo';

    public const SLUG_SUFFIX = '-r11demo';

    private const AMENITY_NAMES = ['parking' => 'Parking', 'restroom' => 'Restroom', 'ac' => 'Air conditioning', 'wifi' => 'Wi-Fi', 'kids' => 'Kid-friendly',
        'outdoor' => 'Outdoor seating', 'stepfree' => 'Step-free entrance', 'accwc' => 'Accessible restroom'];

    private const NOTE = 'Demonstration record: a fictional place created for the ExploreDVO capstone demonstration (Region XI demonstration expansion). It is not a real establishment; its details, hours, prices and pictures are illustrative. Visible only in demonstration mode.';

    public function handle(): int
    {
        if ($this->option('rollback')) {
            return $this->rollback();
        }
        if ($this->option('export-embeddings')) {
            return $this->exportEmbeddings();
        }
        if ($this->option('import-embeddings')) {
            return $this->importEmbeddings();
        }

        $data = json_decode((string) file_get_contents($this->option('data') ?: base_path(self::DATA)), true);
        $report = $this->validateAll($data);

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->info("Destinations: {$report['destinations']}, restaurants: {$report['restaurants']}, records failing a check: {$report['failing']}.");
            foreach ($report['failures'] as $check => $n) {
                $this->line("  $check: $n");
            }
        }

        if ($report['failing'] > 0) {
            $this->error('Nothing was written: fix the failing records first.');

            return self::FAILURE;
        }
        if (! $this->option('apply')) {
            $this->info('Validation passed. Add --apply to load the records.');

            return self::SUCCESS;
        }

        $this->load($data);

        return self::SUCCESS;
    }

    /** @return array{destinations: int, restaurants: int, failing: int, failures: array<string, int>, examples: array} */
    public function validateAll(array $data): array
    {
        $types = ['Beach & Leisure', 'Beach & Surfing', 'Nature & Adventure', 'Nature & Leisure', 'Adventure & Hiking', 'Wildlife', 'Cultural Heritage',
            'Farm Tourism', 'Wellness & Spa', 'Sports & Recreation', 'Food Tourism', 'Events & Conventions'];
        $failures = [];
        $examples = [];
        $failing = 0;
        $seenSlug = [];
        $seenName = [];
        $seenDescription = [];
        $seenPhoto = [];
        $realNames = array_flip(array_map('mb_strtolower', array_merge(
            Destination::withoutGlobalScopes()->where('slug', 'not like', '%'.self::SLUG_SUFFIX)->pluck('name')->all(),
            Restaurant::withoutGlobalScopes()->where('slug', 'not like', '%'.self::SLUG_SUFFIX)->pluck('name')->all(),
        )));
        $week = collect(range(0, 6))->map(fn ($d) => Carbon::parse('2026-12-14')->addDays($d));
        $disk = Storage::disk('public');

        foreach ([['destination', $data['destinations'] ?? []], ['restaurant', $data['restaurants'] ?? []]] as [$kind, $rows]) {
            foreach ($rows as $r) {
                $hours = $kind === 'destination' ? ($r['hours'] ?? null) : ($r['opening_hours'] ?? null);
                $days = $week->map(fn ($d) => OpeningHours::windowsOn($hours, $d));
                $checks = [
                    'geographic_validation_passed' => (bool) ($r['validation']['passed'] ?? false),
                    'slug_unique' => ! isset($seenSlug[$r['slug']]) && str_ends_with($r['slug'], self::SLUG_SUFFIX),
                    'name_unique_and_marked' => ! isset($seenName[mb_strtolower($r['name'])]) && ! isset($realNames[mb_strtolower($r['name'])]) && str_ends_with($r['name'], ' [SAMPLE]'),
                    'description_unique' => ! isset($seenDescription[$r['description']]) && mb_strlen($r['description']) >= 150 && mb_strlen($r['description']) <= 1000,
                    'location_complete' => filled($r['location']) && filled($r['municipality']) && filled($r['province']) && in_array((int) $r['region_id'], range(1, 7), true),
                    'coordinates_in_region_bounds' => $r['latitude'] >= 5.2 && $r['latitude'] <= 8.2 && $r['longitude'] >= 125.0 && $r['longitude'] <= 126.7,
                    'hours_readable_every_day' => $days->every(fn ($w) => $w !== null) && $days->contains(fn ($w) => $w !== []),
                    'three_distinct_photos' => count(array_unique($r['photos'])) === 3,
                ];
                if ($kind === 'destination') {
                    $checks['type_supported'] = in_array($r['type'], $types, true);
                    $checks['role_supported'] = isset(Destination::ITINERARY_ROLES[$r['itinerary_role']]);
                    $checks['price_consistent'] = in_array($r['price_tier'], ['Free', 'Budget-Friendly', 'Mid-range', 'Premium'], true)
                        && $r['entry_fee_min'] <= $r['entry_fee_max'] && ($r['price_tier'] !== 'Free' || $r['entry_fee_max'] == 0);
                    $checks['duration_readable'] = \App\Services\Recommendation\ContentBased\PreferenceFit::hours($r['visit_duration']) !== null;
                    $checks['tags_present'] = $r['category_tags'] !== [] && $r['amenity_tags'] !== [];
                } else {
                    $checks['price_consistent'] = in_array($r['price_tier'], ['Budget-Friendly', 'Mid-range', 'Premium'], true)
                        && $r['cost_per_person'][0] < $r['cost_per_person'][1];
                    $checks['cuisine_present'] = filled($r['cuisine_type']);
                    $checks['amenities_supported'] = array_diff($r['amenities'], array_keys(self::AMENITY_NAMES)) === [];
                }
                if ($disk->exists($r['photos'][0] ?? '')) {
                    $sums = array_map(fn ($p) => $disk->exists($p) ? sha1($disk->get($p)) : null, $r['photos']);
                    $checks['photos_present_and_unique'] = ! in_array(null, $sums, true) && count(array_unique($sums)) === 3
                        && array_intersect($sums, array_keys($seenPhoto)) === [];
                    foreach ($sums as $s) {
                        $seenPhoto[$s] = true;
                    }
                } else {
                    $checks['photos_present_and_unique'] = false;
                }

                $seenSlug[$r['slug']] = true;
                $seenName[mb_strtolower($r['name'])] = true;
                $seenDescription[$r['description']] = true;

                $failed = array_keys(array_filter($checks, fn ($ok) => ! $ok));
                if ($failed !== []) {
                    $failing++;
                    foreach ($failed as $f) {
                        $failures[$f] = ($failures[$f] ?? 0) + 1;
                        if (count($examples[$f] ?? []) < 3) {
                            $examples[$f][] = $r['slug'];
                        }
                    }
                }
            }
        }

        return ['destinations' => count($data['destinations'] ?? []), 'restaurants' => count($data['restaurants'] ?? []), 'failing' => $failing,
            'failures' => $failures, 'examples' => $examples];
    }

    private function load(array $data): void
    {
        $now = now();
        $made = ['destinations' => 0, 'restaurants' => 0];

        foreach (array_chunk($data['destinations'], 200) as $chunk) {
            DB::transaction(function () use ($chunk, $now, &$made) {
                foreach ($chunk as $r) {
                    $d = Destination::withoutGlobalScopes()->firstOrNew(['slug' => $r['slug']]);
                    $d->forceFill([
                        'name' => $r['name'], 'location' => $r['location'], 'region_id' => $r['region_id'], 'type' => $r['type'],
                        'itinerary_role' => $r['itinerary_role'], 'description' => $r['description'], 'is_accredited' => true, 'is_demonstration' => true,
                        'rating' => 0, 'review_count' => 0, 'price_tier' => $r['price_tier'], 'entry_fee_min' => $r['entry_fee_min'],
                        'entry_fee_max' => $r['entry_fee_max'], 'visit_duration' => $r['visit_duration'], 'best_time' => $r['best_time'],
                        'hours' => $r['hours'], 'latitude' => $r['latitude'], 'longitude' => $r['longitude'], 'featured' => false,
                        'operating_status' => 'open', 'planning_notes' => self::NOTE,
                    ]);
                    if (! $d->exists) {
                        $d->created_at = $now;
                    }
                    $d->save();
                    DB::table('destination_tags')->where('destination_id', $d->id)->delete();
                    DB::table('destination_tags')->insert(array_merge(
                        array_map(fn ($t) => ['destination_id' => $d->id, 'kind' => 'category', 'value' => $t, 'display_name' => null], $r['category_tags']),
                        array_map(fn ($t) => ['destination_id' => $d->id, 'kind' => 'amenity', 'value' => $t, 'display_name' => null], $r['amenity_tags']),
                    ));
                    $this->photosAndAccreditation('destination', $d->id, $r['photos'], 'D', $made['destinations'] + 1, $now);
                    $made['destinations']++;
                }
            });
        }

        foreach (array_chunk($data['restaurants'], 200) as $chunk) {
            DB::transaction(function () use ($chunk, $now, &$made) {
                foreach ($chunk as $r) {
                    $x = Restaurant::withoutGlobalScopes()->firstOrNew(['slug' => $r['slug']]);
                    $x->forceFill([
                        'name' => $r['name'], 'location' => $r['location'], 'region_id' => $r['region_id'], 'cuisine_type' => $r['cuisine_type'],
                        'description' => $r['description'], 'is_demonstration' => true, 'is_accredited' => true, 'rating' => 0, 'review_count' => 0,
                        'price_tier' => $r['price_tier'], 'opening_hours' => $r['opening_hours'], 'contact_number' => null,
                        'latitude' => $r['latitude'], 'longitude' => $r['longitude'], 'operating_status' => 'open',
                    ]);
                    if (! $x->exists) {
                        $x->created_at = $now;
                    }
                    $x->save();
                    DB::table('listing_amenities')->where('listing_kind', 'restaurant')->where('listing_id', $x->id)->delete();
                    DB::table('listing_amenities')->insert(array_map(fn ($a) => ['listing_kind' => 'restaurant', 'listing_id' => $x->id, 'amenity' => $a,
                        'display_name' => null], $r['amenities']));
                    $this->photosAndAccreditation('restaurant', $x->id, $r['photos'], 'R', $made['restaurants'] + 1, $now);
                    $made['restaurants']++;
                }
            });
        }

        \App\Support\DemoDietaryDataset::flush();
        $this->info("Loaded {$made['destinations']} demonstration destinations and {$made['restaurants']} demonstration restaurants.");
    }

    private function photosAndAccreditation(string $kind, int $id, array $photos, string $letter, int $n, Carbon $now): void
    {
        ListingPhoto::withoutGlobalScopes()->where('listing_kind', $kind)->where('listing_id', $id)->delete();
        foreach ($photos as $i => $path) {
            ListingPhoto::withoutGlobalScopes()->create([
                'listing_kind' => $kind, 'listing_id' => $id, 'path' => $path, 'category' => ListingPhoto::SAMPLE_CATEGORY, 'sort_order' => $i,
                'is_primary' => $i === 0, 'source_type' => 'other', 'source_name' => 'ExploreDVO demonstration illustration',
                'permission_basis' => 'generated_illustration', 'licence' => 'Original illustration drawn for the demonstration; no third-party content',
                'credit_text' => null, 'show_credit' => false,
            ]);
        }
        AccreditationRecord::query()->where('listing_kind', $kind)->where('listing_id', $id)->delete();
        AccreditationRecord::query()->create([
            'listing_kind' => $kind, 'listing_id' => $id, 'accreditation_number' => sprintf('SAMPLE-R11-%s-%04d', $letter, $n), 'status' => 'Active',
            'issue_date' => '2026-12-01', 'expiration_date' => '2028-12-31', 'is_placeholder' => true,
        ]);
    }

    private function rollback(): int
    {
        $destinations = Destination::withoutGlobalScopes()->where('is_demonstration', true)->where('slug', 'like', '%'.self::SLUG_SUFFIX)->pluck('id');
        $restaurants = Restaurant::withoutGlobalScopes()->where('is_demonstration', true)->where('slug', 'like', '%'.self::SLUG_SUFFIX)->pluck('id');
        $this->info("The expansion holds {$destinations->count()} destinations and {$restaurants->count()} restaurants.");

        if (! $this->option('apply')) {
            $this->info('Dry run: nothing removed. Add --apply to remove them (and --files to delete their pictures).');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($destinations, $restaurants) {
            foreach ($destinations->chunk(500) as $ids) {
                DB::table('destination_tags')->whereIn('destination_id', $ids)->delete();
                DB::table('destination_embeddings')->whereIn('destination_id', $ids)->delete();
                DB::table('itinerary_items')->whereIn('destination_id', $ids)->update(['destination_id' => null]);
                foreach (['listing_photos', 'accreditation_records', 'saved_listings'] as $table) {
                    DB::table($table)->where('listing_kind', 'destination')->whereIn('listing_id', $ids)->delete();
                }
                Destination::withoutGlobalScopes()->whereIn('id', $ids)->delete();
            }
            foreach ($restaurants->chunk(500) as $ids) {
                DB::table('itinerary_items')->whereIn('restaurant_id', $ids)->update(['restaurant_id' => null]);
                foreach (['listing_photos', 'accreditation_records', 'listing_amenities', 'saved_listings'] as $table) {
                    DB::table($table)->where('listing_kind', 'restaurant')->whereIn('listing_id', $ids)->delete();
                }
                DB::table('restaurant_food_preferences')->whereIn('restaurant_id', $ids)->delete();
                Restaurant::withoutGlobalScopes()->whereIn('id', $ids)->delete();
            }
        });

        if ($this->option('files')) {
            Storage::disk('public')->deleteDirectory(self::PHOTO_DIR);
        }
        \App\Support\DemoDietaryDataset::flush();
        $this->info('Removed. Real records were not touched.');

        return self::SUCCESS;
    }

    private function exportEmbeddings(): int
    {
        $rows = DestinationEmbedding::query()->join('destinations', 'destinations.id', '=', 'destination_embeddings.destination_id')
            ->where('destinations.slug', 'like', '%'.self::SLUG_SUFFIX)->orderBy('destinations.slug')
            ->get(['destinations.slug', 'destination_embeddings.model', 'destination_embeddings.text_hash', 'destination_embeddings.vector']);
        $out = [];
        foreach ($rows as $row) {
            $vector = is_string($row->vector) ? json_decode($row->vector, true) : $row->vector;
            $out[$row->slug] = ['model' => $row->model, 'text_hash' => $row->text_hash, 'vector' => array_map(fn ($x) => round((float) $x, 5), $vector)];
        }
        file_put_contents(base_path(self::EMBEDDINGS), gzencode(json_encode(['embeddings' => $out], JSON_UNESCAPED_SLASHES), 9));
        $this->info('Exported '.count($out).' vectors.');

        return self::SUCCESS;
    }

    private function importEmbeddings(): int
    {
        $data = json_decode((string) gzdecode((string) file_get_contents(base_path(self::EMBEDDINGS))), true)['embeddings'] ?? [];
        $ids = Destination::withoutGlobalScopes()->where('slug', 'like', '%'.self::SLUG_SUFFIX)->pluck('id', 'slug');
        $n = 0;
        foreach ($data as $slug => $row) {
            if (! isset($ids[$slug])) {
                continue;
            }
            DestinationEmbedding::updateOrCreate(['destination_id' => $ids[$slug]], ['model' => $row['model'], 'dimensions' => count($row['vector']),
                'text_hash' => $row['text_hash'], 'vector' => $row['vector']]);
            $n++;
        }
        $this->info("Imported $n vectors.");

        return self::SUCCESS;
    }
}
