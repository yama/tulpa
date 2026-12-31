<?php

namespace App\Actions;

use App\Enums\InterviewReminderMode;
use App\Exceptions\InterviewReminderModeNotSavedException;
use App\Models\Engineer;
use App\Models\EngineerLead;
use Illuminate\Support\Facades\DB;

/**
 * 面談のリマインダーの送り方を変える（ExecPlan 038 U3。access-control-and-roles.md「6.20」）。行ってよい人かは、呼ぶ側が先に確かめる
 * （EngineerLeadPolicy::update）
 *
 * - 見込みの行をロックして読み直し、画面を開いた時点の送り方と違えば、上書きしない。リマインダーの確保も同じ行をロックするので、間に割り込まない
 * - 正式登録済みなら変えられない。正式登録は見込みの行を外部キーで参照するので、ロックの間に割り込まない
 */
final class SaveInterviewReminderMode
{
    /**
     * @param  string  $openedKey  画面を開いた時点の送り方（openedKey()。無いか、形が違えば空文字）
     *
     * @throws InterviewReminderModeNotSavedException
     */
    public function handle(EngineerLead $lead, string $openedKey, InterviewReminderMode $mode): void
    {
        DB::transaction(function () use ($lead, $openedKey, $mode): void {
            $current = EngineerLead::query()->whereKey($lead->id)->lockForUpdate()->firstOrFail(['id', 'reminder_mode']);

            if (Engineer::query()->where('engineer_lead_id', $current->id)->exists()) {
                throw InterviewReminderModeNotSavedException::registered();
            }
            if (self::openedKey($current) !== $openedKey) {
                throw InterviewReminderModeNotSavedException::changed($current->reminder_mode, wasOpenedKeySent: $openedKey !== '');
            }

            $current->forceFill(['reminder_mode' => $mode])->save();
        });
    }

    /**
     * 画面を開いた時点の送り方を表す文字列。別の見込みの画面の値を、同じ送り方でも受け付けないよう、見込みの id を含める
     */
    public static function openedKey(EngineerLead $lead): string
    {
        return "{$lead->id}:{$lead->reminder_mode->value}";
    }
}
