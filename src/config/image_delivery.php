<?php

$toBool = static function ($value, bool $default): bool {
    return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $default;
};

return [
    /*
    |--------------------------------------------------------------------------
    | Direct image delivery
    |--------------------------------------------------------------------------
    |
    | Published views are an optional, disposable data plane. The database and
    | the configured storage strategy remain the source of truth. When the
    | direct path is unavailable, Controller::output() still serves the image.
    |
    */
    'enabled' => $toBool(env('IMAGE_DIRECT_DELIVERY', true), true),

    // Only enable when a trusted reverse proxy consumes X-Accel-Redirect.
    'accel' => $toBool(env('IMAGE_ACCEL_REDIRECT', false), false),

    'root' => storage_path('app/image-delivery'),
    'public_root' => storage_path('app/public-images'),

    // Bounds copies created for remote/cross-filesystem sources. Local
    // hardlinks consume no additional data blocks and are not counted.
    'cache_limit_bytes' => max(0, (int) env('IMAGE_CACHE_LIMIT_MB', 256)) * 1024 * 1024,
];
