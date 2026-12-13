<?php

namespace App\Console\Commands;

use App\Models\Destination;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Makes four well-known real places visible for the thesis demonstration. They were recorded on 2026-11-01 and kept hidden because they have
 * no DOT accreditation. `is_accredited` is the public-visibility flag here (see PublishReferencePlaces): no accreditation record is created,
 * so their picture shows the (i), never the DOT badge. San Pedro Cathedral is not in the list: it is already public under another record,
 * whose pin is moved onto the church. Only a record that still reads as expected is changed; --undo puts everything back. Dry run by default.
 */
class ShowKnownDemoPlaces extends Command
{
    protected $signature = 'destinations:show-known-places {--undo : Hide them again} {--apply : Write the changes}';

    protected $description = 'Show Bankerohan Market, Osmeña Park, Kaputian Beach and Paradise Island for the demonstration (dry run by default)';

    /** slug => [field => [before, after]] */
    public const CHANGES = [
        'bankerohan-public-market' => [
            'is_accredited' => [false, true],
            'location' => ['Davao City', 'Bankerohan, Davao City'],
            'description' => ['Public produce and food market. Vendor hours and purchases vary; confirm the selected stall before promising a meal. Visitor hours and current prices are unverified.',
                'A busy public market in the heart of Davao City, with stalls of fresh fruit, vegetables and local food. Prices and stall hours vary, so go early and ask the vendor.'],
        ],
        'osmena-park' => [
            'is_accredited' => [false, true],
            'location' => ['Davao City', 'Poblacion District, Davao City'],
            'description' => ['Small civic district public park for a walk or rest stop. Confirm current gate hours and access rules; current admission charges are unverified.',
                'A small public park in the old civic district of Davao City, a short walk from San Pedro Cathedral. A good place to rest between stops.'],
        ],
        'kaputian-beach' => [
            'is_accredited' => [false, true],
            'description' => ['Named Kaputian beach park on Samal. Confirm current visitor access, environmental charges and ferry availability. Hours and admission rates remain unverified.',
                'A public beach in Kaputian, on the southern part of Samal Island. Check the entrance and environmental fees and the ferry schedule before you go.'],
        ],
        'paradise-island-park-beach-resort' => [
            'is_accredited' => [false, true],
            'description' => ['Named Samal beach resort accepting visitors. Confirm day-pass access and prices. Operator publishes boat trips from 05:45 to 16:00; those are boat hours, not resort opening hours. Arrange return transport separately if staying later.',
                'A beach resort on Samal Island, across the water from Davao City, that also accepts day visitors. The resort\'s own boats run from 5:45 AM to 4:00 PM, so plan your trip back if you stay later. Check the day-pass price with the resort.'],
        ],
        'san-pedro-cathedral-sample' => [
            'latitude' => ['7.0640000', '7.0647230'],
            'longitude' => ['125.6080000', '125.6094791'],
        ],
    ];

    public function handle(): int
    {
        [$from, $to] = $this->option('undo') ? [1, 0] : [0, 1];

        DB::transaction(function () use ($from, $to) {
            foreach (self::CHANGES as $slug => $fields) {
                $place = Destination::withoutGlobalScopes()->where('slug', $slug)->lockForUpdate()->first();
                $state = match (true) {
                    $place === null => 'not in this database',
                    $this->reads($place, $fields, $to) => 'already done',
                    ! $this->reads($place, $fields, $from) => 'edited since, left alone',
                    default => 'changed',
                };
                $this->line(sprintf('%-36s %s', $slug, $state));

                if ($state === 'changed' && $this->option('apply')) {
                    DB::table('destinations')->where('id', $place->id)->update(array_map(fn ($pair) => $pair[$to], $fields));
                }
            }
        });
        $this->info($this->option('apply') ? 'Saved.' : 'Dry run: nothing was written. Add --apply to write.');

        return self::SUCCESS;
    }

    private function reads(Destination $place, array $fields, int $side): bool
    {
        foreach ($fields as $field => $pair) {
            $same = in_array($field, ['latitude', 'longitude'], true)
                ? abs((float) $place->{$field} - (float) $pair[$side]) < 0.0000005
                : $place->{$field} === $pair[$side];
            if (! $same) {
                return false;
            }
        }

        return true;
    }
}
