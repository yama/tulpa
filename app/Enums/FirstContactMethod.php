<?php

namespace App\Enums;

/**
 * 初回連絡の手段（ExecPlan 028 U3。open-questions.md「2.14」の4つ）
 */
enum FirstContactMethod: string
{
    case Email = 'email';
    case Phone = 'phone';
    case Message = 'message';
    case Other = 'other';

    /**
     * 画面の表記
     */
    public function label(): string
    {
        return match ($this) {
            self::Email => 'メール',
            self::Phone => '電話',
            self::Message => 'メッセージ',
            self::Other => 'その他',
        };
    }
}
