<?php

return [
    // Public, best-effort OSM tiles. Keep configurable for provider/schema changes.
    // https://operations.osmfoundation.org/policies/vector/
    'itinerary_vector_tilejson' => env('ITINERARY_VECTOR_TILEJSON', 'https://vector.openstreetmap.org/shortbread_v1/tilejson.json'),
];
