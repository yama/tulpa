<?php

return [

    // アプリ名。通知や画面でアプリ名を出すときに使う
    'name' => env('APP_NAME', 'Tulpa'),

    // 実行環境（local・production など）。.env の APP_ENV で決める
    'env' => env('APP_ENV', 'production'),

    // デバッグモード。有効ならエラー時にスタックトレース付きの詳細を出し、無効なら汎用のエラーページを出す
    'debug' => (bool) env('APP_DEBUG', false),

    // アプリの URL。Artisan のコマンドが URL を組み立てるときに使うので、アプリのルートを設定する
    'url' => env('APP_URL', 'http://localhost'),

    // PHP の日付・時刻の関数が使うタイムゾーン。「今日」（稼働中・開始前の修正の判定）を日本時間の日付にするため
    // Asia/Tokyo に固定し、DB 接続の time_zone（config/database.php）も +09:00 に揃える（ExecPlan 011 の Decision Log）
    'timezone' => 'Asia/Tokyo',

    // 翻訳・ローカライズの既定のロケールと、代わりに使うロケール・Faker のロケール。
    // 画面は日本語だけなので、ロケールは ja に固定し .env では変えない（ExecPlan 007 の Decision Log）。
    // 使うメッセージだけを lang/ja/ に書く。代わりのロケールも ja にし、英語の文へは落とさない（書き漏れは本番以外で
    // 例外になる。AppServiceProvider）
    'locale' => 'ja',

    'fallback_locale' => 'ja',

    'faker_locale' => env('APP_FAKER_LOCALE', 'en_US'),

    // 暗号化のキー。32文字のランダムな文字列を、デプロイの前に設定する
    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', (string) env('APP_PREVIOUS_KEYS', ''))
        ),
    ],

    // メンテナンスモードの状態を管理するドライバ。cache なら複数のマシンで共有できる
    // 使えるドライバ: "file", "cache", "array"
    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

];
