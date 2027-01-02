<?php

namespace App\Actions;

use App\Enums\WorkReportEventType;
use App\Enums\WorkReportStatus;
use App\Exceptions\WorkRecordRuleViolationException;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\User;
use App\Models\WorkReport;
use App\Models\WorkReportEvent;
use App\Models\WorkReportFile;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * 稼働報告の操作（SubmitWorkReport・SubmitWorkReportWithFile・ConfirmWorkReport・ReturnWorkReport）が共通で使う、報告の読み直し・古い画面の検査・提出と履歴の保存
 * （ExecPlan 017 U1。work-record-and-report-design.md「5.3」「5.5」）
 *
 * ロックは稼働記録の操作（WorkRecordRules）と同じく、エンジニアの行を先にロックしてから、契約・報告・記録をロックを取らずに読む。
 * 確認・差戻し・提出・記録の操作が並行しても1つずつ通るので、確定した合計と記録の和がずれない。操作は外側のトランザクションから呼ばない
 */
final class WorkReportRules
{
    /**
     * 画面を開いた後に、差戻しや再提出があったときの文
     */
    public const STALE = '画面を開いた後に、この稼働報告が変わっています。今の内容を確かめて、もう一度操作してください。';

    /**
     * 月の合計に、提出で残した合計（total_minutes）を使う報告か。使わない報告（差戻しの間で、現場指定のファイルの無いもの）の合計は、今の記録の和
     * （work-record-and-report-design.md「7」）。画面（WorkReportDisplay::total）と、書き出しの CSV（ExportCatalog）が使う
     */
    public static function showsSubmittedTotal(WorkReportStatus $status, bool $hasFile): bool
    {
        return $status->isFixed() || $hasFile;
    }

    /**
     * エンジニアの行をロックしてから、契約と報告を読み直す（トランザクションの中で呼ぶ）。返す報告は、契約の期間と openedKey() の値を読んである
     *
     * @param  WorkReport  $report  契約（engineer_id）を読んだもの。ほかの値は古くてもよい
     *
     * @throws WorkRecordRuleViolationException 読み込んだ後に契約のエンジニアが替わった（ロックした行が違う）
     */
    public static function lockAndReload(WorkReport $report): WorkReport
    {
        $engineerId = $report->contract->engineer_id ?? throw new LogicException("稼働報告 {$report->id} の契約を読んでいない");
        ContractRules::lockEngineer($engineerId);

        $contract = Contract::query()->whereKey($report->contract_id)->firstOrFail(['id', 'engineer_id', 'start_date', 'end_date']);

        if ($contract->engineer_id !== $engineerId) {
            throw new WorkRecordRuleViolationException(self::STALE);
        }

        return WorkReport::query()->withLatestEventId()->whereKey($report->id)->firstOrFail()->setRelation('contract', $contract);
    }

    /**
     * 画面を開いた時点の報告を表す文字列。提出・差戻し・確認のたびに履歴が1件増えるので、最後の履歴の id で、
     * 同じ状態・同じ合計へ戻ったこと（差戻しの後の再提出）も見分ける。履歴の無い報告（履歴の表より前の行）は 0
     *
     * @param  WorkReport  $report  WorkReport::withLatestEventId で読んだもの
     */
    public static function openedKey(WorkReport $report): string
    {
        $latest = $report->getAttribute('events_max_id');

        return $report->id.'-'.(is_numeric($latest) ? (int) $latest : 0);
    }

    /**
     * 画面を開いた時点から、報告が変わっていないか確かめる
     *
     * @throws WorkRecordRuleViolationException 変わっている
     */
    public static function assertOpened(WorkReport $current, string $openedKey): void
    {
        if ($openedKey !== self::openedKey($current)) {
            throw new WorkRecordRuleViolationException(self::STALE);
        }
    }

    /**
     * 提出を保存する。報告が無ければ作り、差し戻された報告なら合計・提出日時・ファイルを入れ直して提出済みにし、履歴を1件残す
     *
     * @param  WorkReport|null  $report  SubmitWorkReport::report() で読んだもの
     * @param  int<0, max>  $minutes  合計（分）
     * @param  WorkReportFile|null  $file  提出に使う現場指定のファイル（保存済みの行）。稼働記録の和での提出なら null
     */
    public static function saveSubmission(?WorkReport $report, Contract $contract, CarbonImmutable $month, int $minutes, ?WorkReportFile $file, Engineer $engineer, CarbonImmutable $now): WorkReport
    {
        $report ??= new WorkReport;
        $report->contract_id = $contract->id;
        $report->target_month = ContractRules::attribute($month->startOfMonth());
        $report->status = WorkReportStatus::Submitted;
        $report->total_minutes = $minutes;
        $report->submitted_at = ContractRules::attribute($now->setTimezone(date_default_timezone_get()));
        $report->work_report_file_id = $file?->id;
        $report->save();

        self::recordEvent($report, WorkReportEventType::Submitted, $engineer->user_id, null, $now, $file);

        return $report;
    }

    /**
     * 報告の状態を変えて、履歴を残す
     */
    public static function transition(WorkReport $current, WorkReportStatus $status, WorkReportEventType $type, User $actor, ?string $comment, CarbonImmutable $now): void
    {
        $current->status = $status;
        $current->save();

        self::recordEvent($current, $type, $actor->id, $comment, $now);
    }

    /**
     * 履歴を1件残す。合計は、そのときの報告の合計
     *
     * @param  int<0, max>  $actorId  行った人のユーザーの id
     * @param  WorkReportFile|null  $file  その提出に使った現場指定のファイル（差戻しと確認には渡さない）
     */
    public static function recordEvent(WorkReport $report, WorkReportEventType $type, int $actorId, ?string $comment, CarbonImmutable $now, ?WorkReportFile $file = null): void
    {
        $event = new WorkReportEvent;
        $event->work_report_id = $report->id;
        $event->type = $type;
        $event->acted_by_user_id = $actorId;
        $event->total_minutes = $report->total_minutes;
        $event->comment = $comment;
        $event->work_report_file_id = $file?->id;
        $event->occurred_at = ContractRules::attribute($now->setTimezone(date_default_timezone_get()));
        $event->save();
    }
}
