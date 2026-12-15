<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

/** Adds the real restaurants outside Davao City (App\Console\Commands\ImportRestaurantsOutsideDavao); down() archives them again. */
return new class extends Migration
{
    public function up(): void
    {
        Artisan::call('restaurants:import-outside-davao', ['--apply' => true]);
    }

    public function down(): void
    {
        Artisan::call('restaurants:import-outside-davao', ['--undo' => true, '--apply' => true]);
    }
};
