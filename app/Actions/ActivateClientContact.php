<?php

namespace App\Actions;

use App\Models\ClientContact;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * 無効にしたクライアント担当者を、有効に戻す（ExecPlan 024 U3。access-control-and-roles.md「6.8」）
 *
 * - 登録済みの人は、前と同じパスワードでログインできる。登録前の人は「未招待」に戻り、招待し直す（無効にしたときに招待は消えている）
 * - 既に有効なら、有効のまま。外側のトランザクションの中から呼ばない（ContractRules）
 */
final class ActivateClientContact
{
    /**
     * @return ClientContact ロックしてから読んだ行（渡された行は、読んだ後に登録が済んでいることがある）
     */
    public function handle(ClientContact $found): ClientContact
    {
        return DB::transaction(function () use ($found): ClientContact {
            $contact = InvitationRules::lockContact($found->id) ?? throw new LogicException("担当者 {$found->id} の行が無い");
            $contact->is_active = true;
            $contact->save();

            return $contact;
        });
    }
}
