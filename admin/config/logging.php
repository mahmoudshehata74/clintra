<?php

use Monolog\Handler\StreamHandler;

return [
    'default' => env('LOG_CHANNEL', 'stderr'),
    'channels' => [
        'daily' => [
            'driver' => 'daily',
            'path' => env('LOG_PATH', storage_path('logs/laravel.log')),
            'level' => env('LOG_LEVEL', 'warning'),
            'max_files' => env('LOG_DAILY_DAYS', 14),
        ],
        'stderr' => [
            'driver' => 'monolog', 'handler' => StreamHandler::class,
            'with' => ['stream' => 'php://stderr'], 'level' => 'warning',
        ],
        'emergency' => [
            'path' => env('LOG_PATH', storage_path('logs/laravel.log')),
        ],
    ],
];
