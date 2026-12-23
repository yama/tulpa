<?php

namespace App\View;

use App\Actions\WorkRecordRules;
use App\Enums\WorkReportStatus;
use App\Models\Contract;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * 月次稼働報告の画面に出す値（ExecPlan 016 U1）。状態・合計の表記と、契約の詳細に並べる月を返す
 */
final class WorkReportDisplay
{
    /**
     * 状態の表記。報告の行の無い月は下書き（ビューに status と書くと、Tailwind の走査が daisyUI の同じ名前の部品を拾う。App\View\Notice）
     */
    public static function statusLabel(?WorkReport $report): string
    {
        return ($report === null ? WorkReportStatus::Draft : $report->status)->label();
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
     * 月の合計の表記。固まった月は提出で残した合計、ほかは今の記録の和
     *
     * @param  Collection<int, WorkRecord>  $records  その月の記録
     */
    public static function total(?WorkReport $report, Collection $records): string
    {
        return $report !== null && $report->status->isFixed()
            ? WorkRecordDisplay::duration($report->total_minutes)
            : WorkRecordDisplay::total($records, WorkRecordDisplay::NOT_ENDED);
    }

    /**
     * 契約の詳細に並べる月（その契約の記録か報告がある月。新しい順）
     *
     * @param  Contract  $contract  workRecords と workReports を読み込んだもの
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
