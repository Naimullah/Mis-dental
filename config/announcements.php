<?php

// Server assignments keyed by platform user ID. No implicit clinic-wide grant.
return [
    'administrators' => json_decode((string) env('ANNOUNCEMENT_ADMIN_SCOPES', '{}'), true) ?: [],
];
