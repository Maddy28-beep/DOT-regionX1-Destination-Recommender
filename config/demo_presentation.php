<?php

return [
    // Hide the "sample data" / "simulated" / "not yet verified" wording while Global Demonstration Mode is on (see App\Support\DemoPresentation).
    'hide_labels' => (bool) env('HIDE_SAMPLE_LABELS', true),
];
