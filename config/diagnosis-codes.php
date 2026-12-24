<?php

// DEMO ONLY: with DEMO_DIAGNOSIS_CODES_REVIEWED=true in a local or testing environment, the three seeded candidate codes
// count as reviewed so the diagnoses screen can be tried. It stands in for clinical review and is off by default.
$demoReviewed = in_array(env('APP_ENV'), ['local', 'testing'], true)
    && filter_var(env('DEMO_DIAGNOSIS_CODES_REVIEWED', false), FILTER_VALIDATE_BOOLEAN);

return [
    // Add exact code => English name pairs only after documented clinical review. A code can be active only when its
    // pair is listed here; the seeded candidates (DENTAL_CARIES, PULPITIS, GINGIVITIS) stay inactive until then.
    'reviewed_labels' => $demoReviewed
        ? ['DENTAL_CARIES' => 'Dental caries', 'PULPITIS' => 'Pulpitis', 'GINGIVITIS' => 'Gingivitis']
        : [],
];
