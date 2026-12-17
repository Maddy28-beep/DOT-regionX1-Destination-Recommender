<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

/**
 * Moves the listings whose pin was not at the place or in the town of their address (listings:correct-locations), and adds sample
 * places to stay and to eat in towns that had few or none (demo:town-stays, demo:hotel-dining --towns). down() reverses all three.
 */
return new class extends Migration
{
    private const PINS = 'database/data/listing-location-corrections-2026-12-17.json';

    public function up(): void
    {
        Artisan::call('listings:correct-locations', ['--file' => self::PINS, '--apply' => true]);
        Artisan::call('demo:town-stays', ['--apply' => true]);
        Artisan::call('demo:hotel-dining', ['--towns' => true, '--apply' => true]);
    }

    public function down(): void
    {
        Artisan::call('demo:hotel-dining', ['--towns' => true, '--undo' => true, '--apply' => true]);
        Artisan::call('demo:town-stays', ['--undo' => true, '--apply' => true]);
        Artisan::call('listings:correct-locations', ['--file' => self::PINS, '--undo' => true, '--apply' => true]);
    }
};
