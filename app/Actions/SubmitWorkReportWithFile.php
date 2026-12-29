<?php

namespace App\Actions;

use App\Exceptions\WorkRecordRuleViolationException;
use App\Exceptions\WorkReportFileNotStoredException;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use App\Models\WorkReportFile;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 契約の1か月分の稼働報告を、現場指定のファイルと、手で入れた合計で提出する（ExecPlan 022 U1。work-record-and-report-design.md「7」、open-questions.md「2.7」）。
 * 稼働記録の和での提出（SubmitWorkReport）と同じく、報告を提出済みにして履歴を1件残し、どちらもファイルを指す。稼働記録は変えない
 * 差し戻された月では、前の提出がファイルなら、ファイルを渡さずに合計だけを直して出し直せる（同 U4）。差し替えても、前のファイルは消さない
 *
 * 判定の順（どれかに当たれば、何も変えず、ファイルも保存せずに WorkRecordRuleViolationException を投げる）:
 * 1. 本人の、エンジニアが当事者の組み合わせの契約でない（WorkRecordRules::NOT_OWN）
 * 2. 報告がもう提出済みか確認済み・その月の今日までに契約の期間に入る日が無い・作業終了の無い記録が残る・時間の重なる記録が残る（rejection()。記録は1件も無くてよい）
 * 3. 合計が1分より短いか、その月の日数 × 24時間より長い
 * 4. 画面を開いた時点の記録と報告（SubmitWorkReport::openedKey()）と違う
 * 5. ファイルを渡さず、前の提出もファイルでない
 *
 * 合計が稼働記録の和と違っても止めない。ファイルは、検査を通った後に、行を書く前に保存する。行を書けなければ消すので、残りうるのは、
 * 途中で止まったときと確定（COMMIT）に失敗したときの、どの行からも指されないファイルだけ（hosting-and-operations-constraints.md「3.3」）。ロックの扱いは WorkReportRules
 */
final class SubmitWorkReportWithFile
{
    /**
     * その月の今日までの日のうち、契約の期間に入る日が1日も無いときの文
     */
    public const NO_DAY_IN_PERIOD = 'この月には、今日までに契約の期間に入る日が無いので、稼働報告を提出できません。';

    /**
     * ファイルを渡さず、前の提出もファイルでないときの文
     */
    public const NO_FILE = '現場指定のファイルを選んでください。';

    /**
     * @param  CarbonImmutable  $month  対象月の中の日付
     * @param  WorkReportUpload|null  $upload  送られたファイル。null なら、差し戻された報告の前の提出のファイルをそのまま使う
     * @param  int  $minutes  手で入れた合計（分）
     * @param  string  $openedKey  画面を開いた時点の記録と報告（SubmitWorkReport::openedKey()）
     * @param  CarbonImmutable  $now  呼ぶ側が受け付けた時点で1回だけ求めた今の時刻
     *
     * @throws WorkRecordRuleViolationException 規則に反した
     * @throws WorkReportFileNotStoredException ファイルを保存できなかった
     */
    public function handle(Engineer $engineer, int $contractId, CarbonImmutable $month, ?WorkReportUpload $upload, int $minutes, string $openedKey, CarbonImmutable $now): WorkReport
    {
        /** @var WorkReportFile|null $stored この提出で保存した後に、まだ消していないもの（前の提出のファイルは入れない。失敗しても消さない） */
        $stored = null;

        try {
            return DB::transaction(function () use ($engineer, $contractId, $month, $upload, $minutes, $openedKey, $now, &$stored): WorkReport {
                $contract = WorkRecordRules::lockAndLoadOwnContract($engineer, $contractId);
                $records = SubmitWorkReport::records($contract->id, $month);
                $report = SubmitWorkReport::report($contract->id, $month);
                $rejection = self::rejection($contract, $month, $report, $records, WorkRecordRules::dayAndMinute($now)[0]);

                if ($rejection !== null) {
                    throw new WorkRecordRuleViolationException($rejection);
                }

                if ($minutes < 1 || $minutes > self::maxHours($month) * 60) {
                    throw new WorkRecordRuleViolationException('報告の合計は、0時間1分から'.self::maxHours($month).'時間0分までで入れてください。');
                }

                SubmitWorkReport::assertOpened($openedKey, $records, $report);
                $file = $upload === null ? self::previousFile($report) : $stored = $upload->store();

                try {
                    $stored?->save();

                    return WorkReportRules::saveSubmission($report, $contract, $month, $minutes, $file, $engineer, $now);
                } catch (Throwable $exception) {
                    if ($stored !== null) {
                        WorkReportUpload::discard($stored);
                        $stored = null;
                    }

                    throw $exception;
                }
            });
        } catch (Throwable $exception) {
            // ここにファイルが残っているのは、行を書き終えて、確定（COMMIT）の所で失敗したとき。DB の側では確定していることがあるので消さず、場所だけを残す
            if ($stored !== null) {
                Log::error('稼働報告の確定に失敗した。このファイルを指す行が無ければ、ファイルは消してよい', ['path' => $stored->path]);
            }

            throw $exception;
        }
    }

    /**
     * 差し戻された報告の、前の提出のファイル
     *
     * @param  WorkReport|null  $report  SubmitWorkReport::report() で読んだもの
     *
     * @throws WorkRecordRuleViolationException 前の提出がファイルでない
     */
    private static function previousFile(?WorkReport $report): WorkReportFile
    {
        $id = $report->work_report_file_id ?? throw new WorkRecordRuleViolationException(self::NO_FILE);

        return WorkReportFile::query()->findOrFail($id, ['id']);
    }

    /**
     * ファイルでは提出できない理由（提出できるなら null）。画面が入力欄を出すかも、これで決める
     *
     * @param  Contract  $contract  期間を読んだもの
     * @param  Collection<int, WorkRecord>  $records  SubmitWorkReport::records() で読んだもの
     * @param  CarbonImmutable  $today  日本時間の今日
     */
    public static function rejection(Contract $contract, CarbonImmutable $month, ?WorkReport $report, Collection $records, CarbonImmutable $today): ?string
    {
        return match (true) {
            $report !== null && $report->status->isFixed() => SubmitWorkReport::ALREADY_SUBMITTED,
            ! self::hasDayInPeriod($contract, $month, $today) => self::NO_DAY_IN_PERIOD,
            default => SubmitWorkReport::recordsRejection($records),
        };
    }

    /**
     * 今日までの日のうち、契約の期間に入る日がある月（各月の1日。新しい順）
     *
     * @param  Contract  $contract  期間を読んだもの
     * @return list<CarbonImmutable>
     */
    public static function months(Contract $contract, CarbonImmutable $today): array
    {
        $months = [];
        for ($month = $today->min(ContractRules::date($contract->end_date))->startOfMonth(); self::hasDayInPeriod($contract, $month, $today); $month = $month->subMonth()) {
            $months[] = $month;
        }

        return $months;
    }

    /**
     * その月の合計の上限（時間）。その月の日数 × 24時間
     */
    public static function maxHours(CarbonImmutable $month): int
    {
        return $month->daysInMonth * 24;
    }

    private static function hasDayInPeriod(Contract $contract, CarbonImmutable $month, CarbonImmutable $today): bool
    {
        $first = max($month->startOfMonth()->toDateString(), $contract->start_date->toDateString());
        $last = min($month->endOfMonth()->toDateString(), $contract->end_date->toDateString(), $today->toDateString());

        return $first <= $last;
    }
}
