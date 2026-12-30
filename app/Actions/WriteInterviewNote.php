<?php

namespace App\Actions;

use App\Enums\InterviewNoteAudience;
use App\Exceptions\InterviewNoteNotSavedException;
use App\Models\EngineerLead;
use App\Models\InterviewNote;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * 見込みエンジニアの面談メモを1件書く（ExecPlan 029 U3。access-control-and-roles.md「6.11」）。状態・面談の記録・正式登録によらず書ける。
 * 行ってよい人かは、呼ぶ側が先に確かめる（InterviewNotePolicy::create）
 *
 * - 書いた人・日時・見せる相手は、送られた値でなくここで決める
 * - 見込みの行をロックしてから足す。先に見込みが消されていれば 404（外部キーの例外にしない）
 * - 本文は、例外の文・元の例外・トレースの引数に残さない
 */
final class WriteInterviewNote
{
    /**
     * @throws InterviewNoteNotSavedException
     */
    public function handle(User $author, EngineerLead $lead, #[SensitiveParameter] string $content): void
    {
        DB::transaction(function () use ($author, $lead, $content): void {
            $current = EngineerLead::query()->whereKey($lead->id)->lockForUpdate()->firstOrFail(['id']);

            try {
                (new InterviewNote)->forceFill([
                    'engineer_lead_id' => $current->id,
                    'author_user_id' => $author->id,
                    'audience' => InterviewNoteAudience::Internal,
                    'content' => $content,
                    'logged_at' => now(),
                ])->save();
            } catch (QueryException $exception) {
                throw InterviewNoteNotSavedException::from($exception);
            }
        });
    }
}
