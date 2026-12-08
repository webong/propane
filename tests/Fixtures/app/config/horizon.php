<?php

return [
    'path' => env('PROPANE_TEST_HORIZON_PATH', 'horizon'),
    'domain' => env('PROPANE_TEST_HORIZON_DOMAIN'),
    'defaults' => [
        'supervisor-1' => [
            'connection' => env('PROPANE_TEST_HORIZON_CONNECTION', env('QUEUE_CONNECTION', 'roadrunner')),
            'queue' => ['default', 'mail'],
            'maxProcesses' => 1,
            'maxJobs' => env('PROPANE_TEST_HORIZON_MAX_JOBS', 1),
            'tries' => 2,
        ],
    ],
    'environments' => [
        'testing' => [
            'supervisor-1' => [
                'maxProcesses' => in_array(
                    'workerman',
                    [
                        env('PROPANE_TEST_REDIS_RUNNER'),
                        env('PROPANE_TEST_DATABASE_RUNNER'),
                    ],
                    true
                )
                    ? 1 : 2,
            ],
        ],
    ],
];
