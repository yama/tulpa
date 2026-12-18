<?php

use Illuminate\Support\Str;

return [

    // 既定のセッションのドライバ
    // 使えるドライバ: "file", "cookie", "database", "memcached", "redis", "dynamodb", "array"
    'driver' => env('SESSION_DRIVER', 'file'),

    // セッションが無操作で失効するまでの分数。ブラウザを閉じたら失効させるなら expire_on_close を使う
    'lifetime' => (int) env('SESSION_LIFETIME', 120),

    'expire_on_close' => env('SESSION_EXPIRE_ON_CLOSE', false),

    // 保存の前にセッションのデータをすべて暗号化するか。暗号化は Laravel が自動で行う
    'encrypt' => env('SESSION_ENCRYPT', false),

    // file のドライバでセッションのファイルを置く場所
    'files' => storage_path('framework/sessions'),

    // database か redis のドライバで使う接続。DB の設定の接続名と一致させる
    'connection' => env('SESSION_CONNECTION'),

    // database のドライバでセッションを保存するテーブル
    'table' => env('SESSION_TABLE', 'sessions'),

    // キャッシュを使うドライバでセッションを保存するキャッシュストア。定義済みのストアと一致させる
    // 対象: "dynamodb", "memcached", "redis"
    'store' => env('SESSION_STORE'),

    // 古いセッションを掃除する確率（リクエストごと）。既定は 100 回に 2 回
    'lottery' => [2, 100],

    // セッションのクッキーの名前。変えても安全性は上がらないので、通常は変えない
    'cookie' => env(
        'SESSION_COOKIE',
        Str::slug((string) env('APP_NAME', 'laravel')).'-session'
    ),

    // セッションのクッキーが有効なパス。通常はアプリのルート
    'path' => env('SESSION_PATH', '/'),

    // セッションのクッキーが有効なドメイン。既定はサブドメインを含まないルートのドメイン
    'domain' => env('SESSION_DOMAIN'),

    // true なら、HTTPS の接続のときだけセッションのクッキーを送り返す
    'secure' => env('SESSION_SECURE_COOKIE'),

    // true なら、JavaScript からクッキーの値を読めず、HTTP でだけ扱える。無効にしない
    'http_only' => env('SESSION_HTTP_ONLY', true),

    // クロスサイトのリクエストでのクッキーの扱い。CSRF 攻撃の緩和に使う。既定は lax
    // 参照: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Set-Cookie#samesitesamesite-value
    // 使える値: "lax", "strict", "none", null
    'same_site' => env('SESSION_SAME_SITE', 'lax'),

    // true なら、クロスサイトの文脈でクッキーをトップレベルのサイトに結び付ける。secure かつ Same-Site が none のときだけ有効
    'partitioned' => env('SESSION_PARTITIONED_COOKIE', false),

    // セッションのデータのシリアライズの方式。既定は json。php にすると PHP のオブジェクトを保存できるが、
    // APP_KEY の漏洩時にガジェットチェーン攻撃を受けうる
    // 使える値: "json", "php"
    'serialization' => 'json',

];
