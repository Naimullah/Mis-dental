<?php

return [
    'fingerprint_key' => env('NOTIFICATION_DELIVERY_HMAC_KEY'),
    'simulate' => env('NOTIFICATION_DELIVERY_SIMULATOR', false),
];
