<?php

namespace App\Support;

use App\Models\Accommodation;
use Illuminate\Support\Collection;

/**
 * The traveller's spending style as a limit on where they sleep.
 *
 * The plan form asks for Budget-Friendly, Mid-range or Premium. Until now that answer only shaped how destinations were
 * ranked (ContentBasedRecommendationService::budgetSimilarity); the stay was chosen by journey time alone, so a
 * Budget-Friendly traveller could be given a stay costing several times what they asked for.
 *
 * A spending style is a ceiling on the nightly rate, the same bands StayPricing::tier() and the stay search already use:
 *   Budget-Friendly  under ₱2,500 a night
 *   Mid-range        under ₱7,000 a night
 *   Premium          no limit
 *
 * A stay fits when the lowest rate a guest could pay (StayPricing::nightly(), recorded, published or estimated) is under the
 * ceiling. When no stay fits, the planner still offers somewhere to sleep: the lowest-priced stays, and the plan says
 * it is over budget (ItineraryGenerationService::stayNotices).
 */
final class StayBudget
{
    /** Pesos per night, exclusive: a stay at exactly the ceiling belongs to the next band, as in StayPricing::tier(). */
    public const CEILINGS = ['Budget-Friendly' => 2500.0, 'Mid-range' => 7000.0];

    /** When nothing fits, stays priced up to this multiple of the cheapest one still count as "the cheapest". */
    private const CHEAPEST_BAND = 1.15;

    /** The nightly ceiling of a spending style, or null when it has none (Premium, or an unknown answer). */
    public static function ceiling(?string $budget): ?float
    {
        return self::CEILINGS[$budget ?? ''] ?? null;
    }

    /** The lowest nightly rate a guest could pay at this stay. */
    public static function lowestNightly(Accommodation $stay): float
    {
        return (float) StayPricing::nightly($stay)['min'];
    }

    public static function fits(Accommodation $stay, ?float $ceiling): bool
    {
        return $ceiling === null || self::lowestNightly($stay) < $ceiling;
    }

    /**
     * Keeps the stays that fit the spending style, in their order. When none does, keeps the cheapest ones instead
     * (never an empty list for a non-empty one), and says so.
     *
     * @param  Collection<int, Accommodation>  $stays
     * @return array{stays: Collection<int, Accommodation>, over_budget: bool}
     */
    public static function apply(Collection $stays, ?string $budget): array
    {
        $ceiling = self::ceiling($budget);
        if ($ceiling === null || $stays->isEmpty()) {
            return ['stays' => $stays, 'over_budget' => false];
        }

        $within = $stays->filter(fn (Accommodation $s) => self::fits($s, $ceiling))->values();
        if ($within->isNotEmpty()) {
            return ['stays' => $within, 'over_budget' => false];
        }

        $cheapest = $stays->min(fn (Accommodation $s) => self::lowestNightly($s));

        return [
            'stays' => $stays->filter(fn (Accommodation $s) => self::lowestNightly($s) <= $cheapest * self::CHEAPEST_BAND)->values(),
            'over_budget' => true,
        ];
    }
}
