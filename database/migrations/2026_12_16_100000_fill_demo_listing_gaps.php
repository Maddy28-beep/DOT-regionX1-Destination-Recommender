<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

/**
 * Stand-in details for the thesis demonstration (App\Console\Commands\FillDemoListingGaps): only fields that are empty are filled, so a
 * database without these records is left as it is. down() empties them again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Artisan::call('listings:fill-demo-gaps', ['--apply' => true]) !== 0) {
            throw new RuntimeException('Missing details were not filled: '.Artisan::output());
        }
    }

    public function down(): void
    {
        if (Artisan::call('listings:fill-demo-gaps', ['--undo' => true, '--apply' => true]) !== 0) {
            throw new RuntimeException('Filled details were not removed: '.Artisan::output());
        }
    }
};
