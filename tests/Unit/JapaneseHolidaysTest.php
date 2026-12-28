<?php

use App\Exceptions\HolidayListException;
use App\Services\JapaneseHolidays;
use Carbon\CarbonImmutable;

// 同梱の祝日の一覧（resources/data/japanese-holidays.csv）の読み取り（ExecPlan 019 U1。work-record-and-report-design.md「6.3」）。
// 壊れた一覧は、行を飛ばさずに例外になる。画面は AnnualCalendarScreenTest

const HOLIDAY_LIST_HEADER = "国民の祝日・休日月日,国民の祝日・休日名称\n";

/**
 * $contents を一時ファイルに書いて読む
 */
function holidaysFrom(string $contents): JapaneseHolidays
{
    $path = (string) tempnam(sys_get_temp_dir(), 'holidays');
    try {
        file_put_contents($path, $contents);

        return new JapaneseHolidays($path);
    } finally {
        unlink($path);
    }
}

test('[U1] 書式に合う一覧から、日付で名前を引け、行のある年だけを収録の範囲と答える', function (string $end) {
    // 2026年の行は無い。間の年が抜けても、範囲は最初と最後の年でなく行のある年で決まる
    $holidays = holidaysFrom(HOLIDAY_LIST_HEADER."2025/1/1,元日\n2027/3/22,休日".$end);

    expect($holidays->nameOn(CarbonImmutable::parse('2027-03-22 23:59:59')))->toBe('休日')
        ->and($holidays->nameOn(CarbonImmutable::parse('2027-03-23')))->toBeNull()
        ->and(array_map($holidays->coversYear(...), [2024, 2025, 2026, 2027, 2028]))->toBe([false, true, false, true, false]);
})->with(['最後に改行がある' => "\n", '最後に改行が無い' => '']);

test('[U1] 祝日の一覧が無いと例外になる', function () {
    expect(fn () => new JapaneseHolidays(sys_get_temp_dir().'/no-such-holidays.csv'))->toThrow(HolidayListException::class, '読めない');
});

test('[U1] 祝日の一覧が空か、書式に合わない行があると、飛ばさずに例外になる', function (string $contents, string $message) {
    expect(fn () => holidaysFrom($contents))->toThrow(HolidayListException::class, $message);
})->with([
    '空のファイル' => ['', '見出しの行'],
    '見出しだけ' => [HOLIDAY_LIST_HEADER, '祝日の行が無い'],
    '見出しが違う' => ["月日,名称\n2027/1/1,元日\n", '見出しの行'],
    '見出しが無い' => ["2027/1/1,元日\n", '見出しの行'],
    '見出しの前に BOM がある' => ["\u{FEFF}".HOLIDAY_LIST_HEADER."2027/1/1,元日\n", '見出しの行'],
    '改行が CRLF' => [str_replace("\n", "\r\n", HOLIDAY_LIST_HEADER."2027/1/1,元日\n"), '見出しの行'],
    '列が1つ' => [HOLIDAY_LIST_HEADER."2027/1/1,元日\n2027/1/11\n", '3行目: 列の数が2でない'],
    '列が3つ' => [HOLIDAY_LIST_HEADER."2027/1/1,元日,備考\n", '2行目: 列の数が2でない'],
    '途中の空行' => [HOLIDAY_LIST_HEADER."2027/1/1,元日\n\n2027/1/11,成人の日\n", '3行目: 列の数が2でない'],
    '末尾の空行' => [HOLIDAY_LIST_HEADER."2027/1/1,元日\n\n", '3行目: 列の数が2でない'],
    '日付として無い値' => [HOLIDAY_LIST_HEADER."2027/2/30,休日\n", '2行目: 日付が'],
    '0で埋めた日付' => [HOLIDAY_LIST_HEADER."2027/01/01,元日\n", '2行目: 日付が'],
    '別の書き方の日付' => [HOLIDAY_LIST_HEADER."2027-1-1,元日\n", '2行目: 日付が'],
    '日付が空' => [HOLIDAY_LIST_HEADER.",元日\n", '2行目: 日付が'],
    '名前が空' => [HOLIDAY_LIST_HEADER."2027/1/1,\n", '2行目: 名前が空'],
    '名前が空白だけ（全角）' => [HOLIDAY_LIST_HEADER."2027/1/1,\u{3000} \n", '2行目: 名前が空'],
    '途中の行だけ CRLF' => [HOLIDAY_LIST_HEADER."2027/1/1,元日\r\n2027/1/11,成人の日\n", '2行目: 名前の前後に空白があるか、制御文字を含む'],
    '名前の前に空白' => [HOLIDAY_LIST_HEADER."2027/1/1, 元日\n", '2行目: 名前の前後に空白'],
    '名前の後に空白（全角）' => [HOLIDAY_LIST_HEADER."2027/1/1,元日\u{3000}\n", '2行目: 名前の前後に空白'],
    '名前の途中に制御文字' => [HOLIDAY_LIST_HEADER."2027/1/1,元\t日\n", '2行目: 名前の前後に空白'],
    '同じ日が2行' => [HOLIDAY_LIST_HEADER."2027/1/1,元日\n2027/1/1,休日\n", '3行目: 2027-01-01 が2行ある'],
    'UTF-8 でない' => [mb_convert_encoding(HOLIDAY_LIST_HEADER."2027/1/1,元日\n", 'CP932', 'UTF-8'), 'UTF-8 でない'],
]);

test('[U1] 同梱の一覧は読めて、2026年と2027年の行を含む', function () {
    $holidays = new JapaneseHolidays;

    expect($holidays->coversYear(2026))->toBeTrue()
        ->and($holidays->coversYear(2027))->toBeTrue()
        ->and($holidays->nameOn(CarbonImmutable::parse('2026-09-22')))->toBe('休日')
        ->and($holidays->nameOn(CarbonImmutable::parse('2027-01-11')))->toBe('成人の日');
});

test('[U1] 一覧の説明のファイルに、出典・加工したこと・取得日・更新の手順がある', function () {
    expect((string) file_get_contents(__DIR__.'/../../resources/data/README.md'))
        ->toContain('出典: 「国民の祝日について」（内閣府）', 'https://www8.cao.go.jp/chosei/shukujitsu/syukujitsu.csv', '加工したこと: ', 'PDL1.0', '### 更新の手順')
        ->toMatch('/取得日: \d{4}-\d{2}-\d{2}/');
});
