<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One timed stop of a package's day. The place is only linked while travellers can open its page; without it the title still says what happens. */
class PackageItineraryStop extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'package_itinerary_day_id', 'sort_order', 'kind', 'starts_at', 'ends_at', 'title', 'note',
        'destination_id', 'restaurant_id', 'accommodation_id',
    ];

    public function day(): BelongsTo
    {
        return $this->belongsTo(PackageItineraryDay::class, 'package_itinerary_day_id');
    }

    public function destination(): BelongsTo
    {
        return $this->belongsTo(Destination::class)->publiclyVisible();
    }

    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class)->publiclyVisible();
    }

    public function accommodation(): BelongsTo
    {
        return $this->belongsTo(Accommodation::class)->publiclyVisible();
    }

    public function place(): Destination|Restaurant|Accommodation|null
    {
        return $this->destination ?? $this->restaurant ?? $this->accommodation;
    }

    public function placeUrl(): ?string
    {
        return match (true) {
            $this->destination !== null => route('destinations.show', $this->destination),
            $this->restaurant !== null => route('restaurants.show', $this->restaurant),
            $this->accommodation !== null => route('accommodations.show', $this->accommodation),
            default => null,
        };
    }
}
