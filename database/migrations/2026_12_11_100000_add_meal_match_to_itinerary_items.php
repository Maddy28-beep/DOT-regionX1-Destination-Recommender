<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How a restaurant chosen for a meal scored (the restaurant recommendation score), which threshold it met, and what it does not match, so
     * a plan can tell the traveller when a meal is only the closest available option. Null on every meal made before, and on meals with no
     * dietary restriction to apply it to. Additive.
     */
    public function up(): void
    {
        Schema::table('itinerary_items', function (Blueprint $table) {
            $table->json('meal_match')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('itinerary_items', function (Blueprint $table) {
            $table->dropColumn('meal_match');
        });
    }
};
