<?php

return [
    'batch_limit' => (int) env('MANUAL_STOCK_BATCH_LIMIT', 8),
    'batch_seconds' => (int) env('MANUAL_STOCK_BATCH_SECONDS', 40),
    'stale_seconds' => (int) env('MANUAL_STOCK_STALE_SECONDS', 240),
    'lock_seconds' => (int) env('MANUAL_STOCK_LOCK_SECONDS', 210),
    'throttle_jitter_seconds' => (int) env('MANUAL_STOCK_THROTTLE_JITTER_SECONDS', 2),
];
