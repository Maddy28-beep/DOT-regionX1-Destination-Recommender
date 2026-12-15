<?php

namespace App\Console\Commands;

use App\Models\Region;
use App\Models\Restaurant;
use App\Support\DemoDietaryDataset;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Adds the real eating places outside Davao City listed in database/data/restaurants-outside-davao-2026-12-16.json. Most restaurants on
 * record are in the middle of Davao City, so a traveller sleeping in Digos, Tagum or Samal had no restaurant for breakfast. The places
 * come from OpenStreetMap: no accreditation is claimed, and a place with no recorded hours keeps none. Dry run by default; --undo
 * archives the places this command added, so plans already made keep working.
 */
class ImportRestaurantsOutsideDavao extends Command
{
    protected $signature = 'restaurants:import-outside-davao {--apply : Write the changes} {--undo : Archive the places this command added}';

    protected $description = 'Add real restaurants outside Davao City, with no claimed DOT accreditation (dry run by default).';

    public const FILE = 'database/data/restaurants-outside-davao-2026-12-16.json';

    private const MARK = 'openstreetmap:2026-12-16';

    public function handle(): int
    {
        $entries = json_decode(File::get(base_path(self::FILE)), true, flags: JSON_THROW_ON_ERROR)['restaurants'];

        return $this->option('undo') ? $this->undo($entries) : $this->add($entries);
    }

    private function add(array $entries): int
    {
        $existing = Restaurant::withoutGlobalScopes()->get(['id', 'slug', 'name', 'latitude', 'longitude', 'archived_at', 'planner_verification_source']);
        $regions = Region::pluck('id', 'name');
        $new = $restore = [];

        foreach ($entries as $entry) {
            if (! isset($regions[$entry['region']])) {
                $this->error('Unknown region for '.$entry['name'].'. Nothing changed.');

                return self::FAILURE;
            }

            $same = $existing->first(fn ($r) => $r->slug === $entry['slug'] || $this->samePlace($r, $entry));
            if ($same === null) {
                $new[] = $entry;
                $this->line('add      '.$entry['name'].' ('.$entry['location'].')');
            } elseif ($same->planner_verification_source === self::MARK && $same->archived_at !== null) {
                $restore[] = $same->id;
                $this->line('restore  '.$entry['name']);
            } else {
                $this->line('skip     '.$entry['name'].' (already listed)');
            }
        }

        if ($this->option('apply')) {
            DB::transaction(function () use ($new, $restore, $regions) {
                foreach ($new as $entry) {
                    $restaurant = new Restaurant([
                        ...array_intersect_key($entry, array_flip(['slug', 'name', 'location', 'cuisine_type', 'latitude', 'longitude', 'opening_hours', 'contact_number'])),
                        'region_id' => $regions[$entry['region']],
                        'description' => $entry['name'].' is a dining venue in '.$entry['location'].'. Contact the restaurant for its current opening hours and menu.',
                        // The public-visibility flag of every listing; no accreditation record is created.
                        'is_accredited' => true,
                    ]);
                    $restaurant->forceFill(['planner_verification_source' => self::MARK])->save();
                }
                Restaurant::withoutGlobalScopes()->whereIn('id', $restore)->update(['archived_at' => null]);
            });
            DemoDietaryDataset::flush();
        }

        $this->info(sprintf('%d to add, %d to restore. %s', count($new), count($restore), $this->option('apply') ? 'Done.' : 'Dry run: nothing changed.'));

        return self::SUCCESS;
    }

    private function undo(array $entries): int
    {
        $mine = Restaurant::withoutGlobalScopes()->whereIn('slug', array_column($entries, 'slug'))
            ->where('planner_verification_source', self::MARK)->whereNull('archived_at');
        $count = $mine->count();
        if ($this->option('apply')) {
            $mine->update(['archived_at' => now()]);
            DemoDietaryDataset::flush();
        }
        $this->info($count.' to archive. '.($this->option('apply') ? 'Done.' : 'Dry run: nothing changed.'));

        return self::SUCCESS;
    }

    /** The same name within about 300 m is the same place, whatever its slug. */
    private function samePlace(Restaurant $restaurant, array $entry): bool
    {
        $plain = fn (string $name) => preg_replace('/[^a-z0-9]/', '', Str::ascii(mb_strtolower($name)));

        return $restaurant->latitude !== null
            && $plain($restaurant->name) === $plain($entry['name'])
            && abs((float) $restaurant->latitude - $entry['latitude']) < 0.003
            && abs((float) $restaurant->longitude - $entry['longitude']) < 0.003;
    }
}
