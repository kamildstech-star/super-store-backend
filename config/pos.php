<?php

return [
    'backup' => [
        'enabled' => env('POS_LOCAL_BACKUP_ENABLED', false),
        'directory' => env('POS_BACKUP_DIRECTORY'),
        'dump_binary' => env('POS_BACKUP_DUMP_BINARY'),
        'client_options' => env('POS_BACKUP_CLIENT_OPTIONS'),
    ],
    'demo_password' => env('POS_DEMO_PASSWORD'),
];
