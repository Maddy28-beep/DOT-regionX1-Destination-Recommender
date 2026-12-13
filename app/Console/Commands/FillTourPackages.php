<?php

namespace App\Console\Commands;

use App\Models\Accommodation;
use App\Models\AccreditationRecord;
use App\Models\Destination;
use App\Models\Package;
use App\Models\Region;
use App\Models\Restaurant;
use App\Models\TourOperator;
use App\Services\Packages\PackageTimeline;
use App\Support\TourPackageCatalogue;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Completes the five sample tour packages and adds ten more (App\Support\TourPackageCatalogue), so every province has ready-made trips
 * for the thesis demonstration.
 *
 * Every package here belongs to one of the five SAMPLE tour operators and carries a placeholder accreditation record, so its picture shows
 * the (i) and never the DOT badge; none is attached to a real accredited operator. The stops are places already in the catalogue. The times
 * are worked out here: each journey takes the slower estimate of the trip planner's own travel estimator. A package that was edited since,
 * or whose sample operator is missing, is left alone. Dry run by default; --undo takes everything back.
 */
class FillTourPackages extends Command
{
    protected $signature = 'packages:fill-tours {--undo : Take the changes back} {--apply : Write the changes}';

    protected $description = 'Complete the sample tour packages and add more for the demonstration (dry run by default)';

    /** Only a package or operator whose every record is a placeholder is ever touched. */
    private const RECORD_PREFIX = 'SAMPLE-PKG-';

    public function handle(PackageTimeline $timeline): int
    {
        DB::transaction(function () use ($timeline) {
            foreach (TourPackageCatalogue::all() as $slug => $spec) {
                $this->line(sprintf('%-46s %s', $slug, $this->option('undo') ? $this->undo($slug, $spec) : $this->fill($slug, $spec, $timeline)));
            }
        });
        $this->info($this->option('apply') ? 'Saved.' : 'Dry run: nothing was written. Add --apply to write.');

        return self::SUCCESS;
    }

    private function fill(string $slug, array $spec, PackageTimeline $timeline): string
    {
        $package = Package::where('slug', $slug)->lockForUpdate()->first();
        $isNew = isset($spec['new']);

        if ($package?->hasTimedStops()) {
            return 'already done';
        }
        if ($package ? ($isNew || ! $this->isSample($package)) : ! $isNew) {
            return $package ? 'not one of ours, left alone' : 'not in this database';
        }

        if ($package && ! str_contains((string) $package->description, 'curated tour package covering') && ! str_contains((string) $package->description, ': a ready-made trip in ')) {
            return 'edited since, left alone';
        }

        $operator = $package?->tourOperator ?? TourOperator::where('slug', $spec['operator'])->first();
        $region = Region::where('name', $spec['region'])->first();
        if (! $operator || ! $region || ! $this->isSample($operator)) {
            return 'its sample operator is not in this database';
        }

        $meet = Destination::where('slug', $spec['meet'][1])->first();
        $days = $this->days($spec, $meet, $timeline);
        if ($days === null) {
            return 'a place it needs is not in this database';
        }
        if (! $this->option('apply')) {
            return $isNew ? 'to be added' : 'to be completed';
        }

        $details = [
            'description' => $spec['description'], 'meeting_point' => $spec['meet'][0], 'latitude' => $meet->latitude, 'longitude' => $meet->longitude,
            'not_included' => $spec['not_included'], 'what_to_bring' => $spec['bring'], 'group_min' => $spec['group'][0], 'group_max' => $spec['group'][1],
            'difficulty' => $spec['difficulty'],
        ];

        if ($isNew) {
            $package = Package::create($details + $spec['new'] + [
                'slug' => $slug, 'location' => $region->name, 'region_id' => $region->id, 'tour_operator_id' => $operator->id,
                'provider_name' => $operator->name, 'is_accredited' => true, 'rating' => 0, 'review_count' => 0, 'featured' => false,
            ]);
            foreach ($spec['inclusions'] as $item) {
                $package->inclusions()->create(['item' => $item]);
            }
            AccreditationRecord::create([
                'listing_kind' => 'package', 'listing_id' => $package->id, 'accreditation_number' => self::RECORD_PREFIX.sprintf('%04d', $package->id),
                'status' => 'Active', 'issue_date' => '2026-12-01', 'expiration_date' => '2028-12-31', 'is_placeholder' => true,
            ]);
        } else {
            $package->update($details);
            $package->itineraryDays()->delete();
        }

        foreach ($days as $number => $day) {
            $row = $package->itineraryDays()->create(['day_number' => $number, 'title' => $day['title'], 'description' => $day['description']]);
            foreach ($day['stops'] as $order => $stop) {
                $row->stops()->create($stop + ['sort_order' => $order]);
            }
        }

        return $isNew ? 'added' : 'completed';
    }

    private function undo(string $slug, array $spec): string
    {
        $package = Package::where('slug', $slug)->lockForUpdate()->first();
        if (! $package || ! $this->isSample($package)) {
            return 'not in this database';
        }
        if (! $this->option('apply')) {
            return isset($spec['new']) ? 'to be removed' : 'to be put back';
        }

        if (isset($spec['new'])) {
            // A trip somebody already made from it keeps its own copy of the days; only the link is emptied.
            $package->accreditationRecords()->delete();
            $package->delete();

            return 'removed';
        }

        $package->itineraryDays()->delete();
        foreach ($spec['before']['days'] as $i => [$title, $description]) {
            $package->itineraryDays()->create(['day_number' => $i + 1, 'title' => $title, 'description' => $description]);
        }
        $package->update([
            'description' => $spec['before']['description'], 'meeting_point' => null, 'latitude' => null, 'longitude' => null,
            'not_included' => null, 'what_to_bring' => null, 'group_min' => null, 'group_max' => null, 'difficulty' => null,
        ]);

        return 'put back';
    }

    private function isSample(Package|TourOperator $listing): bool
    {
        return app(\App\Support\SampleData::class)->isSample($listing);
    }

    /** Each day's stops with their times, or null when a place the package is about is missing. */
    private function days(array $spec, ?Destination $meet, PackageTimeline $timeline): ?array
    {
        if (! $meet || $meet->latitude === null) {
            return null;
        }
        $base = ['lat' => (float) $meet->latitude, 'lng' => (float) $meet->longitude, 'region' => null];
        $days = [];
        $last = count($spec['days']);

        foreach ($spec['days'] as $i => $day) {
            $number = $i + 1;
            $clock = Carbon::parse($day['start']);
            $at = $number === 1 ? $base : ($slept ?? null);
            $stops = [['kind' => 'baseline', 'starts_at' => $clock->format('H:i'), 'ends_at' => $number === 1 ? $clock->copy()->addMinutes(15)->format('H:i') : null,
                'title' => $number === 1 ? 'Meet at '.$spec['meet'][0] : $day['from'], 'note' => $number === 1 ? 'Be there by '.$clock->format('g:i A').'. The group leaves 15 minutes later.' : null,
                'accommodation_id' => $number === 1 ? null : ($sleptId ?? null)]];
            if ($number === 1) {
                $clock->addMinutes(15);
            }

            foreach ($day['stops'] as $stop) {
                [$kind, $ref, $minutes, $title, $note] = array_pad($stop, 5, null);
                $place = $this->place($ref);
                if ($place === null && $kind === 'activity' && $ref !== null) {
                    return null;
                }
                $here = $place && $place->latitude !== null
                    ? ['lat' => (float) $place->latitude, 'lng' => (float) $place->longitude, 'region' => $place->region?->name] : null;
                if ($at && $here && ($leg = $timeline->leg($at, $here))) {
                    $clock->addMinutes($leg['max_minutes']);
                }
                if (isset($stop['at']) && $clock->lt($earliest = Carbon::parse($stop['at']))) {
                    $clock = $earliest;
                }

                $stops[] = [
                    'kind' => $kind, 'starts_at' => $clock->format('H:i'),
                    'ends_at' => $kind === 'overnight' ? null : $clock->copy()->addMinutes($minutes)->format('H:i'), 'title' => $title, 'note' => $note,
                    'destination_id' => $place instanceof Destination ? $place->id : null,
                    'restaurant_id' => $place instanceof Restaurant ? $place->id : null,
                    'accommodation_id' => $place instanceof Accommodation ? $place->id : null,
                ];
                if ($kind === 'overnight') {
                    [$slept, $sleptId] = [$here, $place?->id];
                }
                $clock->addMinutes($kind === 'overnight' ? 0 : $minutes);
                $at = $here;
            }

            if ($number === $last) {
                if ($at && ($leg = $timeline->leg($at, $base))) {
                    $clock->addMinutes($leg['max_minutes']);
                }
                $stops[] = ['kind' => 'departure', 'starts_at' => $clock->format('H:i'), 'title' => 'Back at '.$spec['meet'][0], 'note' => 'The time depends on traffic and the weather.'];
            }
            $days[$number] = ['title' => $day['title'], 'description' => $day['description'], 'stops' => $stops];
        }

        return $days;
    }

    /** "d:slug", "r:slug" or "a:slug": a place travellers can open, or null. */
    private function place(?string $ref): Destination|Restaurant|Accommodation|null
    {
        if ($ref === null) {
            return null;
        }
        [$kind, $slug] = explode(':', $ref, 2);
        $class = ['d' => Destination::class, 'r' => Restaurant::class, 'a' => Accommodation::class][$kind];

        return $class::publiclyVisible()->with('region')->where('slug', $slug)->first();
    }
}
