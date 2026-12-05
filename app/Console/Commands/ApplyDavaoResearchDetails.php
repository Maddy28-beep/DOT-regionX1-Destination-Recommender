<?php

namespace App\Console\Commands;

use App\Models\Destination;
use App\Models\DestinationTag;
use App\Support\Amenities;
use App\Support\OpeningHours;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

/** Reviewed catalogue data only; uses existing role and opening-hours behaviour. */
class ApplyDavaoResearchDetails extends Command
{
    protected $signature = 'destinations:apply-davao-details {file? : Reviewed follow-up manifest} {--apply : Apply the review; otherwise preview} {--allow-production : Apply on a live server}';

    protected $description = 'Apply the sourced operational review of the 42 local Davao destinations.';

    public const MANIFEST = 'database/data/davao-42-details-2026-11-29.json';

    private const LIMITS = ['hours' => 100, 'visit_duration' => 50, 'entry_fee_min' => 30,
        'entry_fee_max' => 30, 'description' => 1000, 'website_url' => 255,
        'planning_notes' => 2000, 'itinerary_role' => 20];

    public function handle(): int
    {
        // A live server needs --allow-production (the project owner asked on 5 December 2026 for this on the live site).
        if (! app()->environment(['local', 'testing']) && ! $this->option('allow-production')) {
            $this->error('This review is applied locally unless you add --allow-production. Nothing changed.');
            return self::FAILURE;
        }
        try {
            $baseline = json_decode(File::get(base_path(self::MANIFEST)), true, flags: JSON_THROW_ON_ERROR);
            $manifest = $this->argument('file')
                ? json_decode(File::get($this->argument('file')), true, flags: JSON_THROW_ON_ERROR) : $baseline;
            $followup = ($manifest['format'] ?? '') === 'davao-31-followup-v1';
            $expected = $followup ? array_values(array_filter($baseline['records'], fn ($r) => $r['review']['planner_role'] === 'excluded')) : $baseline['records'];
            $expectedSlugs = array_column($expected, 'slug');
            $actualSlugs = array_column($manifest['records'] ?? [], 'slug');
            sort($expectedSlugs);
            sort($actualSlugs);
            if (! in_array($manifest['format'] ?? '', ['davao-42-details-v1', 'davao-31-followup-v1'], true)
                || count($expected) !== ($followup ? 31 : 42) || $actualSlugs !== $expectedSlugs) {
                throw new RuntimeException('Expected the complete reviewed destination scope.');
            }
            $apply = (bool) $this->option('apply');
            $report = DB::transaction(function () use ($manifest, $apply) {
                $seen = [];
                $plan = [];
                $report = ['reviewed' => count($manifest['records']), 'destinations_changed' => 0, 'values' => 0, 'amenities' => 0, 'eligible' => 0];
                foreach ($manifest['records'] as $record) {
                    $slug = $record['slug'] ?? '';
                    if (! $slug || isset($seen[$slug])) throw new RuntimeException('Missing or repeated identity.');
                    $seen[$slug] = true;
                    $d = Destination::where('slug', $slug)->lockForUpdate()->first();
                    if (! $d || $d->name !== $record['name'] || $d->isArchived()) throw new RuntimeException('Identity changed: '.$slug);
                    $changes = [];
                    foreach ($record['fields'] as $field => $edit) {
                        $value = $edit['value'] ?? null;
                        if (! isset(self::LIMITS[$field]) || ! is_scalar($value) || trim((string) $value) === ''
                            || mb_strlen((string) $value) > self::LIMITS[$field]
                            || ! $this->url($edit['source'] ?? null)) throw new RuntimeException('Invalid or unsourced field: '.$slug.'.'.$field);
                        if (str_starts_with($field, 'entry_fee_') && (! is_numeric($value) || $value < 0)) throw new RuntimeException('Invalid fee.');
                        if ($field === 'website_url' && ! $this->url($value)) throw new RuntimeException('Invalid website.');
                        $current = $d->getRawOriginal($field);
                        if ($this->same($field, $current, $value)) continue;
                        if (! array_key_exists('expected', $edit) || ! $this->same($field, $current, $edit['expected'])) {
                            throw new RuntimeException('Existing value changed: '.$slug.'.'.$field);
                        }
                        $changes[$field] = $value;
                    }
                    $role = $record['review']['planner_role'];
                    if (! in_array($role, ['excluded', 'optional', 'sightseeing'], true)
                        || ($changes['itinerary_role'] ?? $d->itinerary_role) !== $role) throw new RuntimeException('Role differs from review.');
                    if ($role !== 'excluded') {
                        if ($record['review']['access'] !== 'public_visits' || $d->latitude === null || $d->longitude === null) {
                            throw new RuntimeException('Access or coordinates not ready: '.$slug);
                        }
                        $hours = $changes['hours'] ?? $d->hours;
                        for ($day = 0; $day < 7; $day++) {
                            if (OpeningHours::windowsOn($hours, Carbon::parse('2026-11-30')->addDays($day)) === null) {
                                throw new RuntimeException('Unparseable visitor schedule: '.$slug);
                            }
                        }
                        $report['eligible']++;
                    }
                    $amenities = [];
                    foreach ($record['amenities'] as $amenity) {
                        if (! in_array($amenity['key'], Amenities::FOR_KIND['destination'], true) || ! $this->url($amenity['source'])) {
                            throw new RuntimeException('Invalid amenity: '.$slug);
                        }
                        $label = Amenities::label($amenity['key']);
                        if (! $d->tags()->where('kind', 'amenity')->where('value', $label)->exists()) $amenities[$label] = true;
                    }
                    if ($changes || $amenities) $report['destinations_changed']++;
                    $report['values'] += count($changes);
                    $report['amenities'] += count($amenities);
                    $plan[] = ['id' => $d->id, 'slug' => $slug,
                        'before' => array_intersect_key($d->getAttributes(), $changes), 'after' => $changes,
                        'amenities_added' => array_keys($amenities)];
                }
                if ($apply && ($report['values'] || $report['amenities'])) {
                    if (! File::put(storage_path('app/davao-42-details-'.now()->format('Ymd-His-u').'.json'),
                        json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES))) throw new RuntimeException('Cannot write recovery journal.');
                    foreach ($plan as $p) {
                        if ($p['after']) {
                            DB::table('destinations')->where('id', $p['id'])->update($p['after']);
                            // A query like this fires no model event, so the vector is asked for here.
                            app(\App\Support\PendingDestinationEmbeddings::class)->add($p['id']);
                        }
                        foreach ($p['amenities_added'] as $label) DestinationTag::firstOrCreate([
                            'destination_id' => $p['id'], 'kind' => 'amenity', 'value' => $label,
                        ]);
                    }
                }
                return $report;
            });
            $this->info(($apply ? 'Applied: ' : 'Preview: ').json_encode($report));
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Nothing changed: '.$e->getMessage());
            return self::FAILURE;
        }
    }

    private function url(mixed $value): bool
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_URL) && in_array(parse_url($value, PHP_URL_SCHEME), ['http', 'https'], true);
    }

    private function same(string $field, mixed $a, mixed $b): bool
    {
        if ($a === null || $b === null) return $a === $b;
        if (str_starts_with($field, 'entry_fee_')) return is_numeric($a) && is_numeric($b) && (float) $a === (float) $b;
        return (string) $a === (string) $b;
    }
}
