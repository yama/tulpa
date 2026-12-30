<?php

namespace App\Actions;

use App\Exceptions\EngineerLeadNotSavedException;
use App\Exceptions\EngineerLeadRecordChangedException;
use App\Models\EngineerLead;
use App\View\EngineerLeadDisplay;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * 見込みエンジニアの初回面談の、候補日時（自由記述）と確定日時を記録する・直す・空に戻す（ExecPlan 029 U2。access-control-and-roles.md「6.11」）。
 * 1人につき1件で、前の値は残さない。状態にも正式登録にもよらない。行ってよい人かは、呼ぶ側が先に確かめる（EngineerLeadPolicy::update）
 *
 * - 見込みの行をロックして読み直し、画面を開いた時点の記録（openedKey()）と違えば、上書きしない
 * - 候補日時は、例外の文・元の例外・トレースの引数に残さない
 */
final class SaveInterviewSchedule
{
    /**
     * @throws EngineerLeadRecordChangedException
     * @throws EngineerLeadNotSavedException
     */
    public function handle(EngineerLead $lead, string $openedKey, #[SensitiveParameter] ?string $candidates, #[SensitiveParameter] ?CarbonInterface $scheduledAt): void
    {
        DB::transaction(function () use ($lead, $openedKey, $candidates, $scheduledAt): void {
            $current = EngineerLead::query()->whereKey($lead->id)->lockForUpdate()->firstOrFail(['id', 'interview_candidates', 'interview_scheduled_at']);

            if (self::openedKey($current) !== $openedKey) {
                throw EngineerLeadRecordChangedException::under(EngineerLeadDisplay::INTERVIEW, wasOpenedKeySent: $openedKey !== '');
            }

            try {
                $current->forceFill(['interview_candidates' => $candidates, 'interview_scheduled_at' => $scheduledAt])->save();
            } catch (QueryException $exception) {
                throw EngineerLeadNotSavedException::from($exception);
            }
        });
    }

    /**
     * 今の記録を表す文字列。画面が隠し欄に入れて送る。自由記述を欄に写さないよう、ハッシュにする
     */
    public static function openedKey(EngineerLead $lead): string
    {
        return hash('sha256', $lead->interview_scheduled_at?->format('Y-m-d H:i:s').'|'.$lead->interview_candidates);
    }
}
