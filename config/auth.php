<?php

use App\Models\User;

return [

    // 既定の認証ガードと、パスワードリセットのブローカー
    'defaults' => [
        'guard' => env('AUTH_GUARD', 'web'),
        'passwords' => env('AUTH_PASSWORD_BROKER', 'users'),
    ],

    // 認証ガードの定義。各ガードはユーザーの取り出し方を決めるユーザープロバイダを持つ
    // 使えるドライバ: "session"
    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
    ],

    // ユーザープロバイダの定義。DB などからユーザーを取り出す方法を決める。ユーザーのテーブルやモデルが複数なら複数定義する
    // 使えるドライバ: "database", "eloquent"
    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => env('AUTH_MODEL', User::class),
        ],

        // 'users' => [
        //     'driver' => 'database',
        //     'table' => 'users',
        // ],
    ],

    // パスワードリセットの設定。トークンを保存するテーブルと、ユーザーを取り出すプロバイダ。
    // expire はトークンの有効期間（分）、throttle は次のトークンを作れるまでの待ち時間（秒）
    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table' => env('AUTH_PASSWORD_RESET_TOKEN_TABLE', 'password_reset_tokens'),
            'expire' => 60,
            'throttle' => 60,
        ],
    ],

    // パスワードの再確認を求めるまでの秒数（既定は3時間）
    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

];
