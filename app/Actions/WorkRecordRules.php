<?php

namespace App\Actions;

use App\Exceptions\WorkRecordOverlapException;
use App\Exceptions\WorkRecordRuleViolationException;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * 稼働記録の操作（StartWork・EndWork・AddWorkRecord・CloseWorkRecord・CorrectWorkRecord）と、稼働報告の提出（SubmitWorkReport・SubmitWorkReportWithFile）が共通で使う、時刻の扱い・固まった月の検査・時間の重なりの検査・ロック（ExecPlan 013 U2、015、016、021）
 *
 * - 日付と時刻は、呼ぶ側が受け付けた時点で1回だけ求めた $now から、日本時間（アプリの時間帯）で決める。秒は捨てて分にする
 * - ロックは契約の操作（ContractRules）と同じ順で、エンジニアの行を lockForUpdate() してから、契約と稼働記録を読む。
 *   契約と稼働記録の読み取りはロックを取らない読み取りにする。同じエンジニアの契約の操作も稼働記録の操作も同じ行のロックで
 *   1つずつ通るので、作業中の区間の有無（一意の制約で守れない）と契約の期間・エンジニアを、ロックの中で読んだ最新の値で判定できる。
 *   操作は外側のトランザクションの中から呼ばない（読み取りの時点がロックの前に決まらないように。ContractRules）
 */
final class WorkRecordRules
{
    /**
     * 本人の、エンジニアが当事者の組み合わせの契約でないときの文（画面は先に 404 にする。ここに来るのは、開いた後に別の操作で
     * 契約のエンジニアが替わったときなど）
     */
    public const NOT_OWN = 'この契約には、稼働記録を付けられません。画面を開き直して、契約を確かめてください。';

    /**
     * 作業終了が作業開始より前のときの文
     */
    public const END_BEFORE_START = '作業終了が作業開始より前です。作業開始と同じか、それより後の時刻にしてください。';

    /**
     * 今日より後の日付か、今日の、今より後の時刻のときの文
     */
    public const IN_FUTURE = '今より後の稼働記録は入れられません。日付と時刻を確かめてください。';

    /** 固まった月の文での契約の呼び方（fixedReason）。CorrectWorkRecord は、直した後の契約と月に別の呼び方を渡す */
    private const THIS_CONTRACT = 'この契約';

    /**
     * $now を日本時間（アプリの時間帯）の日付と、秒を捨てた時刻（'H:i:00'）に分ける
     *
     * @return array{0: CarbonImmutable, 1: string}
     */
    public static function dayAndMinute(CarbonImmutable $now): array
    {
        $local = $now->setTimezone(date_default_timezone_get());

        return [$local->startOfDay(), $local->format('H:i:00')];
    }

    /**
     * 区間の合計（分）。作業終了の無い区間は数えない
     *
     * @param  Collection<int, WorkRecord>  $records
     */
    public static function totalMinutes(Collection $records): int
    {
        $minutes = 0;
        foreach ($records as $record) {
            $minutes += $record->minutes() ?? 0;
        }

        return $minutes;
    }

    /**
     * 後から入れる終わった区間の規則（work-record-and-report-design.md「3.6」）。作業終了は作業開始と同じか後で、区間は今より後に掛からない。
     * 時刻は 'H:i:00' の形（文字列のまま比べる）
     *
     * @throws WorkRecordRuleViolationException 規則に反した
     */
    public static function assertFinishedSegment(CarbonInterface $workDate, string $startTime, string $endTime, CarbonImmutable $now): void
    {
        if ($endTime < $startTime) {
            throw new WorkRecordRuleViolationException(self::END_BEFORE_START);
        }

        [$today, $time] = self::dayAndMinute($now);

        // 作業終了は作業開始以後なので、今日の区間は作業終了だけを今と比べれば足りる
        if ([$workDate->toDateString(), $endTime] > [$today->toDateString(), $time]) {
            throw new WorkRecordRuleViolationException(self::IN_FUTURE);
        }
    }

    /**
     * 契約の、$workDate の月の稼働報告が固まって（提出済み・確認済み）いないか確かめる（work-record-and-report-design.md「5.4」）。
     * 記録を書き換える操作は、書き換える前に必ず呼ぶ。提出と並行しても漏れないよう、エンジニアの行をロックした後に呼ぶ
     *
     * @param  string  $subject  誤りの文での、契約の呼び方
     *
     * @throws WorkRecordRuleViolationException その月の時間が固まっている
     */
    public static function assertMonthNotFixed(int $contractId, CarbonInterface $workDate, string $subject = self::THIS_CONTRACT): void
    {
        $report = SubmitWorkReport::report($contractId, ContractRules::date($workDate));

        if ($report !== null && $report->status->isFixed()) {
            throw new WorkRecordRuleViolationException(self::fixedReason($report, $subject));
        }
    }

    /**
     * 書き換えた後の区間が、同じ契約の同じ日のほかの区間と時間が重ならないか確かめる（work-record-and-report-design.md「3.7」）。
     * 作業終了のボタン（EndWork）のほかの、記録を書き換える操作が、書き換える前に呼ぶ。別の契約の区間とは比べず、触れもしない。
     * エンジニアの行をロックした後に呼ぶ
     *
     * @param  string|null  $endTime  作業終了（作業開始のボタンで作る区間なら null）
     * @param  int|null  $exceptRecordId  閉じる・直す区間の id（自分自身とは比べない）
     *
     * @throws WorkRecordOverlapException 重なる区間がある（重なる区間をすべて渡す）
     */
    public static function assertNoOverlap(int $contractId, CarbonInterface $workDate, string $startTime, ?string $endTime, ?int $exceptRecordId = null): void
    {
        $overlapping = WorkRecord::query()
            ->where('contract_id', $contractId)
            ->onDay(ContractRules::date($workDate))
            ->inStartOrder()
            ->get(['id', 'work_date', 'start_time', 'end_time'])
            ->filter(fn (WorkRecord $record): bool => $record->id !== $exceptRecordId && $record->overlaps($startTime, $endTime));

        if ($overlapping->isNotEmpty()) {
            throw new WorkRecordOverlapException($overlapping->toBase()->values());
        }
    }

    /**
     * 1つの契約の区間のうち、同じ日のほかの区間と時間が重なるもの（渡した順のまま）。前から残る重なりを、提出の前に見つけるのに使う
     *
     * @param  Collection<int, WorkRecord>  $records
     * @return Collection<int, WorkRecord>
     */
    public static function overlapping(Collection $records): Collection
    {
        return $records
            ->filter(fn (WorkRecord $record): bool => $records->contains(fn (WorkRecord $other): bool => $other->id !== $record->id
                && $other->work_date->equalTo($record->work_date)
                && $other->overlaps($record->start_time, $record->end_time)))
            ->values();
    }

    /**
     * 固まった月の記録を変えられない理由の文。操作の誤りの文と、画面が入口の代わりに出す文で共通
     *
     * @param  WorkReport  $report  提出済みか確認済みの報告（対象月と状態を読んだもの）
     */
    public static function fixedReason(WorkReport $report, string $subject = self::THIS_CONTRACT): string
    {
        return "{$subject}の{$report->target_month->format('Y年n月')}の稼働報告は{$report->status->label()}なので、差し戻されるまで、この月の記録は足すことも変えることもできません。";
    }

    /**
     * エンジニアの行をロックしてから契約を読み直し、本人の、エンジニアが当事者の組み合わせの契約か確かめる（トランザクションの中で呼ぶ）。
     * 無い契約も、本人の契約でないときと同じ文で拒否する
     *
     * @throws WorkRecordRuleViolationException 本人の、エンジニアが当事者の組み合わせの契約でない
     */
    public static function lockAndLoadOwnContract(Engineer $engineer, int $contractId): Contract
    {
        ContractRules::lockEngineer($engineer->id);

        return self::loadOwnContract($engineer, $contractId);
    }

    /**
     * エンジニアの行をロックしてから稼働記録とその契約を読み直し、本人の、エンジニアが当事者の組み合わせの契約の記録か確かめる
     * （トランザクションの中で呼ぶ）。無い記録も同じ文で拒否する
     *
     * @throws WorkRecordRuleViolationException 本人の、エンジニアが当事者の組み合わせの契約の記録でない
     */
    public static function lockAndLoadOwnRecord(Engineer $engineer, int $recordId): WorkRecord
    {
        ContractRules::lockEngineer($engineer->id);

        $current = WorkRecord::query()
            ->whereKey($recordId)
            ->first(['id', 'contract_id', 'work_date', 'start_time', 'end_time'])
            ?? throw new WorkRecordRuleViolationException(self::NOT_OWN);

        self::loadOwnContract($engineer, $current->contract_id);

        return $current;
    }

    /**
     * 契約を読み、本人の、エンジニアが当事者の組み合わせの契約か確かめる（エンジニアの行をロックした後に呼ぶ）
     *
     * @throws WorkRecordRuleViolationException 本人の、エンジニアが当事者の組み合わせの契約でない
     */
    public static function loadOwnContract(Engineer $engineer, int $contractId): Contract
    {
        $current = Contract::query()
            ->whereKey($contractId)
            ->first(['id', 'engineer_id', 'contract_party_type', 'start_date', 'end_date']);

        if ($current === null || $current->engineer_id !== $engineer->id || ! $current->contract_party_type->hasEngineerAsParty()) {
            throw new WorkRecordRuleViolationException(self::NOT_OWN);
        }

        return $current;
    }
}
