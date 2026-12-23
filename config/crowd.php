<?php

declare(strict_types=1);

return [
    'enabled' => (bool) env('CROWD_ENABLED', true),
    'url' => env('CROWD_URL'),
    'token' => env('CROWD_TOKEN'),
    'middleware_groups' => array_values(array_filter(array_map('trim', explode(',', (string) env('CROWD_MIDDLEWARE_GROUPS', ''))))),
    'reporting_mode' => env('CROWD_REPORTING_MODE', 'snapshots'),
    'active_window' => (int) env('CROWD_ACTIVE_WINDOW', 300),
    'auto_schedule' => (bool) env('CROWD_AUTO_SCHEDULE', true),
    'reporting_interval' => (int) env('CROWD_REPORTING_INTERVAL', 60),
    'cache_store' => env('CROWD_CACHE_STORE'),
    'queue_connection' => env('CROWD_QUEUE_CONNECTION'),
    'queue' => env('CROWD_QUEUE', 'default'),
    'connect_timeout' => (int) env('CROWD_CONNECT_TIMEOUT', 2),
    'timeout' => (int) env('CROWD_TIMEOUT', 5),
    'max_report_age' => (int) env('CROWD_MAX_REPORT_AGE', 300),
    'retry_attempts' => 4,
    'retry_backoff' => [5, 10, 20],
    'guards' => [null],
    'excluded_routes' => [],
    'identifier_resolver' => null,
    'metadata_resolver' => null,
];
