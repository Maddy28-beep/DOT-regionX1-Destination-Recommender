<?php

namespace App\Console\Commands;

use App\Models\AccreditationRecord;
use App\Models\ListingPhoto;
use App\Models\Region;
use App\Models\Restaurant;
use App\Models\RestaurantFoodPreference;
use App\Support\DemoDietaryDataset;
use App\Support\DemoMealEvidence;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Fictional restaurants beside hotels that had no restaurant in reach for breakfast or dinner, or none for a halal, vegan or vegetarian
 * guest, so those meals were left as "(your choice)". Like the Region XI demonstration expansion, every record is is_demonstration, is
 * named "[SAMPLE]" and has a placeholder accreditation record: it exists only in demonstration mode and is never counted as real.
 * Dry run by default; --undo removes exactly the places in the file.
 */
class DemoHotelDining extends Command
{
    protected $signature = 'demo:hotel-dining {--apply : Write the changes} {--undo : Remove the restaurants this command added} {--towns : The set for town centres instead of the set for hotels}';

    protected $description = 'Add (or remove) the sample restaurants near hotels with no restaurant in reach (demonstration mode only).';

    public const FILE = 'database/data/region11-demo/hotel-dining.json';

    /** More of the same for town centres with few restaurants, where the sample stays of demo:town-stays are. */
    public const TOWN_FILE = 'database/data/region11-demo/town-dining.json';

    public function handle(): int
    {
        $entries = json_decode(File::get(base_path($this->option('towns') ? self::TOWN_FILE : self::FILE)), true, flags: JSON_THROW_ON_ERROR)['restaurants'];
        $apply = (bool) $this->option('apply');
        $existing = Restaurant::withoutGlobalScopes()->where('is_demonstration', true)->whereIn('slug', array_column($entries, 'slug'))->pluck('id', 'slug');

        if ($this->option('undo')) {
            if ($apply) {
                DB::transaction(fn () => $this->remove($existing->values()->all()));
                DemoDietaryDataset::flush();
            }
            $this->info($existing->count().' to remove. '.($apply ? 'Done.' : 'Dry run: nothing changed.'));

            return self::SUCCESS;
        }

        $regions = Region::pluck('id', 'name');
        // A database without the Region XI areas (a fresh install) has nothing to place them in.
        $entries = array_values(array_filter($entries, fn ($entry) => isset($regions[$entry['region']])));
        $new = array_values(array_filter($entries, fn ($entry) => ! isset($existing[$entry['slug']])));

        if ($apply && $new !== []) {
            DB::transaction(function () use ($new, $regions) {
                $ids = array_map(fn ($entry) => $this->add($entry, $regions[$entry['region']]), $new);
                DemoDietaryDataset::flush();
                $built = array_intersect_key(DemoMealEvidence::build(now('Asia/Manila')->toDateString()), array_flip($ids));
                $problems = DemoMealEvidence::validate($built);
                if ($problems !== []) {
                    throw new \RuntimeException('Sample meal evidence is inconsistent: '.$problems[0]);
                }
                foreach ($built as $entry) {
                    foreach ($entry['rows'] as $row) {
                        RestaurantFoodPreference::query()->forceCreate($row + ['created_at' => now(), 'updated_at' => now()]);
                    }
                }
            });
        }

        $this->info(count($new).' to add, '.$existing->count().' already there. '.($apply ? 'Done.' : 'Dry run: nothing changed.'));

        return self::SUCCESS;
    }

    private function add(array $entry, int $regionId): int
    {
        $restaurant = new Restaurant;
        $restaurant->forceFill(array_intersect_key($entry, array_flip(['slug', 'name', 'location', 'cuisine_type', 'description', 'price_tier',
            'opening_hours', 'latitude', 'longitude'])) + ['region_id' => $regionId, 'is_demonstration' => true, 'is_accredited' => true,
                'rating' => 0, 'review_count' => 0, 'operating_status' => 'open', 'created_at' => now()])->save();
        $id = (int) $restaurant->id;

        DB::table('listing_amenities')->insert(array_map(fn ($amenity) => ['listing_kind' => 'restaurant', 'listing_id' => $id, 'amenity' => $amenity,
            'display_name' => null], $entry['amenities']));
        // The generic illustrations already drawn for a sample restaurant of the same cuisine.
        foreach ($entry['photos'] as $i => $path) {
            ListingPhoto::withoutGlobalScopes()->create([
                'listing_kind' => 'restaurant', 'listing_id' => $id, 'path' => $path, 'category' => ListingPhoto::SAMPLE_CATEGORY, 'sort_order' => $i,
                'is_primary' => $i === 0, 'source_type' => 'other', 'source_name' => 'ExploreDVO demonstration illustration',
                'permission_basis' => 'generated_illustration', 'licence' => 'Original illustration drawn for the demonstration; no third-party content',
                'credit_text' => null, 'show_credit' => false,
            ]);
        }
        AccreditationRecord::query()->create([
            'listing_kind' => 'restaurant', 'listing_id' => $id, 'accreditation_number' => sprintf('SAMPLE-R11-H-%05d', $id), 'status' => 'Active',
            'issue_date' => '2026-12-01', 'expiration_date' => '2028-12-31', 'is_placeholder' => true,
        ]);

        return $id;
    }

    /** @param  list<int>  $ids */
    private function remove(array $ids): void
    {
        DB::table('itinerary_items')->whereIn('restaurant_id', $ids)->update(['restaurant_id' => null]);
        foreach (['listing_photos', 'accreditation_records', 'listing_amenities', 'saved_listings'] as $table) {
            DB::table($table)->where('listing_kind', 'restaurant')->whereIn('listing_id', $ids)->delete();
        }
        DB::table('restaurant_food_preferences')->whereIn('restaurant_id', $ids)->delete();
        Restaurant::withoutGlobalScopes()->whereIn('id', $ids)->delete();
    }
}
