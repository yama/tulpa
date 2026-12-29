<?php

namespace App\Actions;

use App\Exceptions\InvitationGoneException;
use App\Exceptions\UnusableInvitationException;
use App\Models\Invitation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * 招待の操作が共通で使う、登録リンクの値と期限の規則（ExecPlan 023。access-control-and-roles.md「6.7」）
 *
 * リンクの元の値は、発行の応答の画面に出すだけで、どこにも保存しない。引数に取るメソッドは #[SensitiveParameter] を付け、
 * 例外のスタックトレースにも残さない。
 *
 * 招待の行のロックは、どの操作も主キーで取る。登録はリンクのハッシュ、再発行と取り消しは uuid から招待を探すので、探した列の索引で
 * ロックすると、索引と行を互いに逆の順に待ち合い、デッドロックになりうる。探した後に行が変わっていることがあるので、ロックしてから
 * 読んだ行で確かめ直す。探す読み取りはロックを取らず、トランザクションの外で行う（REPEATABLE READ の読み取りの時点を先に決めない）
 */
final class InvitationRules
{
    /** 発行から使える日数 */
    public const VALID_DAYS = 7;

    /** リンクの値の長さ。英数字（62種類）なので約238ビットになる */
    private const TOKEN_LENGTH = 40;

    private const COLUMNS = ['id', 'uuid', 'name', 'email', 'engineer_lead_id', 'token_hash', 'expires_at', 'version'];

    /**
     * 新しいリンクの値（暗号用の乱数）
     */
    public static function newToken(): string
    {
        return Str::random(self::TOKEN_LENGTH);
    }

    /**
     * 画面から招待を指す値（リンクの値とは無関係）
     */
    public static function newUuid(): string
    {
        return (string) Str::uuid();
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
     * @throws UnusableInvitationException 期限切れ・使用済み・取り消し・再発行済み・存在しない（理由は分けない）
     */
    public static function usable(#[SensitiveParameter] string $token): Invitation
    {
        $invitation = Invitation::query()->where('token_hash', self::hash($token))->first(self::COLUMNS);

        return self::assertUsable($invitation, $token);
    }

    /**
     * usable() で探した招待を、ロックしてから読み直す。トランザクションの中で、最初に呼ぶ
     *
     * @throws UnusableInvitationException 探した後に、登録・再発行・取り消しが済んだか、期限が切れた
     */
    public static function lockUsable(Invitation $found, #[SensitiveParameter] string $token): Invitation
    {
        return self::assertUsable(self::lock($found), $token);
    }

    /**
     * 画面から指された招待
     *
     * @throws InvitationGoneException 登録か取り消しが済んだ
     */
    public static function byUuid(string $uuid): Invitation
    {
        return Invitation::query()->where('uuid', $uuid)->first(self::COLUMNS) ?? throw new InvitationGoneException;
    }

    /**
     * byUuid() で探した招待を、ロックしてから読み直す。トランザクションの中で、最初に呼ぶ
     *
     * @throws InvitationGoneException 探した後に、登録か取り消しが済んだ
     */
    public static function lockListed(Invitation $found): Invitation
    {
        $invitation = self::lock($found);

        return $invitation?->uuid === $found->uuid ? $invitation : throw new InvitationGoneException;
    }

    private static function lock(Invitation $found): ?Invitation
    {
        return Invitation::query()->whereKey($found->id)->lockForUpdate()->first(self::COLUMNS);
    }

    private static function assertUsable(?Invitation $invitation, #[SensitiveParameter] string $token): Invitation
    {
        // 期限は、ロックを待った後の時刻で見る
        if ($invitation === null || ! hash_equals($invitation->token_hash, self::hash($token)) || $invitation->isExpired()) {
            throw new UnusableInvitationException;
        }

        return $invitation;
    }
}
