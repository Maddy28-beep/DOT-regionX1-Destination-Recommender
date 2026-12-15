<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

/** Adds the sample restaurants near hotels with none in reach (App\Console\Commands\DemoHotelDining); down() removes them again. */
return new class extends Migration
{
    public function up(): void
    {
        Artisan::call('demo:hotel-dining', ['--apply' => true]);
    }

    public function down(): void
    {
        Artisan::call('demo:hotel-dining', ['--undo' => true, '--apply' => true]);
    }
};
