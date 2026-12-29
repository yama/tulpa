<?php

namespace App\View;

use App\Actions\WorkRecordRules;
use App\Exceptions\WorkRecordOverlapException;
use App\Exceptions\WorkRecordRuleViolationException;
use App\Models\Contract;
use App\Models\WorkRecord;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use LogicException;

/**
 * 稼働記録の画面に出す値（ExecPlan 013 U3、015）。日付・時刻・区間・合計の表記と、契約の選択肢を返す
 */
final class WorkRecordDisplay
{
    /** 操作が稼働記録の規則に反して拒否したときの誤りの文のキー（欄に結び付かない誤り） */
    public const RULE_ERROR = 'work_record';

    /** 重なる区間を示した後に添える文。日付か時刻を入れる画面で使う */
    private const CHECK_INPUT = '日付と時刻を確かめてください。';

    /** 同じく、入力欄の無い作業開始のボタンで使う文 */
    public const CHECK_RECORD = '「稼働」の画面で、その記録の時刻を確かめてください。';

    /** 今日の作業終了の無い区間の表記 */
    private const IN_PROGRESS = '作業中';

    /** 合計に数えない区間の呼び方のうち、前の日の区間も出る画面（「稼働」と稼働報告）で使うもの */
    public const NOT_ENDED = '作業終了の無い';

    /** 曜日の文字（CarbonInterface::dayOfWeek の順） */
    private const WEEKDAYS = ['日', '月', '火', '水', '木', '金', '土'];

    /** 月曜から始まる曜日の文字（年間カレンダーの列の見出し。週の区切りは byWeek と同じ） */
    public const WEEKDAYS_FROM_MONDAY = ['月', '火', '水', '木', '金', '土', '日'];

    /**
     * 時刻の表記（例: 9:00）。$time は WorkRecord の 'H:i:s' の時刻
     */
    public static function time(string $time): string
    {
        return (int) substr($time, 0, 2).':'.substr($time, 3, 2);
    }

    /**
     * 区間の表記（例: 9:00〜12:00。作業中の区間は 13:00〜作業中）
     */
    public static function segment(WorkRecord $record): string
    {
        return self::time($record->start_time).'〜'.($record->end_time === null ? self::IN_PROGRESS : self::time($record->end_time));
    }

    /**
     * 「稼働」の画面の区間の表記。今日より前の日の作業終了の無い区間は、今は作業中でないので「9:00〜（作業終了なし）」と事実だけを出す。
     * ほかは segment() と同じ
     */
    public static function segmentInMonth(WorkRecord $record, CarbonInterface $today): string
    {
        return $record->isInProgress() && $record->work_date->toDateString() < $today->toDateString()
            ? self::time($record->start_time).'〜（作業終了なし）'
            : self::segment($record);
    }

    /**
     * 稼働記録の操作が拒否したときの誤りの文。時間の重なりなら、重なる区間の日付と時刻をすべて示し（work-record-and-report-design.md「3.7」）、
     * ほかは例外の文のまま
     *
     * @param  string  $advice  重なる区間がどれも終わっているときに添える文（作業終了の無い区間があれば、先に作業終了を入れるよう伝える）
     */
    public static function ruleError(WorkRecordRuleViolationException $exception, CarbonInterface $today, string $advice = self::CHECK_INPUT): string
    {
        if (! $exception instanceof WorkRecordOverlapException) {
            return $exception->getMessage();
        }

        $records = $exception->records;
        $day = self::day($records->firstOrFail()->work_date);
        $segments = $records->map(fn (WorkRecord $record): string => self::segmentInMonth($record, $today))->implode('、');

        if ($records->contains(fn (WorkRecord $record): bool => $record->isInProgress())) {
            $advice = '作業終了の無い記録には、先に作業終了を入れてください。';
        }

        return "同じ契約の{$day} {$segments} の稼働記録と時間が重なります。{$advice}";
    }

    /**
     * 日付の表記（例: 1月30日（土））
     */
    public static function day(CarbonInterface $date): string
    {
        return $date->format('n月j日').'（'.self::WEEKDAYS[$date->dayOfWeek].'）';
    }

    /**
     * 年の付いた日付の表記（例: 2027年1月30日（土））。月の決まっていない画面で使う
     */
    public static function fullDay(CarbonInterface $date): string
    {
        return $date->format('Y年').self::day($date);
    }

    /**
     * 修正日時の表記（例: 2027年2月10日（水） 10:00）
     */
    public static function dateTime(CarbonInterface $time): string
    {
        return self::fullDay($time).' '.$time->format('G:i');
    }

    /**
     * 時刻の入力欄（type="time"）に入れる値（例: 09:00）。$time は WorkRecord の 'H:i:s' の時刻
     */
    public static function timeValue(string $time): string
    {
        return substr($time, 0, 5);
    }

    /**
     * 月の表記（例: 2027年1月）
     */
    public static function month(CarbonInterface $date): string
    {
        return $date->format('Y年n月');
    }

    /**
     * 「稼働」の画面の month に渡す値（例: 2027-01）
     */
    public static function monthValue(CarbonInterface $date): string
    {
        return $date->format('Y-m');
    }

    /**
     * monthValue() の形の年月の1日。年月の形でない値（空・配列・null を含む）は null
     */
    public static function parseMonth(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && preg_match('/\A[1-9]\d{3}-(0[1-9]|1[0-2])\z/', $value) === 1
            ? CarbonImmutable::parse($value.'-01')
            : null;
    }

    /**
     * 日付と開始の順に読んだ区間を、日ごとに分ける（並びはそのまま）
     *
     * @param  Collection<int, WorkRecord>  $records
     * @return Collection<string, Collection<int, WorkRecord>>
     */
    public static function byDay(Collection $records): Collection
    {
        return $records->toBase()->groupBy(fn (WorkRecord $record): string => $record->work_date->toDateString());
    }

    /**
     * 日付の順に読んだ1か月分の区間を、月曜から日曜の週ごとに分ける（work-record-and-report-design.md「6.1」）。鍵は週の表記
     * （例: 1月25日〜1月31日）で、月をまたぐ週は、合計に入るその月の日だけを出す（例: 3月29日〜3月31日）
     *
     * @param  Collection<int, WorkRecord>  $records
     * @return Collection<string, Collection<int, WorkRecord>>
     */
    public static function byWeek(Collection $records): Collection
    {
        return $records->toBase()->groupBy(function (WorkRecord $record): string {
            $date = $record->work_date->toImmutable();
            $first = $date->startOfWeek(CarbonInterface::MONDAY)->max($date->startOfMonth());
            $last = $date->endOfWeek(CarbonInterface::SUNDAY)->min($date->endOfMonth());

            return $first->format('n月j日').'〜'.$last->format('n月j日');
        });
    }

    /**
     * 手動入力と編集の契約の選択肢（id => contractName()）
     *
     * @param  Collection<int, Contract>  $contracts  Contract::withNamesInPeriodOrder で読んだもの
     * @return array<int, string>
     */
    public static function contractOptions(Collection $contracts): array
    {
        $options = [];
        foreach ($contracts as $contract) {
            $options[$contract->id] = self::contractName($contract);
        }

        return $options;
    }

    /**
     * 契約の表記（「期間 案件名（クライアント名）」。同じ案件の新旧の契約を、狭い画面の選択欄で後ろが切れても見分けられるように、期間を先頭に置く）
     *
     * @param  Contract  $contract  期間・案件名・クライアント名を読んだもの
     */
    public static function contractName(Contract $contract): string
    {
        // 外部キーがあるので、読み込んだ案件とクライアントは必ずある
        $project = $contract->project ?? throw new LogicException("契約 {$contract->id} の案件が無い");
        $client = $project->client ?? throw new LogicException("案件 {$project->id} のクライアントが無い");

        return ContractDisplay::period($contract).' '.$project->title.'（'.$client->name.'）';
    }

    /**
     * 区間の合計の表記（例: 8時間0分）。終わった区間の和で、作業終了の無い区間があれば数えていないと添える
     *
     * @param  Collection<int, WorkRecord>  $records
     * @param  string  $excluded  数えない区間の呼び方（今日だけの画面は「作業中」、前の日も出る「稼働」の画面は「作業終了の無い」）
     */
    public static function total(Collection $records, string $excluded = self::IN_PROGRESS.'の'): string
    {
        return self::duration(WorkRecordRules::totalMinutes($records)).(self::hasInProgress($records) ? "（{$excluded}区間は含みません）" : '');
    }

    /**
     * 分の表記（例: 480 は 8時間0分）
     */
    public static function duration(int $minutes): string
    {
        return intdiv($minutes, 60).'時間'.($minutes % 60).'分';
    }

    /**
     * 読み込んだ区間（Contract::withWorkRecordsOn）に作業中のものがあるか（出すボタンを決める）
     */
    public static function isInProgress(Contract $contract): bool
    {
        return self::hasInProgress($contract->workRecords);
    }

    /**
     * @param  Collection<int, WorkRecord>  $records
     */
    private static function hasInProgress(Collection $records): bool
    {
        return $records->contains(fn (WorkRecord $record): bool => $record->isInProgress());
    }
}
