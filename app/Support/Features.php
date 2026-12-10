<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Runtime feature switches. A row in `feature_flags` wins; without one the value in config/features.php is used.
 * A missing table or any database error reads as "use the config default", so a half-migrated server never breaks a page.
 */
final class Features
{
    public const TRIP_LOCATION_V2 = 'trip_location_v2';

    public const ASSOCIATION_RULES_TABLE = 'association_rules_table';

    /** Demonstration mode for every visitor (see config/features.php). Read on every web request by FoodDemoSession. */
    public const GLOBAL_DEMO_MODE = 'global_demo_mode';

    public static function on(string $name): bool
    {
        try {
            if (Schema::hasTable('feature_flags')) {
                $row = DB::table('feature_flags')->where('name', $name)->first();
                if ($row !== null) {
                    return (bool) $row->enabled;
                }
            }
        } catch (Throwable) {
            // fall through to the default
        }

        return (bool) config('features.'.$name, false);
    }

    /** The stored value of a switch, or null when no row exists or it cannot be read. */
    public static function stored(string $name): ?bool
    {
        try {
            if (Schema::hasTable('feature_flags')) {
                $value = DB::table('feature_flags')->where('name', $name)->value('enabled');

                return $value === null ? null : (bool) $value;
            }
        } catch (Throwable) {
            // unreadable: the caller falls back to its default
        }

        return null;
    }

    /** Writes a switch to the database (it outlives restarts and deploys, and every server process reads it on the next request). */
    public static function set(string $name, bool $enabled): void
    {
        DB::table('feature_flags')->updateOrInsert(['name' => $name], ['enabled' => $enabled, 'updated_at' => now()]);
    }

    /** When a switch was last written, or null when it still follows its config default. */
    public static function changedAt(string $name): ?string
    {
        try {
            return DB::table('feature_flags')->where('name', $name)->value('updated_at');
        } catch (Throwable) {
            return null;
        }
    }

    public static function tripLocation(): bool
    {
        return self::on(self::TRIP_LOCATION_V2);
    }

    /** Names that exist, so a typo in the artisan command cannot create a flag nothing reads. */
    public static function known(): array
    {
        return array_keys((array) config('features', []));
    }
}
