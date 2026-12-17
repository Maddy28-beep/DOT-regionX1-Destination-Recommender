<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

/** Moves the three partner-managed listings the previous correction left alone (approved by the project team). down() puts them back. */
return new class extends Migration
{
    private const OPTIONS = ['--file' => 'database/data/listing-location-corrections-partner-managed-2026-12-17.json', '--include-managed' => true, '--apply' => true];

    public function up(): void
    {
        Artisan::call('listings:correct-locations', self::OPTIONS);
    }

    public function down(): void
    {
        Artisan::call('listings:correct-locations', self::OPTIONS + ['--undo' => true]);
    }
};
