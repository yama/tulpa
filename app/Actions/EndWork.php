<?php

namespace App\Actions;

use App\Exceptions\WorkRecordRuleViolationException;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\WorkRecord;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * 作業終了を記録する（ExecPlan 013 U2。work-record-and-report-design.md「3.1」「3.2」、open-questions.md「7.15」）。
 * その契約の今日（日本時間）の作業中の区間に、終了の時刻（秒を捨てた分）を入れる。ほかの列と、記録済みの区間は変えない
 *
 * - 契約の期間は見ない。途中終了・条件の変更で今日が期間外になった契約の作業中の区間も閉じられる（新しい記録の追加ではない）
 * - 前日以前の作業中の区間は閉じない（日跨ぎは扱わない）
 * - 閉じた区間がほかの区間と時間が重なっても閉じる。閉じられないと、ほかの契約の作業開始も止まる（同「3.7」）
 * - 終了の時刻は開始の時刻より前にしない。受け付けた時刻が開始の分より前（受け付けた順とロックを取った順が違ったとき）なら、
 *   開始と同じ分にする（0分の区間。ExecPlan 013 の Decision Log）
 *
 * 判定の順（どれかに当たれば、何も変えずに WorkRecordRuleViolationException を投げる）:
 * 1. 本人の、エンジニアが当事者の組み合わせの契約でない（WorkRecordRules::NOT_OWN）
 * 2. その契約の今日の作業中の区間が無い（2回押しの2つ目と、期間外で作業中の区間が無い契約も同じ文）
 * 3. 今月の稼働報告が提出済みか確認済み（WorkRecordRules::assertMonthNotFixed）
 *
 * ロックと時刻の扱いは WorkRecordRules
 */
final class EndWork
{
    /**
     * その契約の今日の作業中の区間が無いときの文（2回押しの2つ目もこの文になる。1つ目は記録済み）。
     * 期間外の契約は、閉じるとホームから消えるので、「今日の稼働記録で確かめる」とは案内しない
     */
    public const NOT_STARTED = '作業開始の記録がありません。作業終了を記録済みなら、もう一度押す必要はありません。';

    /**
     * @param  CarbonImmutable  $now  呼ぶ側が受け付けた時点で1回だけ求めた今の時刻
     * @return WorkRecord 終了の時刻を入れた区間
     *
     * @throws WorkRecordRuleViolationException 規則に反した
     */
    public function handle(Engineer $engineer, Contract $contract, CarbonImmutable $now): WorkRecord
    {
        [$day, $time] = WorkRecordRules::dayAndMinute($now);

        return DB::transaction(function () use ($engineer, $contract, $day, $time): WorkRecord {
            $current = WorkRecordRules::lockAndLoadOwnContract($engineer, $contract->id);

            $open = $current->workRecords()->onDay($day)->inProgress()->inStartOrder()->first();

            if ($open === null) {
                throw new WorkRecordRuleViolationException(self::NOT_STARTED);
            }

            WorkRecordRules::assertMonthNotFixed($current->id, $day);

            $open->end_time = max($open->start_time, $time);
            $open->save();

            return $open;
        });
    }
}
