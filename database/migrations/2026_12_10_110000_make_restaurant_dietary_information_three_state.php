<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Dietary information per restaurant becomes three-state (supported, not supported, unknown) and says where it comes from:
     * a verified record (source and evidence required, as before) or demonstration data (never counted as verified).
     *
     * One row per restaurant and attribute stays the shape, so a new attribute (a new allergen, say) needs no schema change and
     * no change to the recommendation code: real information is entered as verified rows and replaces demonstration rows.
     */
    public function up(): void
    {
        Schema::table('restaurant_food_preferences', function (Blueprint $table) {
            $table->string('support', 20)->default('unknown')->after('status');
            $table->string('data_origin', 20)->default('verified')->after('support');
            $table->index(['data_origin', 'support']);
        });

        // What was recorded before: a confirmed record is "supported" and verified, anything else is "unknown".
        DB::table('restaurant_food_preferences')->where('status', 'confirmed')->update(['support' => 'supported']);

        Schema::table('restaurants', function (Blueprint $table) {
            $table->boolean('is_demonstration')->default(false)->after('is_accredited');
            $table->text('dietary_description')->nullable()->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('restaurants', function (Blueprint $table) {
            $table->dropColumn(['is_demonstration', 'dietary_description']);
        });

        Schema::table('restaurant_food_preferences', function (Blueprint $table) {
            $table->dropIndex(['data_origin', 'support']);
            $table->dropColumn(['support', 'data_origin']);
        });
    }
};
