<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PackageItineraryDay extends Model
{
    public $timestamps = false;

    protected $fillable = ['package_id', 'day_number', 'title', 'description'];

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    public function stops(): HasMany
    {
        return $this->hasMany(PackageItineraryStop::class)->orderBy('sort_order');
    }
}
