<?php

// Server-assigned platform user ID to clinic ID, e.g. {"42":7}. No implicit owner override.
return [
    'clinics' => json_decode((string) env('TUTORIAL_PROGRESS_CLINICS', '{}'), true) ?: [],
];
