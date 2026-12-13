<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

/**
 * Applies database/data/listing-location-corrections-2026-12-13.json: sample places that stood in the sea, in another town or far
 * from the shore, and fictional stays priced below their own label. A listing is changed only while it still has the values the
 * file expects, so a database without these records (a fresh checkout, the tests) is left as it is. down() puts the old values back.
 */
return new class extends Migration
{
    private const FILE = 'database/data/listing-location-corrections-2026-12-13.json';

    public function up(): void
    {
        if (Artisan::call('listings:correct-locations', ['--file' => self::FILE, '--apply' => true]) !== 0) {
            throw new RuntimeException('Listing corrections were not applied: '.Artisan::output());
        }
    }

    public function down(): void
    {
        if (Artisan::call('listings:correct-locations', ['--file' => self::FILE, '--undo' => true, '--apply' => true]) !== 0) {
            throw new RuntimeException('Listing corrections were not undone: '.Artisan::output());
        }
    }
};
