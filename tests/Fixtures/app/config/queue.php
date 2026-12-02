<?php

return [
    'default' => env('QUEUE_CONNECTION', 'roadrunner'),
    'connections' => [
        'roadrunner' => [
            'driver' => env('PROPANE_TEST_RR_DRIVER', 'memory'),
            'runner' => env('PROPANE_TEST_RR_DRIVER') === 'roadrunner' ? null : 'roadrunner',
            'queue' => 'default',
            'lifecycle' => env('PROPANE_TEST_RR_LIFECYCLE'),
            'rpc' => env('PROPANE_TEST_RR_JOBS_RPC'),
            'pipelines' => [
                'publish-only' => ['driver' => 'memory'],
            ],
        ],
        'redis' => [
            'driver' => 'redis',
            'runner' => env('PROPANE_TEST_REDIS_RUNNER'),
            'connection' => 'default',
            'queue' => 'default',
            'block_for' => 0,
        ],
        'database' => [
            'driver' => 'database',
            'runner' => env('PROPANE_TEST_DATABASE_RUNNER'),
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
