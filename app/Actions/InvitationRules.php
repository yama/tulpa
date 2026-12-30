<?php

namespace App\Actions;

use App\Enums\InvitationType;
use App\Exceptions\InvitationGoneException;
use App\Exceptions\UnusableInvitationException;
use App\Models\ClientContact;
use App\Models\Invitation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use SensitiveParameter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 招待の操作が共通で使う、登録リンクの値と期限の規則（ExecPlan 023・024。access-control-and-roles.md「6.7」）。
 * どの種類の招待も同じ規則に従う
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

    private const COLUMNS = ['id', 'uuid', 'type', 'name', 'email', 'engineer_lead_id', 'client_contact_id', 'token_hash', 'expires_at', 'version'];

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
     * 今、発行する招待（まだ保存しない。相手の列は、呼ぶ側が入れる）
     */
    public static function newInvitation(InvitationType $type, string $name, string $email, #[SensitiveParameter] string $token): Invitation
    {
        $invitation = new Invitation(['name' => $name, 'email' => $email]);
        $invitation->uuid = self::newUuid();
        $invitation->type = $type;
        $invitation->token_hash = self::hash($token);
        $invitation->expires_at = self::newExpiry();
        $invitation->version = 1;

        return $invitation;
    }

    /**
     * リンクの値に当たる、使える招待
     *
     * @throws UnusableInvitationException 期限切れ・使用済み・取り消し・再発行済み・存在しない・担当者の行が別の User に結ばれたか無効（理由は分けない）
     */
    public static function usable(#[SensitiveParameter] string $token): Invitation
    {
        $invitation = Invitation::query()->where('token_hash', self::hash($token))->first(self::COLUMNS);
        $invitation = self::assertUsable($invitation, $token);

        if ($invitation->client_contact_id !== null) {
            self::assertContactCanRegister($invitation, self::contact($invitation->client_contact_id));
        }

        return $invitation;
    }

    /**
     * 招待と登録ができるかを決める、担当者の行の今の値（ロックしない）
     */
    public static function contact(int $contactId): ?ClientContact
    {
        return ClientContact::query()->whereKey($contactId)->first(['id', 'user_id', 'is_active']);
    }

    /**
     * 担当者の行をロックしてから読み直す。担当者の行と招待の両方に関わる操作は、招待より先にこれを呼ぶ
     * （逆の順の操作があると、互いに待ち合う）
     */
    public static function lockContact(int $contactId): ?ClientContact
    {
        return ClientContact::query()->whereKey($contactId)->lockForUpdate()->first(['id', 'client_id', 'user_id', 'name', 'email', 'is_active']);
    }

    /**
     * 招待の種類が、登録の操作の種類と同じことを確かめる（取り違えると、違うロールの人ができる）
     */
    public static function assertType(Invitation $invitation, InvitationType $type): void
    {
        if ($invitation->type !== $type) {
            throw new LogicException("招待 {$invitation->id} の種類が {$type->value} でない");
        }
    }

    /**
     * 招待の担当者の行が、まだ登録に使えることを確かめる。招待が残ったまま使えなくなるのは、画面の操作からは起きない状態なので、ログに残す
     *
     * @throws UnusableInvitationException 担当者の行が別の User に結ばれているか、無効
     */
    public static function assertContactCanRegister(Invitation $invitation, ?ClientContact $contact): void
    {
        $reason = match (true) {
            $contact?->user_id !== null => '招待の担当者の行が既に別のユーザーに結ばれているので、登録を断った',
            $contact?->is_active === false => '招待の担当者の行が無効なので、登録を断った',
            default => null,
        };
        if ($reason !== null) {
            Log::warning($reason, ['invitation_id' => $invitation->id]);

            throw new UnusableInvitationException;
        }
    }

    /**
     * usable() で探した招待を、ロックしてから読み直す。トランザクションの中で、最初に呼ぶ
     * （担当者の登録だけは、先に担当者の行をロックする。RegisterInvitedClientContact）
     *
     * @throws UnusableInvitationException 探した後に、登録・再発行・取り消しが済んだか、期限が切れた
     */
    public static function lockUsable(Invitation $found, #[SensitiveParameter] string $token): Invitation
    {
        return self::assertUsable(self::lock($found), $token);
    }

    /**
     * 画面から指された招待（どの種類も）
     *
     * @throws InvitationGoneException 登録か取り消しが済んだ
     */
    private static function byUuid(string $uuid): Invitation
    {
        return Invitation::query()->where('uuid', $uuid)->first(self::COLUMNS) ?? throw new InvitationGoneException;
    }

    /**
     * 画面から指された、エンジニアの招待。ほかの種類の招待は、エンジニアの画面からは無いものとして 404 にする
     *
     * @throws InvitationGoneException 登録か取り消しが済んだ
     * @throws NotFoundHttpException ほかの種類の招待
     */
    public static function ofEngineer(string $uuid): Invitation
    {
        return self::ofType($uuid, InvitationType::Engineer);
    }

    /**
     * 画面から指された、エージェントの招待。ほかの種類の招待は 404 にする
     *
     * @throws InvitationGoneException 登録か取り消しが済んだ
     * @throws NotFoundHttpException ほかの種類の招待
     */
    public static function ofAgent(string $uuid): Invitation
    {
        return self::ofType($uuid, InvitationType::Agent);
    }

    private static function ofType(string $uuid, InvitationType $type): Invitation
    {
        $invitation = self::byUuid($uuid);

        return $invitation->type === $type ? $invitation : throw new NotFoundHttpException;
    }

    /**
     * 画面から指された、その担当者の招待。ほかの種類の招待と、ほかの担当者の招待は 404 にする
     *
     * @throws InvitationGoneException 登録か取り消しが済んだ
     * @throws NotFoundHttpException その担当者の招待でない
     */
    public static function ofContact(string $uuid, ClientContact $contact): Invitation
    {
        $invitation = self::byUuid($uuid);

        return $invitation->client_contact_id === $contact->id ? $invitation : throw new NotFoundHttpException;
    }

    /**
     * 画面から探した招待を、ロックしてから読み直す。担当者の招待なら、担当者の行を先にロックする。トランザクションの中で、最初に呼ぶ
     *
     * @throws InvitationGoneException 探した後に、登録か取り消しが済んだ
     */
    public static function lockListed(Invitation $found): Invitation
    {
        if ($found->client_contact_id !== null) {
            self::lockContact($found->client_contact_id);
        }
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
