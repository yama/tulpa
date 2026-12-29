<?php

// 入力の検査の文言（ExecPlan 007 U3・U4、011 U3・U4）。使う規則だけを書く（書き漏れは本番以外で例外になる。AppServiceProvider）
return [
    'confirmed' => ':attributeが確認の入力と一致しません。',
    'date_format' => ':attributeは日付（例: 2027-04-01）で入力してください。',
    'email' => ':attributeの形が正しくありません。',
    'enum' => ':attributeは選択肢から選んでください。',
    'exists' => ':attributeは選択肢から選んでください。',
    'integer' => ':attributeは整数で入力してください。',
    'max' => [
        'numeric' => ':attributeは :max 以下で入力してください。',
        'string' => ':attributeは :max 文字以内で入力してください。',
    ],
    'min' => [
        'numeric' => ':attributeは :min 以上で入力してください。',
        'string' => ':attributeは :min 文字以上で入力してください。',
    ],
    // パスワードの上限（AppServiceProvider の Password::defaults()）。全角の文字は1文字で3バイト前後になる
    'password_max_bytes' => ':attributeは :max バイト以内で入力してください（半角の英数字と記号は1文字1バイト、全角の文字は1文字3バイト前後）。',
    // 同じく Password::defaults()。キーボードからは入らず、貼り付けや手で組んだ要求で入る
    'password_nul' => ':attributeに、使えない制御文字（NUL）が入っています。入力し直してください。',
    // 画面のフォームは欄を必ず送るので、欠けるのは古い画面か手で組んだ要求だけ
    'present' => ':attributeの欄がありません。画面を開き直して入力してください。',
    'regex' => ':attributeには、空白や全角の文字を含まない半角の英数字と記号だけを使えます。',
    'required' => ':attributeを入力してください。',
    'string' => ':attributeは文字列で入力してください。',
    'unique' => 'その:attributeは既に使われています。',

    'attributes' => [
        'email' => 'メールアドレス',
        'name' => '名前',
        'password' => 'パスワード',
    ],
];
