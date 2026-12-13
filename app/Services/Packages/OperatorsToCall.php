<?php

namespace App\Services\Packages;

use App\Models\TourOperator;
use App\Support\SampleData;
use Illuminate\Support\Collection;

/**
 * Real tour companies a traveller can phone about a trip like a given package.
 *
 * This is a contact list, not a recommendation: it never touches what is in a plan or how places are ranked. It lives outside the
 * recommendation code on purpose, because that code must not look at whether a record is sample data, and this list has to:
 * a sample operator has nobody to answer the phone.
 */
class OperatorsToCall
{
    public const LIMIT = 3;

    /** Boats, vehicle hire and event organizers are accredited too, but a traveller cannot ask them for a tour. */
    private const NOT_TOURS = ['Island Cruises', 'Tourist Transport', 'MICE Organizer'];

    public function __construct(private readonly SampleData $sampleData) {}

    /**
     * Those of the trip's own province first, as they know it, then the nearest to its meeting point.
     *
     * @return Collection<int, array{operator: TourOperator, km: float}>
     */
    public function near(float $lat, float $lng, ?int $regionId, ?int $exceptId = null): Collection
    {
        return TourOperator::publiclyVisible()->where('is_accredited', true)->with('region')
            ->whereNotNull('latitude')->whereNotNull('longitude')->whereNotNull('contact_number')->where('contact_number', '!=', '')
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))->get()
            ->filter(fn (TourOperator $o) => ! in_array($o->specialization, self::NOT_TOURS, true) && $this->sampleData->status($o) === SampleData::OFFICIAL)
            ->map(fn (TourOperator $o) => ['operator' => $o, 'km' => round($this->km($lat, $lng, (float) $o->latitude, (float) $o->longitude), 1)])
            ->sortBy([
                fn ($a, $b) => ($b['operator']->region_id === $regionId) <=> ($a['operator']->region_id === $regionId),
                fn ($a, $b) => $a['km'] <=> $b['km'],
            ])
            ->take(self::LIMIT)->values();
    }

    private function km(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lng2 - $lng1) / 2) ** 2;

        return 6371 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
