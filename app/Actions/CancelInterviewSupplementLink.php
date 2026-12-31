<?php

namespace App\Actions;

use App\Models\EngineerLead;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * 面談の補足を書くリンクを取り消す（行を消す。ExecPlan 036 U3。access-control-and-roles.md「6.18」）。渡したリンクは使えなくなり、届いた補足は残る。
 * 行ってよい人かは、呼ぶ側が先に確かめる
 *
 * - リンクを出せない設定でも、正式登録の後でも取り消せる。使えなくする向きの操作なので、止める理由が無い
 * - 画面に出した時点のリンクかは見ない。古い画面からでも、使えなくしたいという意図は変わらないため（CancelInvitation と同じ）
 * - 送信（SendInterviewSupplement）と同じく、見込み → リンクの順にロックする。外側のトランザクションの中から呼ばない
 */
final class CancelInterviewSupplementLink
{
    /**
     * @return bool 取り消したか（もう無かったら false）
     *
     * @throws ModelNotFoundException<EngineerLead> 画面を開いた後に、見込みが消された
     */
    public function handle(EngineerLead $lead): bool
    {
        return DB::transaction(function () use ($lead): bool {
            if (InterviewSupplementLinkRules::lockLead($lead->id) === null) {
                throw (new ModelNotFoundException)->setModel(EngineerLead::class);
            }

            return InterviewSupplementLinkRules::lockLinkOf($lead->id)?->delete() === true;
        });
    }
}
