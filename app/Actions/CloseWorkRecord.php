<?php

namespace App\Actions;

use App\Exceptions\WorkRecordRuleViolationException;
use App\Models\Engineer;
use App\Models\WorkRecord;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * 作業終了の無い区間に、送られた作業終了だけを入れて閉じる（ExecPlan 015 U2。work-record-and-report-design.md「3.6」、open-questions.md「2.1」）。
 * 今日の区間にも、前日以前の区間にも使える。ほかの列は変えない。記録済みの値を変えないので、理由も履歴も要らない
 *
 * - 契約の期間は見ない。途中終了・条件の変更で期間外になった区間も閉じられる（EndWork と同じ）
 * - 作業終了が既にあるかは、ロックの中で読んだ値で決める。画面を開いた後に記録された作業終了を、理由も履歴も無く書き換えない
 *
 * 判定の順（どれかに当たれば、何も変えずに WorkRecordRuleViolationException を投げる）:
 * 1. 本人の、エンジニアが当事者の組み合わせの契約の区間でない（WorkRecordRules::NOT_OWN）
 * 2. 作業終了が既にある（2回押しの2つ目も同じ文）
 * 3. その月の稼働報告が提出済みか確認済み（WorkRecordRules::assertMonthNotFixed）
 * 4. 作業終了が作業開始より前か、今より後（WorkRecordRules::assertFinishedSegment）
 * 5. 閉じた区間が、同じ契約の同じ日のほかの区間と時間が重なる（WorkRecordRules::assertNoOverlap）
 *
 * ロックと時刻の扱いは WorkRecordRules
 */
final class CloseWorkRecord
{
    /**
     * 作業終了が既にあるときの文（2回押しの2つ目もこの文になる。1つ目は記録済み）
     */
    public const ALREADY_ENDED = 'この区間の作業終了は、すでに記録されています。「稼働」の画面で時刻を確かめてください。';

    /**
     * @param  WorkRecord  $record  閉じる区間（読み直すので、渡された値は古くてもよい）
     * @param  string  $endTime  日本時間の作業終了（'H:i:00'）
     * @param  CarbonImmutable  $now  呼ぶ側が受け付けた時点で1回だけ求めた今の時刻
     * @return WorkRecord 作業終了を入れた区間
     *
     * @throws WorkRecordRuleViolationException 規則に反した
     */
    public function handle(Engineer $engineer, WorkRecord $record, string $endTime, CarbonImmutable $now): WorkRecord
    {
        return DB::transaction(function () use ($engineer, $record, $endTime, $now): WorkRecord {
            $current = WorkRecordRules::lockAndLoadOwnRecord($engineer, $record->id);

            if (! $current->isInProgress()) {
                throw new WorkRecordRuleViolationException(self::ALREADY_ENDED);
            }

            WorkRecordRules::assertMonthNotFixed($current->contract_id, $current->work_date);
            WorkRecordRules::assertFinishedSegment($current->work_date, $current->start_time, $endTime, $now);
            WorkRecordRules::assertNoOverlap($current->contract_id, $current->work_date, $current->start_time, $endTime, $now, $current->id);

            $current->end_time = $endTime;
            $current->save();

            return $current;
        });
    }
}
