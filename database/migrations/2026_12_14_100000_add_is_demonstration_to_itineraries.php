<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Marks the itineraries planned while demonstration mode was on. They may hold demonstration places and dietary data, so outside
 * demonstration mode they are hidden like the demonstration records (never deleted) and left out of the establishment insights.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('itineraries', function (Blueprint $table) {
            $table->boolean('is_demonstration')->default(false)->index();
        });

        // Plans made in demonstration mode before this marker existed: any that ranked or scheduled a demonstration place or restaurant,
        // or carries a demonstration dietary note. Marking only hides them outside demonstration mode; nothing is deleted.
        $demoDestinations = DB::table('destinations')->where('is_demonstration', true)->select('id');
        $demoRestaurants = DB::table('restaurants')->where('is_demonstration', true)->select('id');
        $ids = DB::table('itinerary_items')->whereIn('destination_id', $demoDestinations)
            ->orWhereIn('restaurant_id', $demoRestaurants)
            ->orWhere('note', 'like', '%Demonstration data%')
            ->select('itinerary_id')
            ->union(DB::table('itinerary_matches')->whereIn('destination_id', $demoDestinations)->select('itinerary_id'));
        DB::table('itineraries')->whereIn('id', DB::query()->fromSub($ids, 'demo_plans')->select('itinerary_id'))->update(['is_demonstration' => true]);
    }

    public function down(): void
    {
        Schema::table('itineraries', function (Blueprint $table) {
            $table->dropIndex(['is_demonstration']);
            $table->dropColumn('is_demonstration');
        });
    }
};
