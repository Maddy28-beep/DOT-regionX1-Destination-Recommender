<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The kind of food a traveller would like at mealtimes (a cuisine chip such as "Filipino" or "Seafood").
 *
 * Optional, and nullable on purpose: every preference saved before this has no answer, and no answer is planned
 * exactly as it always was -- the nearest open restaurant. It only breaks a tie between restaurants that are about
 * as close; it never lengthens the trip to reach a cuisine.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tourist_preferences', function (Blueprint $table) {
            $table->string('food_cuisine', 40)->nullable()->after('resort_setting');
        });
    }

    public function down(): void
    {
        Schema::table('tourist_preferences', function (Blueprint $table) {
            $table->dropColumn('food_cuisine');
        });
    }
};
