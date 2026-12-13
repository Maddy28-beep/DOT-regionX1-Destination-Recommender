<?php

namespace App\Support;

use Illuminate\Support\Str;

/** A web address for a listing: unique, and never longer than its column (names may be 150 characters, slugs 120). */
final class ListingSlug
{
    public const MAX = 120;

    /** @param  class-string<\Illuminate\Database\Eloquent\Model>  $model */
    public static function for(string $model, string $name, string $fallback = 'listing'): string
    {
        $base = rtrim(Str::limit(Str::slug($name), self::MAX - 8, ''), '-') ?: $fallback;
        $slug = $base;

        for ($n = 2; $model::query()->where('slug', $slug)->exists(); $n++) {
            $slug = $base.'-'.$n;
        }

        return $slug;
    }
}
