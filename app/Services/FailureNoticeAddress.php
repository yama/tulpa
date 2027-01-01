<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * エラーの知らせの宛先の設定（ExecPlan 041 U2。access-control-and-roles.md「6.22」）。空ならオーナー、メールアドレス1つならそこだけ、off なら送らない。
 * 形が違う値は、知らせが黙って止まらないよう、オーナーへ送る側に倒し、isMalformed() で分かるようにする
 */
final class FailureNoticeAddress
{
    public const ENV = 'FAILURE_NOTICE_ADDRESS';

    private const OFF = 'off';

    public function isOff(): bool
    {
        return Str::lower($this->value()) === self::OFF;
    }

    public function isMalformed(): bool
    {
        return $this->value() !== '' && ! $this->isOff() && $this->custom() === null;
    }

    /**
     * 導入者が決めた宛先（オーナーへ送るなら null）
     */
    public function custom(): ?string
    {
        $value = $this->value();

        // emailRules() は、ops@example のように @ の後に点の無い値も通す。書きかけの値へ送って、知らせが誰にも届かなくなるのを避ける
        return Validator::make(['address' => $value], ['address' => [...User::emailRules(), 'regex:/@[^@]+\.[^@.]+\z/']])->passes() ? $value : null;
    }

    /**
     * .env に true や false と書くと真偽値になる。空とは分け、形が違う値として扱う
     */
    private function value(): string
    {
        $value = config('failure_notice.address');

        return match (true) {
            $value === null => '',
            is_string($value) => Str::trim($value),
            default => get_debug_type($value),
        };
    }
}
