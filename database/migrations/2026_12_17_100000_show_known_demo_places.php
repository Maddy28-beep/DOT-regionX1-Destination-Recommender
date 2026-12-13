<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

/** Shows four well-known places for the thesis demonstration (App\Console\Commands\ShowKnownDemoPlaces); down() hides them again. */
return new class extends Migration
{
    public function up(): void
    {
        Artisan::call('destinations:show-known-places', ['--apply' => true]);
    }

    public function down(): void
    {
        Artisan::call('destinations:show-known-places', ['--undo' => true, '--apply' => true]);
    }
};
