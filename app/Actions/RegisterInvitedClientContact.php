<?php

namespace App\Actions;

use App\Enums\InvitationType;
use App\Exceptions\UnusableInvitationException;
use App\Models\ClientContact;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use LogicException;
use SensitiveParameter;

/**
 * 招待されたクライアント担当者が登録する。User を作って担当者の行に結び、招待を消す（ExecPlan 024 U1。access-control-and-roles.md「6.7」「6.8」）
 *
 * - 受け取るのは氏名とパスワードだけ。会社と担当者の行・メールアドレス・ロールは招待で決まる。行の氏名は、本人が入れた氏名に揃える
 * - ロックは担当者の行 → 招待の順に取り、ロックしてから読んだ値で確かめる。担当者の行と招待の両方を変える操作は、どれもこの順にする
 *   （逆の順の操作があると、互いに待ち合う）。外側のトランザクションの中から呼ばない（ContractRules）
 * - 途中で失敗したら、User も、担当者の行と招待の変更も残らない
 */
final class RegisterInvitedClientContact
{
    /**
     * @throws UnusableInvitationException 使えないリンク。招待の後に、同じメールアドレスの User ができていたときと、担当者の行が別の User に結ばれていたときも含む
     */
    public function handle(#[SensitiveParameter] string $token, string $name, #[SensitiveParameter] string $password): void
    {
        $found = InvitationRules::usable($token);
        InvitationRules::assertType($found, InvitationType::ClientContact);

        // 時間のかかるハッシュは、ロックの前に済ませる
        $passwordHash = Hash::make($password);

        DB::transaction(function () use ($found, $token, $name, $passwordHash): void {
            $contact = ClientContact::query()->whereKey($found->client_contact_id)->lockForUpdate()->first(['id', 'user_id', 'name']);
            $invitation = InvitationRules::lockUsable($found, $token);
            if ($contact === null || $contact->id !== $invitation->client_contact_id) {
                throw new LogicException("招待 {$invitation->id} の担当者の行が、ロックの前と違う");
            }
            if ($contact->user_id !== null) {
                throw InvitationRules::contactAlreadyRegistered($invitation);
            }

            $contact->user_id = InvitedUser::create($invitation, $name, $passwordHash)->id;
            $contact->name = $name;
            $contact->save();

            $invitation->delete();
        });
    }
}
