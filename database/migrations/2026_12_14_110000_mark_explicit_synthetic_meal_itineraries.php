<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // The old renderer explicitly used "(synthetic data)" on simulated dietary claims. This is direct
        // provenance, not a guess based on the venue, date or traveller. Ambiguous histories stay unchanged.
        $ids = DB::table('itinerary_items')->where('kind', 'meal')->where('note', 'like', '%(synthetic data)%')->select('itinerary_id');
        DB::table('itineraries')->whereIn('id', $ids)->update(['is_demonstration' => true]);
    }

    public function down(): void
    {
        // Provenance cannot safely be erased: the same plan may also have a demonstration venue.
    }
};
