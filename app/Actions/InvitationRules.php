<?php

namespace App\Actions;

use App\Exceptions\UnusableInvitationException;
use App\Models\Invitation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * 招待の操作が共通で使う、登録リンクの値と期限の規則（ExecPlan 023。access-control-and-roles.md「6.7」）
 *
 * リンクの元の値は、発行の応答の画面に出すだけで、どこにも保存しない。引数に取るメソッドは #[SensitiveParameter] を付け、
 * 例外のスタックトレースにも残さない
 */
final class InvitationRules
{
    /** 発行から使える日数 */
    public const VALID_DAYS = 7;

    /** リンクの値の長さ。英数字（62種類）なので約238ビットになる */
    private const TOKEN_LENGTH = 40;

    /**
     * 新しいリンクの値（暗号用の乱数）
     */
    public static function newToken(): string
    {
        return Str::random(self::TOKEN_LENGTH);
    }

    /**
     * 招待の表に残す値
     */
    public static function hash(#[SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * 今、発行した場合の期限
     */
    public static function newExpiry(): CarbonImmutable
    {
        return CarbonImmutable::now()->addDays(self::VALID_DAYS);
    }

    /**
     * リンクの値に当たる、使える招待
     *
     * @throws UnusableInvitationException 期限切れ・使用済み・取り消し・存在しない（理由は分けない）
     */
    public static function usable(#[SensitiveParameter] string $token): Invitation
    {
        return self::find($token, lock: false);
    }

    /**
     * リンクの値に当たる、使える招待を、ロックしてから読む。トランザクションの中で、最初に呼ぶ
     *
     * @throws UnusableInvitationException usable() と同じ
     */
    public static function lockUsable(#[SensitiveParameter] string $token): Invitation
    {
        return self::find($token, lock: true);
    }

    private static function find(#[SensitiveParameter] string $token, bool $lock): Invitation
    {
        $invitation = Invitation::query()
            ->where('token_hash', self::hash($token))
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first(['id', 'name', 'email', 'expires_at']);

        // 期限は、ロックを待った後の時刻で見る
        if ($invitation === null || $invitation->isExpired()) {
            throw new UnusableInvitationException;
        }

        return $invitation;
    }
}
