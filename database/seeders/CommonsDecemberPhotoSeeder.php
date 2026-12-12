<?php

namespace Database\Seeders;

/**
 * Imports the 2026-12 Wikimedia Commons batch (database/data/listing-photos/commons-2026-12): open-licence pictures for
 * destinations added on 12 December 2026. Works like DriveBatchPhotoSeeder: exact name only (never a " [SAMPLE]"
 * variant, so a real picture is not attached to a placeholder record), one match required, safe to run repeatedly.
 */
class CommonsDecemberPhotoSeeder extends DriveBatchPhotoSeeder
{
    protected function defaultDirectory(): string
    {
        return database_path('data/listing-photos/commons-2026-12');
    }

    protected function storageDirectory(): string
    {
        return 'listings/commons-2026-12';
    }
}
