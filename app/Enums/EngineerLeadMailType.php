<?php

namespace App\Enums;

/**
 * 見込みエンジニアに結ぶメールの種類（ExecPlan 033 U1。access-control-and-roles.md「6.15」）
 */
enum EngineerLeadMailType: string
{
    // 新しい登録があったことを、共有アドレスへ知らせる
    case RegistrationNotice = 'registration_notice';
    // 登録を受け付けたことを、登録した人へ知らせる
    case RegistrationAcknowledgement = 'registration_acknowledgement';

    /**
     * 登録を知らせるメールの種類（詳細の「登録のメール」に出すもの）。同じ表に別のメールの種類を足しても、ここには足さない
     *
     * @return list<self>
     */
    public static function registration(): array
    {
        return [self::RegistrationNotice, self::RegistrationAcknowledgement];
    }

    /**
     * 画面の表記
     */
    public function label(): string
    {
        return match ($this) {
            self::RegistrationNotice => '新規登録の通知',
            self::RegistrationAcknowledgement => '受付完了メール',
        };
    }
}
