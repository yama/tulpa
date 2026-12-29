<?php

namespace App\Actions;

use App\Exceptions\WorkRecordRuleViolationException;
use App\Models\Engineer;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * 契約の1か月分の稼働を、月次稼働報告として提出する（ExecPlan 016 U1。work-record-and-report-design.md「5.3」「5.4」、open-questions.md「2.2」「7.17」）。
 * 合計（分）と提出日時を入れた報告の行を、提出済みで1件作り、提出の履歴を1件残す（ExecPlan 017 U1）。
 * 差し戻された月の再提出も、同じ検査でこの操作が行い、行を作る代わりに、合計と提出日時を入れ直して提出済みにする（同 U2。同「5.5」）
 *
 * 判定の順（どれかに当たれば、何も変えずに WorkRecordRuleViolationException を投げる）:
 * 1. 本人の、エンジニアが当事者の組み合わせの契約でない（WorkRecordRules::NOT_OWN）
 * 2. 報告がもう提出済みか確認済み・記録が1件も無い・作業終了の無い記録が残る・時間の重なる記録が残る（rejection()。重なりは同「3.7」、open-questions.md「2.6」）
 * 3. 画面を開いた時点の記録と報告（openedKey()）と違う。提出すると直せないので、見ていない内容を固定しない
 *
 * 現場指定のファイルでの提出は SubmitWorkReportWithFile（ExecPlan 022）。月の途中か、記録が契約の期間内かは見ない（期間外は確定のときに見る。同「5.3」）。ロックの扱いは WorkRecordRules
 */
final class SubmitWorkReport
{
    /**
     * 報告がもう提出済みか確認済みのときの文（2回押しの2つ目もこの文になる。1つ目は提出済み）
     */
    public const ALREADY_SUBMITTED = 'この月の稼働報告は、すでに提出されています。状態と合計を確かめてください。';

    /**
     * 記録が1件も無いときの文
     */
    public const NO_RECORDS = 'この月には稼働記録が無いので、稼働報告を提出できません。';

    /**
     * 作業終了の無い記録が残るときの文（どの記録かは画面が示す）
     */
    public const NOT_ENDED = '作業終了の無い記録があるので、稼働報告を提出できません。作業終了を入れてから提出してください。';

    /**
     * 同じ日に時間の重なる記録が残るときの文（どの記録かは画面が示す）
     */
    public const OVERLAPPING = '同じ日に時間の重なる稼働記録があるので、稼働報告を提出できません。重ならない時刻に直してから提出してください。';

    /**
     * 画面を開いた後に、その月の記録が変わっていたときの文（記録は同じで、報告だけが変わっていたときは WorkReportRules::STALE）
     */
    public const STALE = '画面を開いた後に、この月の稼働記録が変わっています。今の内容を確かめて、もう一度提出してください。';

    /**
     * @param  CarbonImmutable  $month  対象月の中の日付
     * @param  string  $openedKey  画面を開いた時点の記録と報告（openedKey()）
     * @param  CarbonImmutable  $now  呼ぶ側が受け付けた時点で1回だけ求めた今の時刻
     *
     * @throws WorkRecordRuleViolationException 規則に反した
     */
    public function handle(Engineer $engineer, int $contractId, CarbonImmutable $month, string $openedKey, CarbonImmutable $now): WorkReport
    {
        return DB::transaction(function () use ($engineer, $contractId, $month, $openedKey, $now): WorkReport {
            $contract = WorkRecordRules::lockAndLoadOwnContract($engineer, $contractId);
            $records = self::records($contract->id, $month);
            $report = self::report($contract->id, $month);
            $rejection = self::rejection($report, $records);

            if ($rejection !== null) {
                throw new WorkRecordRuleViolationException($rejection);
            }

            self::assertOpened($openedKey, $records, $report);
            $minutes = WorkRecordRules::totalMinutes($records);

            if ($minutes < 0) {
                throw new LogicException("契約 {$contract->id} の {$month->format('Y-m')} の合計が負になる（作業終了が作業開始より前の区間がある）");
            }

            return WorkReportRules::saveSubmission($report, $contract, $month, $minutes, null, $engineer, $now);
        });
    }

    /**
     * 契約の月の報告（無ければ null）を、最後の履歴の id（openedKey() が使う）と、今の提出のファイルの id と一緒に読む。画面と操作が同じものを読む
     */
    public static function report(int $contractId, CarbonImmutable $month): ?WorkReport
    {
        return WorkReport::query()
            ->withLatestEventId()
            ->addSelect('work_reports.work_report_file_id')
            ->where('contract_id', $contractId)
            ->forMonth($month)
            ->first();
    }

    /**
     * 契約の月の記録を、最後の修正履歴の id と一緒に、日付と開始の順に読む。画面と操作が同じものを読む
     *
     * @return Collection<int, WorkRecord>
     */
    public static function records(int $contractId, CarbonImmutable $month): Collection
    {
        return WorkRecord::query()
            ->select(['id', 'contract_id', 'work_date', 'start_time', 'end_time'])
            ->withMax('revisions', 'id')
            ->where('contract_id', $contractId)
            ->inMonth($month)
            ->orderBy('work_date')
            ->inStartOrder()
            ->get()
            ->toBase();
    }

    /**
     * 提出できない理由（提出できるなら null）。画面が提出のボタンを出すかも、これで決める
     *
     * @param  Collection<int, WorkRecord>  $records  records() で読んだもの
     */
    public static function rejection(?WorkReport $report, Collection $records): ?string
    {
        return match (true) {
            $report !== null && $report->status->isFixed() => self::ALREADY_SUBMITTED,
            $records->isEmpty() => self::NO_RECORDS,
            default => self::recordsRejection($records),
        };
    }

    /**
     * その月に残る記録が、提出を止める理由（止めないなら null）。現場指定のファイルでの提出も同じ規則で止める（work-record-and-report-design.md「7」）
     *
     * @param  Collection<int, WorkRecord>  $records  records() で読んだもの
     */
    public static function recordsRejection(Collection $records): ?string
    {
        return match (true) {
            $records->contains(fn (WorkRecord $record): bool => $record->isInProgress()) => self::NOT_ENDED,
            WorkRecordRules::overlapping($records)->isNotEmpty() => self::OVERLAPPING,
            default => null,
        };
    }

    /**
     * 画面を開いた時点から、記録と報告が変わっていないか確かめる
     *
     * @param  Collection<int, WorkRecord>  $records  records() で読んだもの
     * @param  WorkReport|null  $report  report() で読んだもの
     *
     * @throws WorkRecordRuleViolationException 変わっている
     */
    public static function assertOpened(string $openedKey, Collection $records, ?WorkReport $report): void
    {
        if ($openedKey !== self::openedKey($records, $report)) {
            throw new WorkRecordRuleViolationException(str_starts_with($openedKey, self::openedKey($records)) ? WorkReportRules::STALE : self::STALE);
        }
    }

    /**
     * 画面を開いた時点の記録と報告を表す文字列。記録の部分の後ろに、報告があれば WorkReportRules::openedKey() を続ける（その間に再提出と
     * 差戻しがあったことも見分ける。記録の部分だけが同じなら、変わったのは報告と分かる）。記録の部分は、記録ごとの id・最後の修正履歴の id・今の値から作るので、記録の増減と、直した後に元の値へ
     * 戻ったことも見分ける（CorrectWorkRecord::openedKey と同じ考え方。1か月分は長いのでハッシュにする）
     *
     * @param  Collection<int, WorkRecord>  $records  records() で読んだもの
     * @param  WorkReport|null  $report  report() で読んだもの
     */
    public static function openedKey(Collection $records, ?WorkReport $report = null): string
    {
        return hash('sha256', json_encode($records->map(fn (WorkRecord $record): array => [
            $record->id,
            $record->getAttribute('revisions_max_id'),
            $record->work_date->toDateString(),
            $record->start_time,
            $record->end_time,
        ])->values()->all(), JSON_THROW_ON_ERROR)).($report === null ? '' : ' '.WorkReportRules::openedKey($report));
    }
}
