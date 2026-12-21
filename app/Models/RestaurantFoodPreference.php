<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One dietary attribute of one restaurant: three-state (supported, not supported, unknown) and with its origin.
 *
 * Origins, from most to least trustworthy:
 *   verified      an administrator checked it against a source (source, evidence and check date are required);
 *   declared      the establishment said so itself, through its own listing form and DOT's review. It is not independent;
 *   demonstration made-up sample data for showing the algorithm. It exists only in demonstration mode, and never counts as verified.
 * A restaurant with no row for an attribute is "unknown" for it, which is also how a newly registered establishment starts.
 */
class RestaurantFoodPreference extends Model
{
    /** What the browse filters offer (confirmed, evidenced "supported" records only; see scopeConfirmed). */
    public const OPTIONS = ['halal_certified' => 'Halal-certified', 'vegetarian' => 'Vegetarian options', 'vegan' => 'Vegan options'];

    /** The dietary attributes an establishment can manage. */
    public const DIETS = [
        'halal_certified' => 'Halal',
        'vegan' => 'Vegan',
        'vegetarian' => 'Vegetarian',
        'gluten_free' => 'Gluten-free',
        'dairy_free' => 'Dairy-free',
        'pork_free' => 'Pork-free',
        'beef_free' => 'Beef-free',
    ];

    /** Allergen information: "supported" means the kitchen can accommodate a guest with that allergy, "not supported" that it cannot. */
    public const ALLERGENS = [
        'allergen_peanut' => 'Peanut allergy accommodation',
        'allergen_nuts' => 'Tree nut allergy accommodation',
        'allergen_shellfish' => 'Shellfish allergy accommodation',
        'allergen_fish' => 'Fish allergy accommodation',
        'allergen_milk' => 'Milk allergy accommodation',
        'allergen_egg' => 'Egg allergy accommodation',
        'allergen_soy' => 'Soy allergy accommodation',
        'allergen_sesame' => 'Sesame allergy accommodation',
    ];

    public const SUPPORTED = 'supported';

    public const NOT_SUPPORTED = 'not_supported';

    public const UNKNOWN = 'unknown';

    public const SUPPORT_STATES = [self::SUPPORTED => 'Supported', self::NOT_SUPPORTED => 'Not supported', self::UNKNOWN => 'Unknown'];

    public const VERIFIED = 'verified';

    public const DECLARED = 'declared';

    public const DEMONSTRATION = 'demonstration';

    public const SYNTHETIC = 'synthetic';

    protected $fillable = ['restaurant_id', 'preference', 'status', 'support', 'data_origin', 'source_url', 'source_name', 'evidence', 'checked_on',
        'certifier', 'certificate_reference', 'coverage', 'valid_from', 'expires_on'];

    /**
     * Before three states existed, "confirmed" meant "supported". A confirmed verified record saved without a support value
     * keeps that meaning; an explicit "not_supported" is never touched.
     */
    protected static function booted(): void
    {
        // Made-up dietary answers (demonstration, synthetic) belong to sample restaurants only. On a real business they would be a
        // false claim (a fast-food chain shown as halal-certified), so they are invisible there to the planner, the pages and the chatbot.
        static::addGlobalScope('invented_only_on_samples', function (Builder $query) {
            $table = $query->getModel()->getTable();
            $query->where(fn (Builder $q) => $q->whereNotIn($table.'.data_origin', [self::DEMONSTRATION, self::SYNTHETIC])
                ->orWhereNull($table.'.data_origin')
                ->orWhereIn($table.'.restaurant_id', Restaurant::withoutGlobalScopes()->select('id')
                    ->where(fn ($r) => $r->where('is_demonstration', true)->orWhere('name', 'like', '%'.Restaurant::SAMPLE_MARK.'%'))));
        });
        static::saving(function (self $record) {
            if ($record->status === 'confirmed' && $record->data_origin !== self::DEMONSTRATION && ($record->support ?? self::UNKNOWN) === self::UNKNOWN) {
                $record->support = self::SUPPORTED;
            }
        });
    }

    /** Every attribute the planner understands, with its label. */
    public static function attributes(): array
    {
        return self::DIETS + self::ALLERGENS;
    }

    protected function casts(): array
    {
        return array_fill_keys(['checked_on', 'valid_from', 'expires_on'], 'date');
    }

    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class);
    }

    /**
     * Verified records of the browse filters: supported, evidenced, administrator-checked. A menu claim never becomes a
     * certificate; incomplete or expired evidence, a declaration and demonstration data are all treated as unknown here.
     */
    public function scopeConfirmed(Builder $query): Builder
    {
        return $query->verifiedEvidence()->where('support', self::SUPPORTED)->whereIn('preference', array_keys(self::OPTIONS));
    }

    /** Verified records of any attribute, supported or not supported, whose evidence is complete and current. */
    public function scopeVerifiedRecords(Builder $query): Builder
    {
        return $query->verifiedEvidence()->whereIn('support', [self::SUPPORTED, self::NOT_SUPPORTED])
            ->whereIn('preference', array_keys(self::attributes()));
    }

    /** Evidence rules shared by both: status confirmed, an https source, a check date not in the future, and for a halal "supported" a valid certificate. */
    public function scopeVerifiedEvidence(Builder $query): Builder
    {
        return $query->where('status', 'confirmed')->where('data_origin', self::VERIFIED)
            ->whereNotNull('source_url')->where('source_url', 'like', 'https://%')
            ->whereNotNull('source_name')->where('source_name', '!=', '')
            ->whereNotNull('evidence')->where('evidence', '!=', '')
            ->whereDate('checked_on', '<=', today()->toDateString())
            ->where(function ($q) {
                $q->where('preference', '!=', 'halal_certified')->orWhere('support', '!=', self::SUPPORTED)->orWhere(function ($q) {
                    $q->where('preference', 'halal_certified')
                        ->whereNotNull('certifier')->where('certifier', '!=', '')
                        ->whereNotNull('certificate_reference')->where('certificate_reference', '!=', '')
                        ->whereNotNull('coverage')->where('coverage', '!=', '')
                        ->whereDate('valid_from', '<=', today()->toDateString())
                        ->whereDate('expires_on', '>=', today()->toDateString());
                });
            });
    }
}
