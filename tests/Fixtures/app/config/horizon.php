<?php

return [
    'runner' => env('HORIZON_RUNNER'),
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
            'supervisor-1' => ['maxProcesses' => env('HORIZON_RUNNER') === 'workerman' ? 1 : 2],
        ],
    ],
];
