<?php

return [
    'enabled' => env('AGORA_RECORDING_ENABLED', false),
    'driver' => env('AGORA_RECORDING_DRIVER', 'mock'),
    'live_enabled' => env('AGORA_RECORDING_LIVE_ENABLED', false),
    'drain_only' => env('AGORA_RECORDING_DRAIN_ONLY', false),
    'customer_id' => env('AGORA_CUSTOMER_ID'),
    'customer_secret' => env('AGORA_CUSTOMER_SECRET'),
    'uid' => env('AGORA_RECORDING_UID', '4294967294'),
    'storage_region' => env('AGORA_RECORDING_STORAGE_REGION'),
    's3_lifecycle_cleanup' => env('AGORA_RECORDING_S3_LIFECYCLE_CLEANUP', false),
    'queue' => env('AGORA_RECORDING_QUEUE', 'recordings'),
];
