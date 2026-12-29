<?php

namespace App\Actions;

use App\Enums\WorkReportEventType;
use App\Enums\WorkReportStatus;
use App\Exceptions\WorkRecordRuleViolationException;
use App\Exceptions\WorkReportOutOfPeriodException;
use App\Models\Contract;
use App\Models\User;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * 提出済みの稼働報告を確認済みにして、履歴を1件残す（ExecPlan 017 U1。work-record-and-report-design.md「5.3」「5.5」、open-questions.md「2.3」）。
 * 行ってよい人かは、呼ぶ側が先に確かめる（WorkReportPolicy::review）
 *
 * 判定の順（どれかに当たれば、何も変えずに WorkRecordRuleViolationException を投げる）:
 * 1. 提出済みでない
 * 2. 画面を開いた時点の報告（WorkReportRules::openedKey()）と違う
 * 3. 月の全部が契約の期間の外か、契約の期間外の記録がある（WorkReportOutOfPeriodException。確定した月に掛かる契約は変えられなくなるので、先に直す）
 *
 * ロックの扱いは WorkReportRules
 */
final class ConfirmWorkReport
{
    /**
     * 契約の期間に合わないときの文。月の全部が期間の外でも、期間外の記録があるだけでも同じにする。分けると、現場指定のファイルで出した報告に
     * 稼働記録があるかが、クライアント担当者に伝わる（work-record-and-report-design.md「7」）。どの記録かも入れない（WorkReportOutOfPeriodException）
     */
    public const OUT_OF_PERIOD = 'この稼働報告は、対象月か稼働記録が契約の期間の外にあるので、確認できません。差し戻すと、エンジニアが見直せます。';

    /**
     * @param  WorkReport  $report  契約を読んだもの（読み直すので、渡された値は古くてもよい）
     * @param  string  $openedKey  画面を開いた時点の報告（WorkReportRules::openedKey()）
     * @param  CarbonImmutable  $now  呼ぶ側が受け付けた時点で1回だけ求めた今の時刻
     *
     * @throws WorkRecordRuleViolationException 規則に反した
     */
    public function handle(User $actor, WorkReport $report, string $openedKey, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($actor, $report, $openedKey, $now): void {
            $current = WorkReportRules::lockAndReload($report);

            if (! self::isConfirmable($current->status)) {
                throw new WorkRecordRuleViolationException("この稼働報告は{$current->status->label()}なので、確認できません。今の状態を確かめてください。");
            }

            WorkReportRules::assertOpened($current, $openedKey);

            $contract = $current->contract ?? throw new LogicException("稼働報告 {$current->id} の契約が無い");

            if (self::isOutOfPeriod($contract, $current->target_month)) {
                throw new WorkReportOutOfPeriodException(self::OUT_OF_PERIOD, self::recordsOutOfPeriod($contract, $current->target_month));
            }

            WorkReportRules::transition($current, WorkReportStatus::Confirmed, WorkReportEventType::Confirmed, $actor, null, $now);
        });
    }

    /**
     * 確認できる状態か。画面が確認のボタンを出すかも、これで決める
     */
    public static function isConfirmable(WorkReportStatus $status): bool
    {
        return $status === WorkReportStatus::Submitted;
    }

    /**
     * 契約の期間に合わず、確認できない月か（月の全部が期間の外か、期間外の記録がある）。画面と操作が同じもので決める
     *
     * @param  Contract  $contract  期間を読んだもの
     */
    public static function isOutOfPeriod(Contract $contract, CarbonInterface $month): bool
    {
        return self::isMonthOutOfPeriod($contract, $month) || self::recordsOutOfPeriod($contract, $month)->isNotEmpty();
    }

    /**
     * 月の全部が契約の期間の外か（途中終了などで外れた月）。稼働記録の無い、現場指定のファイルの報告は、記録では見つからない（ExecPlan 022 U4）
     *
     * @param  Contract  $contract  期間を読んだもの
     */
    public static function isMonthOutOfPeriod(Contract $contract, CarbonInterface $month): bool
    {
        $day = ContractRules::date($month);

        return $day->endOfMonth()->toDateString() < $contract->start_date->toDateString()
            || $day->startOfMonth()->toDateString() > $contract->end_date->toDateString();
    }

    /**
     * 契約のその月の記録のうち、契約の期間外のもの（途中終了などで外れたもの）を、日付と開始の順に読む。画面と操作が同じものを読む
     *
     * @param  Contract  $contract  期間を読んだもの
     * @return Collection<int, WorkRecord>
     */
    public static function recordsOutOfPeriod(Contract $contract, CarbonInterface $month): Collection
    {
        return WorkRecord::query()
            ->select(['id', 'contract_id', 'work_date', 'start_time', 'end_time'])
            ->where('contract_id', $contract->id)
            ->inMonth(ContractRules::date($month))
            ->where(fn (Builder $outside) => $outside
                ->where('work_date', '<', $contract->start_date->toDateString())
                ->orWhere('work_date', '>', $contract->end_date->toDateString()))
            ->orderBy('work_date')
            ->inStartOrder()
            ->get()
            ->toBase();
    }
}
