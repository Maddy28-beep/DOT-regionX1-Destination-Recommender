<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

/** Gives the five sample tour operators the price tier most of their packages have. Only an empty tier is filled. */
return new class extends Migration
{
    private const FILE = 'database/data/demo-operator-tiers-2026-12-14.json';

    public function up(): void
    {
        Artisan::call('listings:fill-demo-gaps', ['--file' => self::FILE, '--apply' => true]);
    }

    public function down(): void
    {
        Artisan::call('listings:fill-demo-gaps', ['--file' => self::FILE, '--undo' => true, '--apply' => true]);
    }
};
