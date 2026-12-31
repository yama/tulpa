<?php

use App\Services\WebPushPrivateKey;

return [

    // 差戻しのプッシュ通知の鍵（ExecPlan 037。access-control-and-roles.md「6.19」）。作るのは tulpa:web-push-keys。
    // 使える設定かの判定は App\Services\WebPushSettings が持つ。読み替えず、書かれた値のまま渡す

    'public_key' => env('WEB_PUSH_PUBLIC_KEY'),

    // 文字列のまま持たない。artisan config:show などに出さないため
    'private_key' => new WebPushPrivateKey(env('WEB_PUSH_PRIVATE_KEY')),

];
