<?php

return [

    // エンジニアの登録フォーム（ExecPlan 028。access-control-and-roles.md「6.10」）。既定は閉じている。
    // 値の読み方と、開くかどうかの判定は App\Services\EngineerRegistrationSettings が持つ

    // 開けるのは true のときだけ。false に読み替えず、書かれた値のまま渡す（誤記を画面で知らせるため）
    'enabled' => env('ENGINEER_REGISTRATION_ENABLED'),

    // 利用目的の文に入れる値。3つともそろわないと開かない
    'company_name' => env('ENGINEER_REGISTRATION_COMPANY_NAME'),

    'privacy_policy_url' => env('ENGINEER_REGISTRATION_PRIVACY_POLICY_URL'),

    'contact' => env('ENGINEER_REGISTRATION_CONTACT'),

    // 新しい登録があったことを知らせる共有アドレス（ExecPlan 033。同「6.15」）。空か形が違えば通知しないだけで、フォームは開く。
    // 読み方は App\Services\RegistrationNoticeSettings が持つ
    'notification_address' => env('ENGINEER_REGISTRATION_NOTIFICATION_ADDRESS'),

];
