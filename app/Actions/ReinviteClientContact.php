<?php

namespace App\Actions;

use App\Enums\InvitationType;
use App\Exceptions\ClientContactNotInvitableException;
use App\Exceptions\InvitationRefusedException;
use App\Exceptions\LinkNotIssuableException;
use App\Models\ClientContact;
use App\Models\Invitation;
use App\Services\LinkIssuance;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * 未招待のクライアント担当者（招待を取り消した人など）を招待する。行は増やさず、氏名とメールアドレスを直した値に揃える
 * （ExecPlan 024 U2。access-control-and-roles.md「6.8」）
 *
 * - 登録リンクを出せない設定（LinkIssuance）なら、何も変えない
 * - 登録済み・無効・招待中の担当者は招待しない。画面に出したときと変わっていることがあるので、担当者の行をロックしてから読み直す
 * - メールアドレスの確かめと、会社の行をロックする理由は InviteClientContact と同じ。ロックは会社 → 担当者の行の順に取り、招待はその後に作る。
 *   外側のトランザクションの中から呼ばない（ContractRules）
 */
final class ReinviteClientContact
{
    public const REGISTERED = 'この担当者は、既に登録しています。招待は作っていません。';

    public const DEACTIVATED = 'この担当者は無効になっています。招待は作っていません。招待するときは、先に有効に戻してください。';

    public const INVITED = 'この担当者は、既に招待しています。新しい登録リンクが要るときは、再発行してください。';

    public function __construct(private readonly LinkIssuance $links) {}

    /**
     * @throws LinkNotIssuableException 登録リンクを出せない設定
     * @throws ClientContactNotInvitableException 登録済み・無効・招待中の担当者
     * @throws InvitationRefusedException 登録済み・招待中・同じ会社のほかの担当者のメールアドレス
     */
    public function handle(ClientContact $contact, string $name, string $email): IssuedInvitation
    {
        $this->links->assertIssuable();
        self::assertInvitable($contact);
        InvitationEmail::assertAvailable($email);

        $token = InvitationRules::newToken();
        $invitation = InvitationRules::newInvitation(InvitationType::ClientContact, $name, $email, $token);

        try {
            DB::transaction(fn () => self::save($contact, $invitation));
        } catch (UniqueConstraintViolationException) {
            throw InvitationEmail::interrupted($email);
        }

        return new IssuedInvitation($invitation, $token);
    }

    /**
     * @throws ClientContactNotInvitableException 登録済み・無効・招待中の担当者
     */
    public static function assertInvitable(ClientContact $contact): void
    {
        // 招待中かを先に読む（InvitationEmail::assertAvailable() と同じ理由）
        $isInvited = Invitation::query()->where('client_contact_id', $contact->id)->exists();

        $current = InvitationRules::contact($contact->id);
        if ($current?->user_id !== null) {
            throw new ClientContactNotInvitableException(self::REGISTERED);
        }
        if ($current?->is_active === false) {
            throw new ClientContactNotInvitableException(self::DEACTIVATED);
        }
        if ($isInvited) {
            throw new ClientContactNotInvitableException(self::INVITED);
        }
    }

    private static function save(ClientContact $found, Invitation $invitation): void
    {
        InviteClientContact::lockClient($found->client_id);
        $contact = InvitationRules::lockContact($found->id) ?? throw new LogicException("担当者 {$found->id} の行が無い");
        self::assertInvitable($contact);
        InviteClientContact::assertNoContact($contact->client_id, $invitation->email, except: $contact);

        $contact->fill(['name' => $invitation->name, 'email' => $invitation->email])->save();

        $invitation->clientContact()->associate($contact);
        $invitation->save();
        InvitationEmail::assertStillUnregistered($invitation->email);
    }
}
