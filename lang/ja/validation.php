<?php

// 入力の検査の文言（ExecPlan 007 U3）。使う規則だけを書く（書き漏れは本番以外で例外になる。AppServiceProvider）
return [
    'email' => ':attributeの形が正しくありません。',
    'max' => [
        'string' => ':attributeは :max 文字以内で入力してください。',
    ],
    'regex' => ':attributeには、空白や全角の文字を含まない半角の英数字と記号だけを使えます。',
    'required' => ':attributeを入力してください。',
    'string' => ':attributeは文字列で入力してください。',

    'attributes' => [
        'email' => 'メールアドレス',
        'password' => 'パスワード',
    ],
];
