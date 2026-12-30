<?php

namespace App\Actions;

use App\Exceptions\InterviewNoteAlreadyErasedException;
use App\Models\InterviewNote;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * 面談メモの本文を消す（ExecPlan 029 U3。access-control-and-roles.md「6.11」）。行は残し、消した人と日時を持つ。元には戻せない。
 * 行ってよい人かは、呼ぶ側が先に確かめる（InterviewNotePolicy::erase）
 *
 * 面談メモの行をロックして読み直し、もう消してあれば、最初に消した人と日時を変えずに InterviewNoteAlreadyErasedException を投げる
 */
final class EraseInterviewNote
{
    /**
     * @throws InterviewNoteAlreadyErasedException
     */
    public function handle(User $actor, InterviewNote $note): void
    {
        DB::transaction(function () use ($actor, $note): void {
            $current = InterviewNote::query()->whereKey($note->id)->lockForUpdate()->firstOrFail(['id', 'erased_at']);

            if ($current->isErased()) {
                throw InterviewNoteAlreadyErasedException::make();
            }

            // 本文を読んでいないので、変わったかを比べず、必ず空にする
            InterviewNote::query()->whereKey($current->id)->update(['content' => null, 'erased_by_user_id' => $actor->id, 'erased_at' => now()]);
        });
    }
}
