<?php

namespace App\Console\Commands;

use App\Models\EstablishmentAccount;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Applies a reviewed file of location corrections (docs in the file itself), and of rates that contradict a fictional stay's price label. A listing is matched by slug and changed only while
 * it still has the position the file expects, so running it twice, or after someone corrected the listing, changes nothing.
 * Listings an approved partner manages are left alone unless --include-managed is given. --undo puts the old values back the same careful way.
 */
class CorrectListingLocations extends Command
{
    protected $signature = 'listings:correct-locations {--file=database/data/listing-location-corrections-2026-12-13.json} {--undo} {--apply} {--include-managed : Also move listings an approved partner manages}';

    protected $description = 'Correct listing positions from a reviewed file (dry run unless --apply; --undo reverses it).';

    private const TABLES = ['destination' => 'destinations', 'restaurant' => 'restaurants', 'accommodation' => 'accommodations', 'souvenir_center' => 'souvenir_centers', 'tour_operator' => 'tour_operators'];

    public function handle(): int
    {
        $path = base_path((string) $this->option('file'));
        $updates = is_file($path) ? (json_decode((string) file_get_contents($path), true)['updates'] ?? null) : null;
        if (! is_array($updates)) {
            $this->error('Correction file not found or not readable.');

            return self::FAILURE;
        }
        foreach ($updates as $u) {
            foreach (['before', 'after'] as $side) {
                $lat = $u[$side]['latitude'] ?? null;
                $lng = $u[$side]['longitude'] ?? null;
                if (! isset(self::TABLES[$u['kind'] ?? '']) || empty($u['slug']) || ! is_numeric($lat) || ! is_numeric($lng)
                    || $lat < 5.3 || $lat > 8.4 || $lng < 124.7 || $lng > 127) {
                    $this->error('Invalid entry: '.($u['slug'] ?? '?').'. Nothing was changed.');

                    return self::FAILURE;
                }
            }
        }

        [$from, $to] = $this->option('undo') ? ['after', 'before'] : ['before', 'after'];
        $count = ['changed' => 0, 'already done' => 0, 'not found' => 0, 'different position, left alone' => 0, 'partner managed, left alone' => 0,
            'stay prices changed' => 0, 'stay prices left alone' => 0];

        $prices = json_decode((string) file_get_contents($path), true)['prices'] ?? [];
        DB::transaction(function () use ($updates, $prices, $from, $to, &$count) {
            foreach ($prices as $p) {
                $count[$this->price($p, $from, $to)]++;
            }
            foreach ($updates as $u) {
                $table = self::TABLES[$u['kind']];
                $row = DB::table($table)->where('slug', $u['slug'])->lockForUpdate()->first();
                $result = match (true) {
                    $row === null => 'not found',
                    $this->at($row, $u[$to]) && $row->location === $u[$to]['location'] => 'already done',
                    ! $this->at($row, $u[$from]) => 'different position, left alone',
                    ! $this->option('include-managed') && EstablishmentAccount::where('status', 'approved')->where('listing_kind', $u['kind'])->where('matched_listing_id', $row->id)->exists() => 'partner managed, left alone',
                    default => 'changed',
                };
                $count[$result]++;
                if ($result !== 'changed') {
                    if ($result !== 'already done') {
                        $this->line("{$u['slug']}: $result");
                    }
                    continue;
                }
                if ($this->option('apply')) {
                    $values = ['latitude' => $u[$to]['latitude'], 'longitude' => $u[$to]['longitude'], 'location' => $u[$to]['location']];
                    if (isset($u['after']['itinerary_role'])) {
                        $values['itinerary_role'] = $u[$to]['itinerary_role'];
                    }
                    if ($table === 'accommodations') {
                        $values['coordinate_provenance'] = null; // it described the position being replaced
                    }
                    DB::table($table)->where('id', $row->id)->update($values);
                }
            }
        });

        foreach ($count as $label => $n) {
            $this->line("$label: $n");
        }
        $this->info($this->option('apply') ? 'Applied.' : 'Dry run: nothing was written. Add --apply to write.');

        return self::SUCCESS;
    }

    /** A fictional stay's nightly rate, price label and rooms, changed only together and only while they are still as the file expects. */
    private function price(array $p, string $from, string $to): string
    {
        $stay = DB::table('accommodations')->where('slug', $p['slug'])->where('name', 'like', '%[SAMPLE]')->lockForUpdate()->first();
        $tier = fn (string $side) => $p['tier_'.$side] ?? $stay?->price_tier;
        if ($stay === null || (float) $stay->price_per_night !== (float) $p[$from] || $stay->price_tier !== $tier($from)) {
            return 'stay prices left alone';
        }
        if ($this->option('apply')) {
            DB::table('accommodations')->where('id', $stay->id)->update(['price_per_night' => $p[$to], 'price_tier' => $tier($to)]);
            foreach ($p['rooms'] as $room) {
                DB::table('accommodation_room_types')->where('accommodation_id', $stay->id)->where('name', $room['name'])
                    ->where('price_min', $room[$from][0])->where('price_max', $room[$from][1])
                    ->update(['price_min' => $room[$to][0], 'price_max' => $room[$to][1]]);
            }
        }

        return 'stay prices changed';
    }

    private function at(object $row, array $point): bool
    {
        return $row->latitude !== null && $row->longitude !== null
            && abs($row->latitude - $point['latitude']) < 0.00001 && abs($row->longitude - $point['longitude']) < 0.00001;
    }
}
