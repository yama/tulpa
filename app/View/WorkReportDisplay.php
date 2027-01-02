<?php

namespace App\View;

use App\Actions\MonthEndProjection;
use App\Actions\WorkRecordRules;
use App\Actions\WorkReportRules;
use App\Enums\WorkReportStatus;
use App\Models\Contract;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use App\Models\WorkReportFile;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use LogicException;

/**
 * 月次稼働報告の画面に出す値（ExecPlan 016 U1）と、ホームの今月の時間（同 U3）。状態・合計・月末見込みの表記と、契約の詳細に並べる月を返す
 */
final class WorkReportDisplay
{
    /** 月末見込みを求められないとき（記録が無い、最後に記録した日までに平日が無いなど）に、時間の代わりに出す文 */
    private const NO_PROJECTION = 'まだ出せません';

    /**
     * 状態の表記。報告の行の無い月は下書き（ビューに status と書くと、Tailwind の走査が daisyUI の同じ名前の部品を拾う。App\View\Notice）
     */
    public static function statusLabel(?WorkReport $report): string
    {
        return ($report === null ? WorkReportStatus::Draft : $report->status)->label();
    }

    /**
     * クライアント担当者の画面での状態の表記。提出済みは、担当者から見た「確認待ち」にする（ExecPlan 017 U1）
     */
    public static function clientStatusLabel(WorkReport $report): string
    {
        return $report->status === WorkReportStatus::Submitted ? '確認待ち' : $report->status->label();
    }

    /**
     * 今の提出の現場指定のファイルを、クライアント担当者が取り出せるかの文（今の提出にファイルが無ければ null）。エンジニア本人とエージェント用の画面が出す
     * （ExecPlan 025 U2。work-record-and-report-design.md「7」）
     *
     * @param  WorkReport|null  $report  work_report_file_id を読んだもの
     */
    public static function clientFileAccess(?WorkReport $report): ?string
    {
        if ($report?->work_report_file_id === null) {
            return null;
        }

        return match ($report->status) {
            WorkReportStatus::Submitted, WorkReportStatus::Confirmed => 'クライアント担当者は、この現場指定のファイルを取り出せます。差戻しになると、取り出せなくなります。',
            WorkReportStatus::Returned => '差戻しの間、クライアント担当者は、この現場指定のファイルを取り出せません。',
            // 行は提出のときに作るので、下書きの報告は無い
            WorkReportStatus::Draft => throw new LogicException("下書きの稼働報告 {$report->id} がファイルを指している"),
        };
    }

    /**
     * 履歴の提出のファイルを、クライアント担当者が今は取り出せないか（差し替える前のファイルと、差戻しの間の今のファイル。ExecPlan 025 U2）
     */
    public static function isHiddenFromClient(WorkReport $report, WorkReportFile $file): bool
    {
        return ! $report->isFileAvailableToClient() || $file->id !== $report->work_report_file_id;
    }

    /**
     * 固まった月の記録を変えられない理由（固まっていなければ null）。画面は、記録を足す・変える入口の代わりにこれを出す
     */
    public static function fixedReason(?WorkReport $report): ?string
    {
        return $report !== null && $report->status->isFixed() ? WorkRecordRules::fixedReason($report) : null;
    }

    /**
     * Contract::withWorkReportIn で読んだ月の、記録を変えられない理由（固まっていなければ null）
     */
    public static function contractFixedReason(Contract $contract): ?string
    {
        return self::fixedReason($contract->workReports->first());
    }

    /**
     * 月の合計の表記。固まった月と、前の提出が現場指定のファイルの差し戻された月は、提出で残した合計（記録の和に替えると、記録の無い月が 0 分に
     * 見える。work-record-and-report-design.md「7」）。ほかは今の記録の和
     *
     * @param  WorkReport|null  $report  work_report_file_id を読んだもの
     * @param  Collection<int, WorkRecord>  $records  その月の記録
     */
    public static function total(?WorkReport $report, Collection $records): string
    {
        return $report !== null && WorkReportRules::showsSubmittedTotal($report->status, $report->work_report_file_id !== null)
            ? WorkRecordDisplay::duration($report->total_minutes)
            : WorkRecordDisplay::total($records, WorkRecordDisplay::NOT_ENDED);
    }

    /**
     * ホームに出す、契約の今月の時間の文（work-record-and-report-design.md「6.1」）。固まった月は提出で残した合計だけ、ほかは累計と月末見込み。
     * 固まった月の状態は、並べて出す理由の文（contractFixedReason）が示す。作業終了の無い区間を累計に入れないことは、契約ごとには書かず
     * （前の日に残った区間があると分かり、催促に読める）、求め方の文で伝える
     *
     * @param  Contract  $contract  期間と、withWorkReportIn($month) の報告を読んだもの
     * @param  Collection<int, WorkRecord>  $records  その契約の $month の月の区間
     * @return list<string>
     */
    public static function monthTimes(Contract $contract, CarbonInterface $month, Collection $records): array
    {
        $name = WorkRecordDisplay::month($month);
        $report = $contract->workReports->first();

        if ($report !== null && $report->status->isFixed()) {
            return ["{$name}の合計 ".WorkRecordDisplay::duration($report->total_minutes)];
        }

        $projection = MonthEndProjection::minutes($records, $contract->start_date, $contract->end_date);

        return [
            "{$name}の累計 ".WorkRecordDisplay::duration(WorkRecordRules::totalMinutes($records)),
            '月末見込み '.($projection === null ? self::NO_PROJECTION : WorkRecordDisplay::duration($projection)),
        ];
    }

    /**
     * 契約の詳細に並べる月（months()）に使う記録と報告を読み込む（使う列だけ）。渡した契約に読み込んで返す
     */
    public static function loadForMonths(Contract $contract): Contract
    {
        return $contract->load([
            'workRecords' => fn ($query) => $query->select(['id', 'contract_id', 'work_date', 'start_time', 'end_time']),
            'workReports' => fn ($query) => $query->select(['id', 'contract_id', 'target_month', 'status', 'total_minutes', 'work_report_file_id']),
        ]);
    }

    /**
     * 契約の詳細に並べる月（その契約の記録か報告がある月。新しい順）
     *
     * @param  Contract  $contract  loadForMonths() で読み込んだもの
     * @return list<array{month: CarbonImmutable, statusLabel: string, total: string}>
     */
    public static function months(Contract $contract): array
    {
        $records = $contract->workRecords->toBase()->groupBy(fn (WorkRecord $record): string => WorkRecordDisplay::monthValue($record->work_date));
        $reports = $contract->workReports->toBase()->keyBy(fn (WorkReport $report): string => WorkRecordDisplay::monthValue($report->target_month));

        $values = array_unique([...array_map(strval(...), $records->keys()->all()), ...$reports->keys()->all()]);
        rsort($values);

        $months = [];
        foreach ($values as $month) {
            $report = $reports->get($month);
            $months[] = [
                'month' => CarbonImmutable::parse($month.'-01'),
                'statusLabel' => self::statusLabel($report),
                'total' => self::total($report, $records->get($month) ?? new Collection),
            ];
        }

        return $months;
    }
}
