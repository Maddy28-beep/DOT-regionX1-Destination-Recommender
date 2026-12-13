<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a traveller needs before choosing a tour package: the timed stops of each day, what the price leaves out, what to
 * bring, and the group size. Additive: a package without any of it reads exactly as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->json('not_included')->nullable();
            $table->json('what_to_bring')->nullable();
            $table->unsignedSmallInteger('group_min')->nullable();
            $table->unsignedSmallInteger('group_max')->nullable();
        });

        Schema::create('package_itinerary_stops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('package_itinerary_day_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('sort_order')->default(0);
            // The same kinds an itinerary row has: baseline, activity, meal, overnight, departure.
            $table->string('kind', 20)->default('activity');
            $table->time('starts_at');
            $table->time('ends_at')->nullable();
            $table->string('title', 150);
            $table->string('note', 300)->nullable();
            $table->foreignId('destination_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('restaurant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('accommodation_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('package_itinerary_stops');
        Schema::table('packages', fn (Blueprint $table) => $table->dropColumn(['not_included', 'what_to_bring', 'group_min', 'group_max']));
    }
};
