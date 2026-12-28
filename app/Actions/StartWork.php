<?php

namespace App\Actions;

use App\Exceptions\WorkRecordRuleViolationException;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\WorkRecord;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * 作業開始を記録する（ExecPlan 013 U2。work-record-and-report-design.md「3.1」「3.2」、open-questions.md「7.15」）。
 * 今日（日本時間）の新しい区間を、開始の時刻（秒を捨てた分）と終了なし（作業中）で作る。記録済みの区間は変えない
 *
 * 判定の順（どれかに当たれば、何も変えずに WorkRecordRuleViolationException を投げる）:
 * 1. 本人の、エンジニアが当事者の組み合わせの契約でない（WorkRecordRules::NOT_OWN）
 * 2. 今日が契約の期間の外（project-contract-lifecycle.md「6.1」〜「6.3」。新しい記録は足さない）
 * 3. 今月の稼働報告が提出済みか確認済み（WorkRecordRules::assertMonthNotFixed）
 * 4. その契約の今日の区間が作業中（2回押し。区間は1件のまま）
 * 5. 別の契約の今日の区間が作業中（前日以前の作業中の区間は数えない）
 * 6. その契約の今日の区間に、今より後に終わるものがある（WorkRecordRules::assertNoOverlap）
 *
 * 作業終了の後の再開、前日の作業中の区間があるときも、新しい区間を作る。ロックと時刻の扱いは WorkRecordRules
 */
final class StartWork
{
    /**
     * 今日が契約の期間の外のときの文
     */
    public const OUT_OF_PERIOD = '今日は契約の期間の外なので、作業開始を記録できません。';

    /**
     * その契約の今日の区間が作業中のときの文（2回押しの2つ目もこの文になる。1つ目は記録済み）
     */
    public const IN_PROGRESS = '作業中です。作業開始は記録済みなので、今日の稼働記録で開始の時刻を確かめてください。';

    /**
     * 別の契約の今日の区間が作業中のときの文
     */
    public const OTHER_IN_PROGRESS = '別の契約で作業中です。先に作業終了を記録してください。';

    /**
     * @param  CarbonImmutable  $now  呼ぶ側が受け付けた時点で1回だけ求めた今の時刻
     * @return WorkRecord 作った区間
     *
     * @throws WorkRecordRuleViolationException 規則に反した
     */
    public function handle(Engineer $engineer, Contract $contract, CarbonImmutable $now): WorkRecord
    {
        [$day, $time] = WorkRecordRules::dayAndMinute($now);

        return DB::transaction(function () use ($engineer, $contract, $now, $day, $time): WorkRecord {
            $current = WorkRecordRules::lockAndLoadOwnContract($engineer, $contract->id);

            if (! $current->coversDay($day)) {
                throw new WorkRecordRuleViolationException(self::OUT_OF_PERIOD);
            }

            WorkRecordRules::assertMonthNotFixed($current->id, $day);

            $open = WorkRecord::query()->ofEngineer($engineer)->onDay($day)->inProgress()
                ->first(['work_records.id', 'work_records.contract_id']);

            if ($open !== null) {
                throw new WorkRecordRuleViolationException($open->contract_id === $current->id ? self::IN_PROGRESS : self::OTHER_IN_PROGRESS);
            }

            WorkRecordRules::assertNoOverlap($current->id, $day, $time, null, $now);

            $record = new WorkRecord;
            $record->contract_id = $current->id;
            $record->work_date = ContractRules::attribute($day);
            $record->start_time = $time;
            $record->end_time = null;
            $record->save();

            return $record;
        });
    }
}
