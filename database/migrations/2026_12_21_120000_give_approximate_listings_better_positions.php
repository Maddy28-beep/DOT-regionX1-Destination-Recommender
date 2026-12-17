<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

/** Second pass over the pins that sat at the centre of a barangay or town, or on top of another listing. down() puts them back. */
return new class extends Migration
{
    private const OPTIONS = ['--file' => 'database/data/listing-location-corrections-second-pass-2026-12-17.json', '--apply' => true];

    public function up(): void
    {
        Artisan::call('listings:correct-locations', self::OPTIONS);
    }

    public function down(): void
    {
        Artisan::call('listings:correct-locations', self::OPTIONS + ['--undo' => true]);
    }
};
