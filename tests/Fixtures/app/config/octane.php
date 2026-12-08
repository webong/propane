<?php

use Webong\Propane\Tests\Fixtures\WorkerTimer;

return [
    'server' => env('OCTANE_SERVER', 'workerman'),
    'host' => '127.0.0.1',
    'port' => (int) env('PROPANE_TEST_HTTP_PORT', 8000),
    'workers' => 2,
    'max_requests' => 30,
    'max_execution_time' => 15,

    'workerman' => [
        'event_loop' => env('PROPANE_TEST_WORKERMAN_EVENT_LOOP'),
        'timers' => env('PROPANE_TEST_WORKERMAN_TIMERS') ? [
            WorkerTimer::class => 0.025,
        ] : [],
    ],

    'frankenphp' => json_decode(env('PROPANE_TEST_FRANKENPHP_CONFIG', '[]'), true, flags: JSON_THROW_ON_ERROR),

    'roadrunner' => [
        'binary' => env('PROPANE_TEST_RR_BINARY'),
        'endure' => ['grace_period' => '4s'],
        'http' => env('PROPANE_TEST_RR_HTTP_RPC') ? [
            'rpc' => env('PROPANE_TEST_RR_HTTP_RPC'),
            'middleware' => [],
            'pool' => ['allocate_timeout' => '5s'],
        ] : null,
    ],
];
