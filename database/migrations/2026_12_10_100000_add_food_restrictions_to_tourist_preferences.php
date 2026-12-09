<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Food restrictions a traveller declares in the trip planner: the ticked options (halal, vegan, vegetarian, or none)
     * and an optional line of their own words (an allergy, "no pork", ...). Like the accessibility notes they are only
     * ever attached to that one anonymous plan and are cleared with it (see AnonymousDataPurger).
     */
    public function up(): void
    {
        Schema::table('tourist_preferences', function (Blueprint $table) {
            $table->json('food_restrictions')->nullable()->after('food_cuisine');
            $table->string('food_restrictions_note', 200)->nullable()->after('food_restrictions');
            // The restrictions as the traveller confirmed them after seeing how their words were read (see FoodRestrictions::interpret).
            $table->json('food_restrictions_confirmed')->nullable()->after('food_restrictions_note');
        });

        // Unverified restaurants listed beside a meal that no restaurant could fully meet (warning shown with them).
        Schema::table('itinerary_items', function (Blueprint $table) {
            $table->json('diet_alternatives')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tourist_preferences', function (Blueprint $table) {
            $table->dropColumn(['food_restrictions', 'food_restrictions_note', 'food_restrictions_confirmed']);
        });

        Schema::table('itinerary_items', function (Blueprint $table) {
            $table->dropColumn('diet_alternatives');
        });
    }
};
