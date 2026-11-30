<?php

return [
    'runner' => env('HORIZON_RUNNER'),
    'path' => env('PROPANE_TEST_HORIZON_PATH', 'horizon'),
    'domain' => env('PROPANE_TEST_HORIZON_DOMAIN'),
    'defaults' => [
        'supervisor-1' => [
            'connection' => env('QUEUE_CONNECTION', 'roadrunner'),
            'queue' => ['default', 'mail'],
            'maxProcesses' => 1,
            'maxJobs' => 1,
            'tries' => 2,
        ],
    ],
    'environments' => [
        'testing' => [
            'supervisor-1' => [
                'maxProcesses' => in_array(
                    'workerman',
                    [
                        env('HORIZON_RUNNER'),
                        env('PROPANE_TEST_DATABASE_RUNNER')
                    ],
                    true
                )
                    ? 1 : 2
            ],
        ],
    ],
];
