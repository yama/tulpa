<?php

namespace App\Actions;

use App\Exceptions\InvitationGoneException;
use App\Exceptions\InvitationRefusedException;
use App\Exceptions\LinkNotIssuableException;
use App\Models\Engineer;
use App\Models\Invitation;
use App\Models\User;
use App\Services\LinkIssuance;
use Illuminate\Support\Facades\DB;

/**
 * 招待の登録リンクを作り直す（ExecPlan 023 U2、024 U2。access-control-and-roles.md「6.7」「6.8」）。どの種類の招待も同じ。期限は今から数え直し、前のリンクは使えなくなる。
 * メールの記録も、新しいリンクの分に置き換わる（InvitationMailRecord）
 *
 * - 登録リンクを出せない設定（LinkIssuance）なら、何も変えない（前に渡したリンクは使えるまま）
 * - 画面に出した時点の版（$version）が今の版と違えば、何も変えずに拒否する。再発行の応答の画面を読み込み直すと同じ送信がもう一度届き、
 *   渡したばかりのリンクが無効になるため（ExecPlan 023 の Decision Log）
 * - 招待の行（担当者の招待なら、担当者の行も）をロックしてから読む。外側のトランザクションの中から呼ばない（ContractRules）
 */
final class ReissueInvitation
{
    /** 自分の送り直しでも、ほかの人がさらに再発行した後でも合う文にする（手元のリンクが使えるかは、ここでは分からない） */
    public const ALREADY_REISSUED = 'この招待は、既に再発行されています。今の操作では、リンクを変えていません。手元のリンクが使えなければ、もう一度再発行してください。';

    public const REGISTERED = 'この招待のメールアドレスは既に登録されているので、再発行できません。招待が要らなければ、取り消してください。';

    public const LEAD_REGISTERED = 'この招待の見込みエンジニアは既に正式登録されているので、再発行できません。招待が要らなければ、取り消してください。';

    public const CONTACT_REGISTERED = 'この招待の担当者は既に登録されているので、再発行できません。招待が要らなければ、取り消してください。';

    public const CONTACT_DEACTIVATED = 'この担当者は無効になっているので、再発行できません。招待するときは、有効に戻してから、もう一度招待してください。';

    public function __construct(private readonly LinkIssuance $links, private readonly InvitationMailRecord $mail) {}

    /**
     * @throws LinkNotIssuableException 登録リンクを出せない設定
     * @throws InvitationGoneException 登録か取り消しが先に済んだ
     * @throws InvitationRefusedException 既に再発行された、または、招待の後に、同じメールアドレスの User か、招待の見込みを結んだ Engineer ができていたか、担当者の行が User に結ばれているか無効だった（登録できないリンクを渡さない）
     */
    public function handle(Invitation $found, int $version): IssuedInvitation
    {
        $this->links->assertIssuable();

        return DB::transaction(function () use ($found, $version): IssuedInvitation {
            $invitation = InvitationRules::lockListed($found);

            if (User::query()->where('email', $invitation->email)->exists()) {
                throw new InvitationRefusedException(self::REGISTERED);
            }
            if ($invitation->engineer_lead_id !== null && Engineer::query()->where('engineer_lead_id', $invitation->engineer_lead_id)->exists()) {
                throw new InvitationRefusedException(self::LEAD_REGISTERED);
            }
            $contact = $invitation->client_contact_id === null ? null : InvitationRules::contact($invitation->client_contact_id);
            if ($contact?->user_id !== null) {
                throw new InvitationRefusedException(self::CONTACT_REGISTERED);
            }
            if ($contact?->is_active === false) {
                throw new InvitationRefusedException(self::CONTACT_DEACTIVATED);
            }
            if ($invitation->version !== $version) {
                throw new InvitationRefusedException(self::ALREADY_REISSUED);
            }

            $token = InvitationRules::newToken();
            $invitation->token_hash = InvitationRules::hash($token);
            $invitation->expires_at = InvitationRules::newExpiry();
            $invitation->version++;
            $this->mail->start($invitation);
            $invitation->save();

            return new IssuedInvitation($invitation, $token);
        });
    }
}
