<?php

namespace App\Services\Demo;

use App\Enums\ContractPartyType;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use App\Models\WorkReportFile;
use App\Services\JapaneseHolidays;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * サンプルの稼働記録・修正履歴・稼働報告・履歴・現場指定のファイル（ExecPlan 040 U3）。規則は work-record-and-report-design.md「3」「5」「7」。
 *
 * - エンジニアが当事者の契約の、期間の中の、始めた日の前日までに入れる。今日の分は無い（ホームで、作業開始をすぐ押せるように）
 * - 働く曜日は、案件の稼働率で決める（60% は月・水・金、40% は火・木）。並行する2つの契約が、同じ日に重ならない
 * - 散らばりは、契約と日付から決まる値（scatter()）で作る。同じ日に始めれば、同じ中身になる
 * - 報告は、先月までの全部の月にある。ただし UNSUBMITTED の契約の先月は無い。先月のほかは、どれも確認済み
 * - 差戻しの後に再提出した月は、その間に記録を1件直している。最初の提出の合計は、直す前の記録の和
 *
 * @phpstan-type Segment array{date: string, start: int, end: int|null}
 * @phpstan-type Correction array{month: Month, segment: Segment, end: int, reason: string, at: CarbonImmutable}
 * @phpstan-type Month array{contract: SampleContract, contractId: int, key: string, first: CarbonImmutable, offset: int, segments: list<Segment>}
 */
final readonly class SampleWork
{
    /** 先月の報告が確認待ちの契約（エンジニアと案件の番号）。1つ目の会社に3件 */
    private const WAITING = [[2, 2], [3, 3], [4, 4], [1, 6], [6, 7], [8, 10], [11, 15], [16, 21]];

    /** 先月の報告が差戻しの契約と、差戻しの文 */
    private const RETURNED = [
        '1-1' => '最終週の作業の時間を、確かめてください。打ち合わせの分が入っていないようです。',
        '10-13' => '第2週の水曜日の分は、別の案件の作業ではありませんか。確かめてください。',
        '19-25' => '月末の作業の終わりの時刻を、確かめてください。',
    ];

    /** 先月の報告をまだ提出していない契約 */
    private const UNSUBMITTED = [[12, 16], [20, 27], [22, 29], [25, 35]];

    /** 前日の作業終了を入れ忘れている契約。先月の報告を提出していない契約にする（月初に始めると、前日は先月になる） */
    private const LEFT_OPEN = [20, 27];

    /** 現場指定のファイルで報告する契約と、始める月。先月まで、毎月1つ */
    private const WITH_FILE = [[5, 2], [9, 12]];

    private const FILE_FROM = -5;

    /** 差戻しの後に再提出した月の数と、その月の中で記録を直した月の数（合わせて、修正履歴の件数） */
    private const RESUBMITTED = 18;

    private const CORRECTED = 12;

    private const RETURN_COMMENTS = [
        '合計が、こちらの控えと30分違います。中ごろの日の記録を、確かめてください。', '月の中ごろの、打ち合わせの時間が抜けているようです。', '作業の終わりの時刻が、いつもより早い日があります。確かめてください。',
    ];

    private const REASONS = [
        '打ち合わせの時間を入れ忘れていたため', '作業の終わりの時刻を、早く入れていたため', 'メモと照らし合わせて、30分の違いを直しました', '夕方のリリースの立ち会いの分を足しました',
    ];

    /** 直した時間（分）。直す前は、作業終了がこれだけ早い */
    private const CORRECTION_MINUTES = 30;

    /** 確認・差戻しをするエージェント（番号）。多くは、会社の担当者がする */
    private const AGENTS = [1, 2, 3];

    /** 年末年始の休み（月日） */
    private const YEAR_END = ['12-29', '12-30', '12-31', '01-01', '01-02', '01-03'];

    public function __construct(private SampleWriter $writer, private SampleCalendar $calendar, private JapaneseHolidays $holidays, private SampleFiles $files) {}

    /**
     * @param  list<SampleContract>  $plan
     * @param  array<string, int>  $contractIds  SampleContract::key() => contracts の id
     * @param  array<int|string, int>  $userIds  メールアドレス => users の id
     */
    public function insert(array $plan, array $contractIds, array $userIds): void
    {
        $months = $this->months($plan, $contractIds);
        [$resubmitted, $corrected] = self::correctedMonths($months);

        $corrections = $this->corrections($months, $resubmitted, $corrected);

        $this->insertRecords($months, $corrections);
        $this->insertRevisions($corrections, $userIds);
        $this->insertReports($months, $resubmitted, $userIds);
    }

    /**
     * 契約の月ごとの、稼働の区間。記録の無い月（月初に始めたときの今月）は入れない
     *
     * @param  list<SampleContract>  $plan
     * @param  array<string, int>  $contractIds
     * @return list<Month>
     */
    private function months(array $plan, array $contractIds): array
    {
        $months = [];
        $yesterday = $this->calendar->today->subDay();
        foreach ($plan as $contract) {
            if ($contract->party === ContractPartyType::AgentClient) {
                continue;
            }
            for ($offset = SampleContracts::EARLIEST_MONTH; $offset <= 0; $offset++) {
                $first = $this->calendar->firstDay($offset);
                $segments = [];
                for ($day = $first->max($contract->start), $last = $this->calendar->lastDay($offset)->min($contract->end)->min($yesterday); $day->lte($last); $day = $day->addDay()) {
                    $isLeftOpen = [$contract->engineer, $contract->project] === self::LEFT_OPEN && $day->equalTo($yesterday);
                    foreach ($isLeftOpen ? [[10 * 60, null]] : $this->segmentsOn($contract, $day) as [$start, $end]) {
                        $segments[] = ['date' => $day->toDateString(), 'start' => $start, 'end' => $end];
                    }
                }
                if ($segments !== []) {
                    $months[] = ['contract' => $contract, 'contractId' => $contractIds[$contract->key()], 'key' => "{$contract->engineer}-{$contract->project}", 'first' => $first, 'offset' => $offset, 'segments' => $segments];
                }
            }
        }

        return $months;
    }

    /**
     * その日の区間（0時からの分）。働かない日は空
     *
     * @return list<array{int, int}>
     */
    private function segmentsOn(SampleContract $contract, CarbonImmutable $day): array
    {
        $scatter = self::scatter($contract, $day->toDateString());
        $isHoliday = $day->isWeekend() || $this->holidays->nameOn($day) !== null || in_array($day->format('m-d'), self::YEAR_END, true);
        if ($isHoliday) {
            return $scatter % 40 === 0 ? [[10 * 60, 12 * 60 + 30]] : [];
        }
        if (! in_array($day->dayOfWeekIso, self::workdays(SampleClients::utilization($contract->project)), true) || $scatter % 25 === 0) {
            return [];
        }

        $late = intdiv($scatter, 25) % 3 * 15;
        $longer = (intdiv($scatter, 75) % 5 - 1) * 15;
        $segments = match (true) {
            intdiv($scatter, 375) % 10 < 6 => [[10 * 60, 18 * 60]],
            intdiv($scatter, 375) % 10 < 9 => [[9 * 60 + 30, 12 * 60 + 30], [13 * 60 + 30, 18 * 60 + 30]],
            default => [[9 * 60, 12 * 60], [13 * 60, 16 * 60], [19 * 60, 21 * 60]],
        };
        $last = count($segments) - 1;

        return array_map(fn (int $index, array $segment): array => [$segment[0] + $late, $segment[1] + $late + ($index === $last ? $longer : 0)], array_keys($segments), $segments);
    }

    /**
     * 稼働率ごとの、働く曜日（月曜が1）
     *
     * @return list<int>
     */
    private static function workdays(int $utilization): array
    {
        return match ($utilization) {
            40 => [2, 4],
            60 => [1, 3, 5],
            80 => [1, 2, 3, 4],
            100 => [1, 2, 3, 4, 5],
            default => throw new LogicException("働く曜日を決めていない稼働率: {$utilization}"),
        };
    }

    private static function scatter(SampleContract $contract, string $text): int
    {
        return crc32("{$contract->engineer}-{$contract->project}-{$text}");
    }

    /**
     * 記録を直す月。1つ目は、差戻しの後に直して再提出した月で、2つ目は、その月のうちに直した月。どちらも、先月より前の、記録の和で出した月から、間を空けて選ぶ
     *
     * @param  list<Month>  $months
     * @return array{array<int, int>, array<int, int>} $months の番号 => 何番目に選んだか
     */
    private static function correctedMonths(array $months): array
    {
        $candidates = array_keys(array_filter($months, fn (array $month): bool => $month['offset'] < -1 && ! self::isWithFile($month)));
        $pick = fn (int $number, int $ahead): int => $candidates[intdiv($number * count($candidates), self::RESUBMITTED) + $ahead];

        return [
            array_flip(array_map(fn (int $number): int => $pick($number, 1), range(0, self::RESUBMITTED - 1))),
            array_flip(array_map(fn (int $number): int => $pick($number, 6), range(0, self::CORRECTED - 1))),
        ];
    }

    /**
     * 直した記録は、直したときに更新したことにする
     *
     * @param  list<Month>  $months
     * @param  array<int, Correction>  $corrections  $months の番号 => 直した内容
     */
    private function insertRecords(array $months, array $corrections): void
    {
        $rows = [];
        foreach ($months as $index => $month) {
            $correction = $corrections[$index] ?? null;
            foreach ($month['segments'] as $segment) {
                $rows[] = [
                    'contract_id' => $month['contractId'],
                    'work_date' => $segment['date'],
                    'start_time' => self::time($segment['start']),
                    'end_time' => $segment['end'] === null ? null : self::time($segment['end']),
                    'created_at' => $segment['date'].' '.self::time($segment['start']),
                    'updated_at' => $correction !== null && $segment === $correction['segment']
                        ? $correction['at']->toDateTimeString()
                        : $segment['date'].' '.self::time($segment['end'] ?? $segment['start']),
                ];
            }
        }
        $this->writer->insert('work_records', $rows);
    }

    /**
     * 直した記録は、月の中ごろの1件。その月のうちに直した分は翌日の朝に、差戻しの分は、差戻しと再提出の間に直している
     *
     * @param  list<Month>  $months
     * @param  array<int, int>  $resubmitted
     * @param  array<int, int>  $corrected
     * @return array<int, Correction> $months の番号 => 直した内容
     */
    private function corrections(array $months, array $resubmitted, array $corrected): array
    {
        $corrections = [];
        foreach ($resubmitted + $corrected as $index => $number) {
            $month = $months[$index];
            $segment = self::correctedSegment($month);
            $corrections[$index] = [
                'month' => $month,
                'segment' => $segment,
                'end' => $segment['end'] ?? throw new LogicException('作業終了の無い区間は直せない'),
                'reason' => self::REASONS[$number % count(self::REASONS)],
                'at' => isset($resubmitted[$index])
                    ? $this->steps($month, isResubmitted: true)[2]->subMinutes(40)
                    : CarbonImmutable::parse($segment['date'])->addDay()->setTime(8, 40),
            ];
        }

        return $corrections;
    }

    /**
     * @param  array<int, Correction>  $changes
     * @param  array<int|string, int>  $userIds
     */
    private function insertRevisions(array $changes, array $userIds): void
    {
        usort($changes, fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        $ids = [];
        $dates = array_map(fn (array $change): string => $change['segment']['date'], $changes);
        foreach (WorkRecord::query()->whereIn('work_date', $dates)->get(['id', 'contract_id', 'work_date', 'start_time']) as $record) {
            $ids["{$record->contract_id} {$record->work_date->toDateString()} {$record->start_time}"] = $record->id;
        }

        $rows = [];
        foreach ($changes as $change) {
            $date = $change['segment']['date'];
            $start = self::time($change['segment']['start']);
            $contractId = $change['month']['contractId'];
            $rows[] = [
                'work_record_id' => $ids["{$contractId} {$date} {$start}"],
                'changed_by_user_id' => $userIds[DemoSample::email('engineer', $change['month']['contract']->engineer)],
                'previous_contract_id' => $contractId, 'previous_work_date' => $date, 'previous_start_time' => $start, 'previous_end_time' => self::time($change['end'] - self::CORRECTION_MINUTES),
                'new_contract_id' => $contractId, 'new_work_date' => $date, 'new_start_time' => $start, 'new_end_time' => self::time($change['end']),
                'reason' => $change['reason'],
                'created_at' => $change['at']->toDateTimeString(),
            ];
        }
        $this->writer->insert('work_record_revisions', $rows);
    }

    /**
     * @param  Month  $month
     * @return Segment
     */
    private static function correctedSegment(array $month): array
    {
        // 直す前の長さが短くなりすぎないよう、休みの日の短い区間は選ばない。作業終了の早い区間を30分縮めても、前の区間とは重ならない
        $segments = array_values(array_filter($month['segments'], fn (array $segment): bool => $segment['end'] !== null && $segment['end'] - $segment['start'] >= 105));

        return $segments[intdiv(count($segments), 2)];
    }

    /**
     * 報告と、現場指定のファイルと、提出・差戻し・確認の履歴
     *
     * @param  list<Month>  $months
     * @param  array<int, int>  $resubmitted
     * @param  array<int|string, int>  $userIds
     */
    private function insertReports(array $months, array $resubmitted, array $userIds): void
    {
        $months = array_filter($months, fn (array $month): bool => $month['offset'] < 0 && ! ($month['offset'] === -1 && in_array($month['key'], self::keys(self::UNSUBMITTED), true)));
        $fileIds = $this->insertFiles(array_filter($months, self::isWithFile(...)));

        $reports = $events = [];
        foreach ($months as $index => $month) {
            $isLast = $month['offset'] === -1;
            $isResubmitted = isset($resubmitted[$index]);
            $steps = $this->steps($month, $isResubmitted);
            $comment = $isLast ? self::RETURNED[$month['key']] ?? null : null;
            $status = match (true) {
                $comment !== null => 'returned',
                $isLast && in_array($month['key'], self::keys(self::WAITING), true) => 'submitted',
                default => 'confirmed',
            };
            $minutes = array_sum(array_map(fn (array $segment): int => ($segment['end'] ?? $segment['start']) - $segment['start'], $month['segments']));
            $fileId = $fileIds[$index] ?? null;
            // ファイルの合計は、先方の書式に合わせて15分の単位に切り上げてある
            $minutes = $fileId === null ? $minutes : intdiv($minutes + 14, 15) * 15;

            $engineer = $userIds[DemoSample::email('engineer', $month['contract']->engineer)];
            $contact = $userIds[DemoSample::email('client', SampleClients::clientOf($month['contract']->project))];
            $scatter = self::scatter($month['contract'], $month['first']->toDateString());
            $confirmer = $scatter % 8 === 0 ? $userIds[DemoSample::email('agent', self::AGENTS[intdiv($scatter, 8) % count(self::AGENTS)])] : $contact;
            $submission = ['submitted', $engineer, $minutes, null, $fileId];
            $sequence = match (true) {
                $isResubmitted => [
                    ['submitted', $engineer, $minutes - self::CORRECTION_MINUTES, null, null],
                    ['returned', $contact, $minutes - self::CORRECTION_MINUTES, self::RETURN_COMMENTS[$resubmitted[$index] % count(self::RETURN_COMMENTS)], null],
                    $submission, ['confirmed', $confirmer, $minutes, null, null],
                ],
                $status === 'returned' => [$submission, ['returned', $contact, $minutes, $comment, null]],
                $status === 'submitted' => [$submission],
                default => [$submission, ['confirmed', $confirmer, $minutes, null, null]],
            };
            $reports[$index] = [
                'contract_id' => $month['contractId'],
                'target_month' => $month['first']->toDateString(),
                'status' => $status,
                'total_minutes' => $minutes,
                'submitted_at' => $steps[$isResubmitted ? 2 : 0]->toDateTimeString(),
                'work_report_file_id' => $fileId,
                'created_at' => $steps[0]->toDateTimeString(),
                'updated_at' => $steps[count($sequence) - 1]->toDateTimeString(),
            ];
            foreach ($sequence as $step => $event) {
                $events[] = [$index, $steps[$step], $event];
            }
        }
        $this->writer->insert('work_reports', array_values($reports));

        $ids = [];
        foreach (WorkReport::query()->get(['id', 'contract_id', 'target_month']) as $report) {
            $ids["{$report->contract_id} {$report->target_month->toDateString()}"] = $report->id;
        }
        // 履歴の番号の順が、行った順になるようにする
        usort($events, fn (array $a, array $b): int => $a[1] <=> $b[1]);
        $this->writer->insert('work_report_events', array_map(fn (array $event): array => [
            'work_report_id' => $ids[$reports[$event[0]]['contract_id'].' '.$reports[$event[0]]['target_month']],
            'type' => $event[2][0],
            'acted_by_user_id' => $event[2][1],
            'total_minutes' => $event[2][2],
            'comment' => $event[2][3],
            'occurred_at' => $event[1]->toDateTimeString(),
            'work_report_file_id' => $event[2][4],
        ], $events));
    }

    /**
     * 報告の、提出・差戻し・再提出・確認の時刻（進んだ所までを使う。差戻しの無い月は、提出・確認か差戻し）。翌月の初めの数日に散らす。
     * 始めた日が月初のときは、前日の終わりまでに詰める（始めた時刻は使わない。0:00 に始めても、今より後にならない）。作業は、どの日も 22:15 までに終わるので、
     * 詰めても、月の末日の作業より後になる
     *
     * @param  Month  $month
     * @return non-empty-list<CarbonImmutable>
     */
    private function steps(array $month, bool $isResubmitted): array
    {
        $scatter = self::scatter($month['contract'], 'report-'.$month['first']->toDateString());
        $submitted = $month['first']->addMonthNoOverflow()->addDays($scatter % 2)->setTime(9 + intdiv($scatter, 2) % 8, intdiv($scatter, 16) % 60);
        $steps = [$submitted];
        $nextHours = (1 + intdiv($scatter, 960) % 2) * 24 + intdiv($scatter, 1920) % 3 - 1;
        foreach ($isResubmitted ? [24, 24, $nextHours] : [$nextHours] as $hours) {
            $steps[] = end($steps)->addHours($hours);
        }

        return array_map(fn (int $index, CarbonImmutable $at): CarbonImmutable => $at->min($this->calendar->today->subMinutes((count($steps) - $index) * 15)), array_keys($steps), $steps);
    }

    /**
     * @param  array<int, Month>  $months  $months の番号 => 月
     * @return array<int, int> $months の番号 => work_report_files の id
     */
    private function insertFiles(array $months): array
    {
        $rows = $paths = [];
        foreach ($months as $index => $month) {
            $content = SamplePdf::make('Work report '.$month['first']->format('Y-m').' - sample data');
            $paths[$index] = $this->files->place(WorkReportFile::DISK, WorkReportFile::DIRECTORY, 'pdf', $content);
            $rows[] = [
                'name' => '稼働報告書_'.$month['first']->format('Y年n月').'.pdf',
                'path' => $paths[$index],
                'type' => 'pdf',
                'size' => strlen($content),
                'created_at' => $createdAt = $this->steps($month, isResubmitted: false)[0]->toDateTimeString(),
                'updated_at' => $createdAt,
            ];
        }
        $this->writer->insert('work_report_files', $rows);
        $ids = $this->writer->ids('work_report_files', 'path');

        return array_map(fn (string $path): int => $ids[$path], $paths);
    }

    /**
     * @param  Month  $month
     */
    private static function isWithFile(array $month): bool
    {
        return $month['offset'] >= self::FILE_FROM && $month['offset'] < 0 && in_array($month['key'], self::keys(self::WITH_FILE), true);
    }

    /**
     * @param  list<array{int, int}>  $pairs
     * @return list<string>
     */
    private static function keys(array $pairs): array
    {
        return array_map(fn (array $pair): string => implode('-', $pair), $pairs);
    }

    private static function time(int $minutes): string
    {
        return sprintf('%02d:%02d:00', intdiv($minutes, 60), $minutes % 60);
    }
}
