<?php

namespace App\Actions;

use App\Exceptions\EngineerLeadExistsException;
use App\Exceptions\EngineerLeadNotInvitableException;
use App\Exceptions\InvitationRefusedException;
use App\Exceptions\LinkNotIssuableException;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\Invitation;
use App\Models\User;
use App\Services\LinkIssuance;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * エンジニアを招待し、登録リンクを発行する（ExecPlan 023 U1・U3。access-control-and-roles.md「6.7」）
 *
 * - 登録リンクを出せない設定（LinkIssuance）なら、作らない
 * - 登録済みと招待中（期限切れも含む）のメールアドレスには作らない。大文字の綴りの違いは、照合順序のとおり同じと見なす
 * - 見込みエンジニア（$lead）を渡すと、その見込みに結ぶ招待になる。正式登録済みと招待中の見込みには作らない。見込みの行は変えない
 * - 見込みを渡さない招待で、同じメールアドレスの未登録の見込みがいれば断る（同じ人が見込みとエンジニアに分かれて残らないように）
 * - 確かめた後に招待が割り込んだら、招待の表の一意制約（メールアドレス・見込み）が止め、招待中という理由の拒否にする。登録済みのほうが
 *   割り込んだ招待は、登録のときに使えないリンクになる（RegisterInvitedEngineer）
 * - 招待中かを、登録済みかより先に読む。逆だと、間に登録が済んで招待が消えたとき、どちらでもないと見なす
 */
final class InviteEngineer
{
    public const REGISTERED = 'このメールアドレスは既に登録されています。';

    public const INVITED = 'このメールアドレスの人は、既に招待しています。新しい登録リンクが要るときは、エンジニアの一覧の「招待中」から再発行してください。';

    public const LEAD_REGISTERED = 'この見込みエンジニアは、既に正式登録されています。招待は作っていません。';

    public const LEAD_INVITED = 'この見込みエンジニアは、既に招待しています。新しい登録リンクが要るときは、エンジニアの一覧の「招待中」から再発行してください。';

    /** 外部キーの指す行が無いときの番号（MySQL・MariaDB） */
    private const MISSING_PARENT_ROW = 1452;

    public function __construct(private readonly LinkIssuance $links) {}

    /**
     * @throws LinkNotIssuableException 登録リンクを出せない設定
     * @throws EngineerLeadNotInvitableException 正式登録済みか招待中の見込み
     * @throws ModelNotFoundException 確かめた後に見込みが消された（ExecPlan 028 U4）
     * @throws InvitationRefusedException 登録済みか招待中のメールアドレス
     * @throws EngineerLeadExistsException 見込みを渡さず、同じメールアドレスの見込みがいる
     */
    public function handle(string $name, string $email, ?EngineerLead $lead = null): IssuedInvitation
    {
        $this->links->assertIssuable();
        if ($lead !== null) {
            self::assertLeadInvitable($lead);
        }
        self::assertEmailInvitable($email);
        if ($lead === null) {
            self::assertNoLead($email);
        }

        $token = InvitationRules::newToken();
        $invitation = new Invitation(['name' => $name, 'email' => $email]);
        $invitation->uuid = InvitationRules::newUuid();
        $invitation->engineer_lead_id = $lead?->id;
        $invitation->token_hash = InvitationRules::hash($token);
        $invitation->expires_at = InvitationRules::newExpiry();
        $invitation->version = 1;

        try {
            $invitation->save();
        } catch (UniqueConstraintViolationException) {
            throw $lead !== null && self::isInvited($lead)
                ? new EngineerLeadNotInvitableException(self::LEAD_INVITED)
                : new InvitationRefusedException(self::INVITED);
        } catch (QueryException $exception) {
            if (($exception->errorInfo[1] ?? null) !== self::MISSING_PARENT_ROW) {
                throw $exception;
            }

            // 元の例外の文には氏名とメールアドレスが入るので、つながない
            throw (new ModelNotFoundException)->setModel(EngineerLead::class);
        }

        return new IssuedInvitation($invitation, $token);
    }

    /**
     * @throws EngineerLeadNotInvitableException 正式登録済みか招待中の見込み
     */
    public static function assertLeadInvitable(EngineerLead $lead): void
    {
        $isInvited = self::isInvited($lead);

        if (Engineer::query()->where('engineer_lead_id', $lead->id)->exists()) {
            throw new EngineerLeadNotInvitableException(self::LEAD_REGISTERED);
        }
        if ($isInvited) {
            throw new EngineerLeadNotInvitableException(self::LEAD_INVITED);
        }
    }

    private static function assertEmailInvitable(string $email): void
    {
        $isInvited = Invitation::query()->where('email', $email)->exists();

        if (User::query()->where('email', $email)->exists()) {
            throw new InvitationRefusedException(self::REGISTERED);
        }
        if ($isInvited) {
            throw new InvitationRefusedException(self::INVITED);
        }
    }

    private static function assertNoLead(string $email): void
    {
        $leadIds = array_values(EngineerLead::query()->where('email', $email)->whereDoesntHave('engineer')->orderBy('id')
            ->get(['id'])->map(fn (EngineerLead $lead): int => $lead->id)->all());

        if ($leadIds !== []) {
            throw new EngineerLeadExistsException($leadIds);
        }
    }

    private static function isInvited(EngineerLead $lead): bool
    {
        return Invitation::query()->where('engineer_lead_id', $lead->id)->exists();
    }
}
