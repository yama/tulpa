<?php

namespace App\Enums;

/**
 * エンジニアの登録フォームを開けない、または送信を受け付けない理由（ExecPlan 028 U2）。警告のログに理由を残すために使う。
 * 送った人には、上限のどれに当たったかを伝えない
 */
enum RegistrationRefusal: string
{
    case Misconfigured = 'misconfigured';
    case HiddenFieldFilled = 'hidden_field_filled';
    case AddressLimit = 'address_limit';
    case DailyLimit = 'daily_limit';
    case FileTotalLimit = 'file_total_limit';
    case Busy = 'busy';

    public function logMessage(): string
    {
        return match ($this) {
            self::Misconfigured => '登録フォームを開けない: 設定に足りない所か違う所がある',
            self::HiddenFieldFilled => '登録フォームの送信を断った: 人には見えない欄が埋まっていた',
            self::AddressLimit => '登録フォームの送信を断った: 同じ IP アドレスからの件数が上限に達した',
            self::DailyLimit => '登録フォームの送信を断った: 直近の24時間の件数が上限に達した',
            self::FileTotalLimit => '登録フォームの送信を断った: 添えられたファイルの合計が上限に達した',
            self::Busy => '登録フォームの送信を断った: 同時の送信が続き、順番が来なかった',
        };
    }
}
