<?php

namespace App\Models;

use App\Models\Concerns\HasArchiving;
use App\Models\Concerns\HasOperatingStatus;
use App\Models\Concerns\HasListingPhotos;
use App\Models\Concerns\PresentsAsPosterCard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Restaurant extends Model
{
    use HasListingPhotos, HasArchiving, HasOperatingStatus, PresentsAsPosterCard;

    const UPDATED_AT = null;

    /**
     * Demonstration restaurants exist only in demonstration mode (config food_restrictions.demo_mode). Outside it they are
     * invisible to every query: the planner, the public pages, search and the chatbot cannot reach them.
     */
    /** In the name of every invented (sample) record. */
    public const SAMPLE_MARK = '[SAMPLE]';

    /** Whether made-up details (dietary answers) may be shown for it: only for sample and demonstration restaurants, never a real business. */
    public function isInvented(): bool
    {
        return (bool) $this->is_demonstration || str_contains((string) $this->name, self::SAMPLE_MARK);
    }

    protected static function booted(): void
    {
        static::addGlobalScope('demonstration', function (\Illuminate\Database\Eloquent\Builder $query) {
            if (! config('food_restrictions.demo_mode')) {
                $query->where($query->getModel()->getTable().'.is_demonstration', false);
            }
        });
    }

    protected $fillable = [
        'slug', 'name', 'location', 'region_id', 'cuisine_type', 'description', 'dietary_description', 'is_demonstration',
        'image_path', 'is_accredited', 'rating', 'review_count', 'price_tier',
        'opening_hours', 'contact_number', 'latitude', 'longitude',
        'website_url', 'facebook_url', 'instagram_url', 'tiktok_url',
    ];

    protected function casts(): array
    {
        return [
            'is_accredited' => 'boolean',
            'rating' => 'decimal:1',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
        ];
    }

    /** The hours on record or, only while demonstration mode is on and none are, the made-up ones of config/simulated_restaurant_hours.php. */
    public function effectiveHours(): ?string
    {
        return $this->hasSimulatedHours() ? (string) config('simulated_restaurant_hours')[$this->slug] : $this->opening_hours;
    }

    /** Slug ending of the sample restaurants placed beside hotels that had none in reach (demo:hotel-dining). */
    public const LAST_RESORT_SUFFIX = '-r11near';

    /** One of those sample restaurants: a meal takes it only when no other restaurant new to the trip fits. */
    public function isLastResort(): bool
    {
        return str_ends_with((string) $this->slug, self::LAST_RESORT_SUFFIX);
    }

    /** Whether effectiveHours() is made up. Whoever shows or uses those hours must say so. */
    public function hasSimulatedHours(): bool
    {
        return blank($this->opening_hours) && (bool) config('food_restrictions.demo_mode')
            && isset(config('simulated_restaurant_hours', [])[(string) $this->slug]);
    }

    public function posterUrl(): string
    {
        return route('restaurants.show', $this);
    }

    public function posterScene(): string
    {
        return $this->posterSceneVariant(['dining', 'dining-cafe']);
    }

    public function posterTags(): array
    {
        return array_values(array_filter([$this->cuisine_type]));
    }

    /**
     * Straight-line distance from the city centre the recommender plans from, in km; null when the place has no
     * map location. Used for the "km from city" line on a dining card, as destinations show theirs.
     */
    public function distanceFromCityCentreKm(): ?float
    {
        if ($this->latitude === null || $this->longitude === null) {
            return null;
        }

        $lat1 = deg2rad(\App\Services\Recommendation\ContentBased\ContentBasedRecommendationService::DEFAULT_ORIGIN_LAT);
        $lat2 = deg2rad((float) $this->latitude);
        $dLat = $lat2 - $lat1;
        $dLng = deg2rad((float) $this->longitude - \App\Services\Recommendation\ContentBased\ContentBasedRecommendationService::DEFAULT_ORIGIN_LNG);

        $a = sin($dLat / 2) ** 2 + cos($lat1) * cos($lat2) * sin($dLng / 2) ** 2;

        return round(6371 * 2 * asin(min(1, sqrt($a))), 1);
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function foodPreferences(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(RestaurantFoodPreference::class);
    }

    public function reviews(): MorphMany
    {
        return $this->morphMany(Review::class, 'listing', 'listing_kind', 'listing_id');
    }

    public function visits(): MorphMany
    {
        return $this->morphMany(TouristVisit::class, 'listing', 'listing_kind', 'listing_id');
    }

    public function accreditationRecords(): MorphMany
    {
        return $this->morphMany(AccreditationRecord::class, 'listing', 'listing_kind', 'listing_id');
    }
}
