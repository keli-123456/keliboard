<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Queue Connection Name
    |--------------------------------------------------------------------------
    |
    | Laravel's queue API supports an assortment of back-ends via a single
    | API, giving you convenient access to each back-end using the same
    | syntax for every one. Here you may define a default connection.
    |
    */

    'default' => env('QUEUE_CONNECTION', 'sync'),

    /*
    |--------------------------------------------------------------------------
    | Queue Connections
    |--------------------------------------------------------------------------
    |
    | Here you may configure the connection information for each server that
    | is used by your application. A default configuration has been added
    | for each back-end shipped with Laravel. You are free to add more.
    |
    | Drivers: "sync", "database", "beanstalkd", "sqs", "redis", "null"
    |
    */

    'connections' => [

        'sync' => [
            'driver' => 'sync',
        ],

        'database' => [
            'driver' => 'database',
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 90,
        ],

        'beanstalkd' => [
            'driver' => 'beanstalkd',
            'host' => 'localhost',
            'queue' => 'default',
            'retry_after' => 90,
            'block_for' => 0,
        ],

        'sqs' => [
            'driver' => 'sqs',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'prefix' => env('SQS_PREFIX', 'https://sqs.us-east-1.amazonaws.com/your-account-id'),
            'queue' => env('SQS_QUEUE', 'your-queue-name'),
            'region' => env('AWS_V2BOARD_REGION', 'us-east-1'),
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => 'default',
            'queue' => env('REDIS_QUEUE', 'default'),
            'retry_after' => 90,
            'block_for' => null,
        ],

        'redis_ai' => [
            'driver' => 'redis',
            'connection' => 'default',
            'queue' => 'risk_ai',
            'retry_after' => max(240, (int) env('RISK_AI_QUEUE_RETRY_AFTER', 240)),
            'block_for' => null,
            'after_commit' => false,
        ],

        'redis_failover' => [
            'driver' => 'redis',
            'connection' => 'default',
            'queue' => \App\Services\ServerMachine\Cloud\MachineFailoverQueue::NAME,
            'retry_after' => \App\Services\ServerMachine\Cloud\MachineFailoverQueue::RETRY_AFTER,
            'block_for' => null,
            'after_commit' => false,
        ],

        ...(filter_var(env('MACHINE_FAILOVER_OPERATOR_PRIVATE_STATE', false), FILTER_VALIDATE_BOOLEAN) ? [
            'redis_failover_operator' => [
                'driver' => 'redis',
                'connection' => \App\Services\ServerMachine\Cloud\MachineFailoverOperatorRedis::REDIS_CONNECTION,
                'queue' => \App\Services\ServerMachine\Cloud\MachineFailoverQueue::OPERATOR_NAME,
                'retry_after' => \App\Services\ServerMachine\Cloud\MachineFailoverQueue::RETRY_AFTER,
                'block_for' => null,
                'after_commit' => false,
            ],
        ] : []),

        'redis_backup' => [
            'driver' => 'redis',
            'connection' => 'default',
            'queue' => 'backup',
            'retry_after' => max(
                (int) env('BACKUP_JOB_TIMEOUT_SECONDS', 21600) + 3600,
                (int) env('BACKUP_QUEUE_RETRY_AFTER', 28800)
            ),
            'block_for' => null,
            'after_commit' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Failed Queue Jobs
    |--------------------------------------------------------------------------
    |
    | These options configure the behavior of failed queue job logging so you
    | can control which database and table are used to store the jobs that
    | have failed. You may change them to any database / table you wish.
    |
    */

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database'),
        'database' => env('DB_CONNECTION', 'mysql'),
        'table' => 'failed_jobs',
    ],

];
