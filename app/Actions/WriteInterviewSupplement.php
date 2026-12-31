<?php

namespace App\Actions;

use App\Enums\InterviewSupplementSource;
use App\Exceptions\InterviewSupplementNotSavedException;
use App\Models\EngineerLead;
use App\Models\InterviewSupplement;
use Illuminate\Database\QueryException;
use SensitiveParameter;

/**
 * 正式登録した本人が、自分の登録に、面談の補足を1件書く（ExecPlan 034 U3。access-control-and-roles.md「6.16」）。
 * 行ってよい人かは、呼ぶ側が先に確かめる（InterviewSupplementPolicy::create）
 *
 * - どこから届いたかは「ログインした本人」。日時は、送られた値でなくここで決める。見込みの状態と面談の記録は、読まず、変えない
 * - 正式登録済みの見込みは消せないので、見込みの行はロックしない（WriteInterviewNote と違う所）
 * - 本文は、例外の文・元の例外・トレースの引数に残さない
 */
final class WriteInterviewSupplement
{
    /**
     * @throws InterviewSupplementNotSavedException
     */
    public function handle(EngineerLead $lead, #[SensitiveParameter] string $content): void
    {
        try {
            (new InterviewSupplement)->forceFill([
                'engineer_lead_id' => $lead->id, 'source' => InterviewSupplementSource::Engineer, 'content' => $content, 'logged_at' => now(),
            ])->save();
        } catch (QueryException $exception) {
            throw InterviewSupplementNotSavedException::from($exception);
        }
    }
}
