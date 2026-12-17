<?php

namespace App\Console\Commands;

use App\Models\Accommodation;
use App\Models\AccreditationRecord;
use App\Models\Region;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Fictional places to stay in the towns that had few or none (25 of the 49 cities and municipalities had none), where a plan sent
 * the traveller to sleep hours away from the day's places. Every record is named "[SAMPLE]" and has a placeholder accreditation
 * record, so it is never counted as real and official-only mode leaves it out. Dry run by default; --undo removes exactly these.
 */
class DemoTownStays extends Command
{
    protected $signature = 'demo:town-stays {--apply : Write the changes} {--undo : Remove the stays this command added}';

    protected $description = 'Add (or remove) the sample places to stay in towns that have few or none.';

    public const FILE = 'database/data/region11-demo/town-stays.json';

    public function handle(): int
    {
        $entries = json_decode(File::get(base_path(self::FILE)), true, flags: JSON_THROW_ON_ERROR)['stays'];
        $apply = (bool) $this->option('apply');
        $existing = Accommodation::withoutGlobalScopes()->whereIn('slug', array_column($entries, 'slug'))->where('name', 'like', '%[SAMPLE]')->pluck('id', 'slug');

        if ($this->option('undo')) {
            if ($apply) {
                DB::transaction(fn () => $this->remove($existing->values()->all()));
            }
            $this->info($existing->count().' to remove. '.($apply ? 'Done.' : 'Dry run: nothing changed.'));

            return self::SUCCESS;
        }

        $regions = Region::pluck('id', 'name');
        // A database without the Region XI areas (a fresh install) has nothing to place them in.
        $new = array_values(array_filter($entries, fn ($entry) => isset($regions[$entry['region']]) && ! isset($existing[$entry['slug']])));
        if ($apply) {
            DB::transaction(function () use ($new, $regions) {
                foreach ($new as $entry) {
                    $this->add($entry, $regions[$entry['region']]);
                }
            });
        }
        $this->info(count($new).' to add, '.$existing->count().' already there. '.($apply ? 'Done.' : 'Dry run: nothing changed.'));

        return self::SUCCESS;
    }

    private function add(array $entry, int $regionId): void
    {
        $stay = new Accommodation;
        $stay->forceFill(array_intersect_key($entry, array_flip(['slug', 'name', 'location', 'type', 'description', 'price_tier', 'price_per_night',
            'resort_settings', 'latitude', 'longitude'])) + ['region_id' => $regionId, 'is_accredited' => true, 'rating' => 0, 'review_count' => 0,
                'check_in' => '14:00:00', 'check_out' => '12:00:00', 'operating_status' => 'open', 'created_at' => now()])->save();
        $id = (int) $stay->id;

        DB::table('accommodation_room_types')->insert(array_map(fn ($room) => ['accommodation_id' => $id] + $room, $entry['rooms']));
        DB::table('listing_amenities')->insert(array_map(fn ($amenity) => ['listing_kind' => 'accommodation', 'listing_id' => $id, 'amenity' => $amenity,
            'display_name' => null], $entry['amenities']));
        AccreditationRecord::query()->create([
            'listing_kind' => 'accommodation', 'listing_id' => $id, 'accreditation_number' => sprintf('SAMPLE-R11-S-%05d', $id), 'status' => 'Active',
            'issue_date' => '2026-12-01', 'expiration_date' => '2028-12-31', 'is_placeholder' => true,
        ]);
    }

    /** @param  list<int>  $ids */
    private function remove(array $ids): void
    {
        foreach (['itinerary_items' => 'accommodation_id', 'package_itinerary_stops' => 'accommodation_id', 'restaurants' => 'host_accommodation_id'] as $table => $column) {
            DB::table($table)->whereIn($column, $ids)->update([$column => null]);
        }
        foreach (['listing_photos', 'accreditation_records', 'listing_amenities', 'saved_listings'] as $table) {
            DB::table($table)->where('listing_kind', 'accommodation')->whereIn('listing_id', $ids)->delete();
        }
        foreach (['exit_survey_stays', 'accommodation_room_types'] as $table) {
            DB::table($table)->whereIn('accommodation_id', $ids)->delete();
        }
        Accommodation::withoutGlobalScopes()->whereIn('id', $ids)->delete();
    }
}
