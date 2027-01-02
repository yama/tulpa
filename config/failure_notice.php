<?php

return [

    // エラーの知らせの宛先（ExecPlan 041。access-control-and-roles.md「6.22」）。空ならオーナー、メールアドレス1つならそこだけ、off なら送らない。
    // 書かれた値のまま渡す。読み方は App\Services\FailureNoticeAddress が持つ
    'address' => env('FAILURE_NOTICE_ADDRESS'),

];
