<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

/** Completes the five sample tour packages and adds ten more (App\Console\Commands\FillTourPackages); down() takes both back. */
return new class extends Migration
{
    public function up(): void
    {
        Artisan::call('packages:fill-tours', ['--apply' => true]);
    }

    public function down(): void
    {
        Artisan::call('packages:fill-tours', ['--undo' => true, '--apply' => true]);
    }
};
