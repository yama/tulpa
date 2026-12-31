<?php

namespace App\Actions;

use App\Exceptions\LinkedInterviewSupplementNotErasableException;
use App\Models\InterviewSupplement;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * エージェントとオーナーが、リンクから届いた面談の補足の本文を消す（ExecPlan 036 U4。access-control-and-roles.md「6.18」）。行は残し、消した人と
 * 日時を持つ。元には戻せない。行ってよい人かは、呼ぶ側が先に確かめる（InterviewSupplementPolicy::eraseLinked）
 *
 * - 本人が自分の補足を消す操作（EraseInterviewSupplement）とは分ける。消せる人・時期・残す跡が違うため
 * - 消せるのは、正式登録の前だけ。もう消してあれば、最初に消した人と日時を変えない
 * - リンクで届いた通数は減らさない。消すたびに、また送れるようにしない
 * - 見込み → 補足の順にロックする（送信・見込みの削除・正式登録と直列にする。InterviewSupplementLinkRules）。外側のトランザクションの中から呼ばない
 */
final class EraseLinkedInterviewSupplement
{
    /**
     * @throws LinkedInterviewSupplementNotErasableException
     * @throws ModelNotFoundException<InterviewSupplement> 画面を開いた後に見込みごと消された、または、リンクから届いた文でない
     */
    public function handle(User $actor, InterviewSupplement $supplement): void
    {
        DB::transaction(function () use ($actor, $supplement): void {
            $lead = InterviewSupplementLinkRules::lockLead($supplement->engineer_lead_id);
            $current = $lead === null ? null : InterviewSupplement::query()->whereKey($supplement->id)->lockForUpdate()->first(['id', 'source', 'erased_at']);

            if ($lead === null || $current?->isFromLink() !== true) {
                throw (new ModelNotFoundException)->setModel(InterviewSupplement::class);
            }
            if (InterviewSupplementLinkRules::isRegistered($lead->id)) {
                throw new LinkedInterviewSupplementNotErasableException(LinkedInterviewSupplementNotErasableException::REGISTERED);
            }
            if ($current->isErased()) {
                throw new LinkedInterviewSupplementNotErasableException(LinkedInterviewSupplementNotErasableException::ALREADY_ERASED);
            }

            // 本文を読んでいないので、変わったかを比べず、必ず空にする
            InterviewSupplement::query()->whereKey($current->id)->update(['content' => null, 'erased_by_user_id' => $actor->id, 'erased_at' => now()]);
        });
    }
}
