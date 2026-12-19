<?php

return [

    // フレームワークが使う既定のファイルシステムのディスク
    'default' => env('FILESYSTEM_DISK', 'local'),

    // ファイルシステムのディスクの定義。同じドライバで複数のディスクも定義できる
    // 使えるドライバ: "local", "ftp", "sftp", "s3"
    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => false, // storage/{path} のルートを作らない。添付は権限を確かめるルートから配る（ExecPlan 007 U2）
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim((string) env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

    ],

    // storage:link の Artisan コマンドが作るシンボリックリンク。キーがリンクの場所、値がリンク先
    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
