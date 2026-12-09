<?php

return [
    'default' => env('QUEUE_CONNECTION', 'roadrunner'),
    'connections' => [
        'roadrunner' => [
            'driver' => env('PROPANE_TEST_RR_DRIVER', 'memory'),
            'runner' => 'roadrunner',
            'queue' => 'default',
            'binary' => env('PROPANE_TEST_RR_BINARY'),
            'broker' => array_filter(['addr' => env('PROPANE_TEST_RR_BROKER_ADDR')]),
            'endure' => ['grace_period' => env('PROPANE_TEST_RR_GRACE_PERIOD', '4s')],
            'lifecycle' => env('PROPANE_TEST_RR_LIFECYCLE'),
            'rpc' => env('PROPANE_TEST_RR_JOBS_RPC'),
            'pipelines' => [
                'publish-only' => ['driver' => 'memory'],
            ],
        ],
        'redis' => [
            'driver' => 'redis',
            'runner' => env('PROPANE_TEST_REDIS_RUNNER'),
            'event_loop' => env('PROPANE_TEST_WORKERMAN_QUEUE_EVENT_LOOP'),
            'concurrency' => env('PROPANE_TEST_WORKERMAN_QUEUE_CONCURRENCY'),
            'connection' => 'default',
            'queue' => 'default',
            'block_for' => 0,
        ],
        'database' => [
            'driver' => 'database',
            'runner' => env('PROPANE_TEST_DATABASE_RUNNER'),
            'event_loop' => env('PROPANE_TEST_WORKERMAN_QUEUE_EVENT_LOOP'),
            'concurrency' => env('PROPANE_TEST_WORKERMAN_QUEUE_CONCURRENCY'),
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 90,
        ],
    ],
    'failed' => [
        'driver' => env('PROPANE_TEST_FAILED_JOBS', 'null'),
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'failed_jobs',
    ],
];
