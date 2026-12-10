<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Demonstration destinations (the Region XI demonstration expansion, docs/REGION11_DEMO_EXPANSION.md) exist only in demonstration
 * mode, exactly as demonstration restaurants already do: outside it the Destination model's global scope hides them from every query.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('destinations', function (Blueprint $table) {
            $table->boolean('is_demonstration')->default(false)->after('is_accredited');
            $table->index('is_demonstration');
        });
    }

    public function down(): void
    {
        Schema::table('destinations', function (Blueprint $table) {
            $table->dropIndex(['is_demonstration']);
            $table->dropColumn('is_demonstration');
        });
    }
};
