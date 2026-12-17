<?php

return [

    // Plan with road kilometres from database/data/road-distances.bin. Off: the straight line times 1.3.
    'road_distances' => (bool) env('ROAD_DISTANCES', true),

];
