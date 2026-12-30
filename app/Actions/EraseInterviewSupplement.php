<?php

namespace App\Actions;

use App\Exceptions\InterviewSupplementAlreadyErasedException;
use App\Models\InterviewSupplement;
use Illuminate\Support\Facades\DB;

/**
 * 本人が、自分の面談の補足の本文を消す（ExecPlan 034 U4。access-control-and-roles.md「6.16」）。行は残し、消した日時を持つ。元には戻せない。
 * 行ってよい人かは、呼ぶ側が先に確かめる（InterviewSupplementPolicy::erase）。消せるのは本人だけなので、消した人は持たない
 *
 * 補足の行をロックして読み直し、もう消してあれば、最初に消した日時を変えずに InterviewSupplementAlreadyErasedException を投げる（EraseInterviewNote と同じ）
 */
final class EraseInterviewSupplement
{
    /**
     * @throws InterviewSupplementAlreadyErasedException
     */
    public function handle(InterviewSupplement $supplement): void
    {
        DB::transaction(function () use ($supplement): void {
            $current = InterviewSupplement::query()->whereKey($supplement->id)->lockForUpdate()->firstOrFail(['id', 'erased_at']);

            if ($current->isErased()) {
                throw InterviewSupplementAlreadyErasedException::make();
            }

            // 本文を読んでいないので、変わったかを比べず、必ず空にする
            InterviewSupplement::query()->whereKey($current->id)->update(['content' => null, 'erased_at' => now()]);
        });
    }
}
