<?php

namespace App\Support;

use App\Models\Accommodation;
use Illuminate\Support\Collection;

/**
 * The traveller's spending style as the price band of where they sleep.
 *
 * The plan form asks for Budget-Friendly, Mid-range or Premium. Each is a band of nightly rates, the same bands
 * StayPricing::tier() and the stay search already use:
 *   Budget-Friendly  under ₱2,500 a night
 *   Mid-range        ₱2,500 to under ₱7,000 a night
 *   Premium          ₱7,000 a night and up
 *
 * A band is what the traveller asked for, not only a ceiling: a Premium traveller is given a Premium stay, not the
 * nearest cheap inn. A stay belongs to a band when, by its nightly range (StayPricing::nightly(): recorded, published
 * or estimated), its lowest rate is under the band's ceiling (so it is never dearer than allowed) and the middle of
 * its range is at or above the band's floor (the same middle StayPricing::tier() labels a stay by).
 *
 * When no stay of the band is available, the planner still offers somewhere to sleep and the plan says so
 * (ItineraryGenerationService::stayNotices):
 *   - first the next band down (Premium -> Mid-range -> Budget-Friendly): cheaper than asked, never dearer;
 *   - only when nothing is within the ceiling at all, the lowest-priced stays.
 */
final class StayBudget
{
    /** Pesos per night, exclusive: a stay at exactly the ceiling belongs to the next band, as in StayPricing::tier(). */
    public const CEILINGS = ['Budget-Friendly' => 2500.0, 'Mid-range' => 7000.0];

    /** Pesos per night, inclusive: the lowest rate of each band. */
    public const FLOORS = ['Mid-range' => 2500.0, 'Premium' => 7000.0];

    /** The bands from the dearest down, the order the planner falls back through. */
    public const BANDS = ['Premium', 'Mid-range', 'Budget-Friendly'];

    /** When nothing is within the ceiling, stays priced up to this multiple of the cheapest one still count as "the cheapest". */
    private const CHEAPEST_BAND = 1.15;

    /** The nightly ceiling of a spending style, or null when it has none (Premium, or an unknown answer). */
    public static function ceiling(?string $budget): ?float
    {
        return self::CEILINGS[$budget ?? ''] ?? null;
    }

    /** The nightly floor of a spending style, or null when it has none (Budget-Friendly, or an unknown answer). */
    public static function floor(?string $budget): ?float
    {
        return self::FLOORS[$budget ?? ''] ?? null;
    }

    /** The band in words, for the plan's notices: "under ₱2,500", "₱2,500 to ₱7,000", "₱7,000 and up". */
    public static function bandLabel(?string $budget): ?string
    {
        $floor = self::floor($budget);
        $ceiling = self::ceiling($budget);

        return match (true) {
            $floor === null && $ceiling !== null => 'under ₱'.number_format($ceiling),
            $floor !== null && $ceiling !== null => '₱'.number_format($floor).' to ₱'.number_format($ceiling),
            $floor !== null => '₱'.number_format($floor).' and up',
            default => null,
        };
    }

    /** The lowest nightly rate a guest could pay at this stay. */
    public static function lowestNightly(Accommodation $stay): float
    {
        return (float) StayPricing::nightly($stay)['min'];
    }

    /** The middle of the stay's nightly range, as StayPricing::tier() uses to label it. */
    public static function typicalNightly(Accommodation $stay): float
    {
        $range = StayPricing::nightly($stay);

        return ((float) $range['min'] + (float) $range['max']) / 2;
    }

    /** Under the ceiling (or no ceiling): never dearer than the traveller allowed. */
    public static function fits(Accommodation $stay, ?float $ceiling): bool
    {
        return $ceiling === null || self::lowestNightly($stay) < $ceiling;
    }

    /** In the band the traveller asked for: under its ceiling, and typically at or above its floor. An unknown answer has no band, so every stay is in it. */
    public static function inBand(Accommodation $stay, ?string $budget): bool
    {
        if (! in_array($budget, self::BANDS, true)) {
            return true;
        }
        $floor = self::floor($budget);

        return self::fits($stay, self::ceiling($budget)) && ($floor === null || self::typicalNightly($stay) >= $floor);
    }

    /**
     * Keeps the stays of the traveller's band, in their order. When none is, the next band down; when nothing is within
     * the ceiling at all, the cheapest stays. Never an empty list for a non-empty one, and says which case it was.
     *
     * @param  Collection<int, Accommodation>  $stays
     * @return array{stays: Collection<int, Accommodation>, over_budget: bool, below_band: bool}
     */
    public static function apply(Collection $stays, ?string $budget): array
    {
        if (! in_array($budget, self::BANDS, true) || $stays->isEmpty()) {
            return ['stays' => $stays, 'over_budget' => false, 'below_band' => false];
        }

        foreach (array_slice(self::BANDS, array_search($budget, self::BANDS, true)) as $band) {
            $kept = $stays->filter(fn (Accommodation $s) => self::inBand($s, $band))->values();
            if ($kept->isNotEmpty()) {
                return ['stays' => $kept, 'over_budget' => false, 'below_band' => $band !== $budget];
            }
        }

        // Nothing is within the ceiling (only possible below Premium): the lowest-priced stays.
        $cheapest = $stays->min(fn (Accommodation $s) => self::lowestNightly($s));

        return [
            'stays' => $stays->filter(fn (Accommodation $s) => self::lowestNightly($s) <= $cheapest * self::CHEAPEST_BAND)->values(),
            'over_budget' => true,
            'below_band' => false,
        ];
    }
}
