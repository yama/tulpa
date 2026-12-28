<?php

namespace App\Actions;

use App\Exceptions\WorkRecordRuleViolationException;
use App\Models\Engineer;
use App\Models\WorkRecord;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * 終わった区間を手動入力で1件足す（ExecPlan 015 U1。work-record-and-report-design.md「3.6」、open-questions.md「2.1」「7.16」）。
 * 記録済みの区間は変えない
 *
 * 判定の順（どれかに当たれば、何も変えずに WorkRecordRuleViolationException を投げる）:
 * 1. 作業終了が作業開始より前（同じ時刻は 0 分の区間として通す）、または今より後（WorkRecordRules::assertFinishedSegment）
 * 2. 本人の、エンジニアが当事者の組み合わせの契約でない（無い契約も同じ文。WorkRecordRules::NOT_OWN）
 * 3. 日付が契約の期間の外（契約が今日終わっているかは見ない）
 * 4. その月の稼働報告が提出済みか確認済み（WorkRecordRules::assertMonthNotFixed）
 * 5. 契約・日付・作業開始・作業終了がすべて同じ区間がある（2回押し）
 * 6. 同じ契約の同じ日の区間と時間が重なる（WorkRecordRules::assertNoOverlap）
 *
 * ロックと時刻の扱いは WorkRecordRules
 */
final class AddWorkRecord
{
    /**
     * 日付が契約の期間の外のときの文（日付か契約を直す CorrectWorkRecord も使う）
     */
    public const OUT_OF_PERIOD = '日付が契約の期間の外です。契約の期間内の日付にしてください。';

    /**
     * まったく同じ区間があるときの文（2回押しの2つ目もこの文になる。1つ目は記録済み）
     */
    public const DUPLICATE = '同じ契約・日付・作業開始・作業終了の稼働記録がすでにあります。「稼働」の画面で確かめてください。';

    /**
     * @param  int  $contractId  送られた契約の id（本人の契約かは、ここで確かめる）
     * @param  string  $startTime  日本時間の作業開始（'H:i:00'）
     * @param  string  $endTime  日本時間の作業終了（'H:i:00'）
     * @param  CarbonImmutable  $now  呼ぶ側が受け付けた時点で1回だけ求めた今の時刻
     * @return WorkRecord 作った区間
     *
     * @throws WorkRecordRuleViolationException 規則に反した
     */
    public function handle(Engineer $engineer, int $contractId, CarbonImmutable $workDate, string $startTime, string $endTime, CarbonImmutable $now): WorkRecord
    {
        WorkRecordRules::assertFinishedSegment($workDate, $startTime, $endTime, $now);

        return DB::transaction(function () use ($engineer, $contractId, $workDate, $startTime, $endTime, $now): WorkRecord {
            $contract = WorkRecordRules::lockAndLoadOwnContract($engineer, $contractId);

            if (! $contract->coversDay($workDate)) {
                throw new WorkRecordRuleViolationException(self::OUT_OF_PERIOD);
            }

            WorkRecordRules::assertMonthNotFixed($contract->id, $workDate);

            if ($contract->workRecords()->onDay($workDate)->where('start_time', $startTime)->where('end_time', $endTime)->exists()) {
                throw new WorkRecordRuleViolationException(self::DUPLICATE);
            }

            WorkRecordRules::assertNoOverlap($contract->id, $workDate, $startTime, $endTime, $now);

            $record = new WorkRecord;
            $record->contract_id = $contract->id;
            $record->work_date = ContractRules::attribute($workDate);
            $record->start_time = $startTime;
            $record->end_time = $endTime;
            $record->save();

            return $record;
        });
    }
}
