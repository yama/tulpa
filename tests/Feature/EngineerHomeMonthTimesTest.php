<?php

use App\Actions\EndContractEarly;
use App\Actions\MonthEndProjection;
use App\Enums\ContractPartyType;
use App\Enums\WorkReportStatus;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\Support\NarrowSelect;
use Tests\Support\OpenedRows;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\travelTo;

// ホームの今月の累計と月末見込み（ExecPlan 016 U3。work-record-and-report-design.md「6.1」、open-questions.md「2.2」「7.17」）。
// テストの名前の先頭の [U3-n] は、ExecPlan の受け入れ条件の [U3] の n 行目。「今」は断らなければ2027年2月12日（金）20時0分（日本時間）。
// 2027年2月は1日が月曜で、平日は20日（1〜5日・8〜12日・15〜19日・22〜26日）。期待値は手で計算した値を書く

uses(RefreshDatabase::class);

/** 出してはいけない語（013・015 の催促・警告の語、目標や不足に読める語、契約の条件の名前と homeMonthContract の値） */
const HOME_MONTH_FORBIDDEN_WORDS = ['遅刻', '早退', '残業', '未記録', '未入力', '押し忘れ', '目標', '不足', '超過', '残り', '7,654,321', '7654321', '143', '187', '47', '単価', '精算幅', '支払いサイト'];

/** 求め方の説明の書き出し */
const HOME_MONTH_EXPLANATION = '月末見込みは、最後に記録した日までのペースが月末まで続くとみなした時間です。';

beforeEach(fn () => homeMonthTravel('2027-02-12 20:00:00'));

function homeMonthTravel(string $time): void
{
    travelTo(CarbonImmutable::parse($time, 'Asia/Tokyo'));
}

function homeMonthLogin(): Engineer
{
    $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly())->createOne();
    actingAs($engineer->user()->sole());

    return $engineer;
}

function homeMonthContract(Engineer $engineer, string $title = '案件A', string $start = '2027-01-01', string $end = '2027-04-30'): Contract
{
    return Contract::factory()
        ->for(Project::factory()->for(Client::factory()->state(['name' => $title.'の会社']))->state(['title' => $title]))
        ->for($engineer)
        ->createOne([
            'contract_party_type' => ContractPartyType::AgentEngineer,
            'start_date' => $start,
            'end_date' => $end,
            'rate' => 7654321, 'settlement_min' => 143, 'settlement_max' => 187, 'payment_terms_days' => 47,
        ]);
}

function homeMonthRecord(Contract $contract, string $date, string $start = '09:00:00', ?string $end = '17:00:00'): void
{
    WorkRecord::factory()->for($contract)->createOne(['work_date' => $date, 'start_time' => $start, 'end_time' => $end]);
}

/**
 * 2月1日〜12日の平日のうち6日に、8時間ずつ、計48時間を記録する（最後は12日）
 */
function homeMonthRecordSixDays(Contract $contract): void
{
    foreach (['01', '03', '05', '08', '10', '12'] as $day) {
        homeMonthRecord($contract, "2027-02-{$day}");
    }
}

/**
 * 本文の枠の中で、XPath に当たる要素の文字（空白の並びは1つにまとめる）
 *
 * @return list<string>
 */
function homeMonthTexts(string $html, string $xpath): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query('//main'.$xpath) ?: [] as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $node->nodeValue));
    }

    return $texts;
}

/**
 * ホームを開いた HTML。どの表示でも、出してはいけない語と契約の条件が出ないことを一緒に確かめる
 */
function homeMonthHtml(): string
{
    $html = (string) get(route('engineer.dashboard'))->assertOk()->getContent();
    $text = implode(' ', homeMonthTexts($html, ''));
    foreach (HOME_MONTH_FORBIDDEN_WORDS as $word) {
        expect($text)->not->toContain($word);
    }

    return $html;
}

/**
 * 今月の累計・合計と月末見込みの文（契約の順）
 *
 * @return list<string>
 */
function homeMonthTimes(string $html): array
{
    return homeMonthTexts($html, '//p[contains(., "月の累計 ") or contains(., "月の合計 ") or starts-with(normalize-space(.), "月末見込み ")]');
}

/**
 * DB に置かない1か月分の区間（日付・開始・終了）
 *
 * @param  list<array{string, string, string|null}>  $segments
 * @return Collection<int, WorkRecord>
 */
function homeMonthSegments(array $segments): Collection
{
    return collect($segments)->map(fn (array $segment): WorkRecord => WorkRecord::factory()
        ->makeOne(['contract_id' => 1, 'work_date' => $segment[0], 'start_time' => $segment[1], 'end_time' => $segment[2]]));
}

test('[U3-1] 2月12日までに48時間を記録していれば、ホームに累計 48時間0分と月末見込み 96時間0分が出て、2月16日になっても記録を足さなければ変わらない', function () {
    $engineer = homeMonthLogin();
    $a = homeMonthContract($engineer);
    homeMonthRecordSixDays($a);
    // ほかの月と、ほかの人の契約の記録は数えない
    homeMonthRecord($a, '2027-01-31');
    homeMonthRecord($a, '2027-03-01');
    homeMonthRecord(homeMonthContract(Engineer::factory()->createOne(), 'ほかの人の案件'), '2027-02-11');
    $expected = ['2027年2月の累計 48時間0分', '月末見込み 96時間0分'];

    $html = homeMonthHtml();
    expect(homeMonthTimes($html))->toBe($expected)
        // 求め方と、祝日も平日として数えることを添える
        ->and(homeMonthTexts($html, '//p[starts-with(., "'.HOME_MONTH_EXPLANATION.'")]'))->toHaveCount(1)
        ->and($html)->toContain('平日は、契約の期間内の月曜から金曜を、祝日も含めて数えます。')
        // 狭い画面で送らずに押せるよう、作業開始のボタンより下に出す
        ->and(homeMonthTexts($html, '//p[contains(., "月の累計 ")]/preceding::button[ancestor::main]'))->toBe(['作業開始']);

    homeMonthTravel('2027-02-16 09:00:00');
    expect(homeMonthTimes(homeMonthHtml()))->toBe($expected);
});

test('[U3-2] 月末見込みは、契約の期間内の平日で割り、1分未満を切り捨てる', function (array $segments, string $start, string $end, ?int $expected) {
    /** @var list<array{string, string, string|null}> $segments */
    expect(MonthEndProjection::minutes(homeMonthSegments($segments), CarbonImmutable::parse($start), CarbonImmutable::parse($end)))->toBe($expected);
})->with([
    // 15〜17日の平日3日で12時間、15日からの平日は10日 → 40時間
    '2月15日に始まる契約は15日から数える' => [[['2027-02-15', '09:00:00', '17:00:00'], ['2027-02-17', '09:00:00', '13:00:00']], '2027-02-15', '2027-04-30', 2400],
    // 1〜5日の平日5日で10時間、19日までの平日は15日 → 30時間
    '2月19日に終わる契約は19日まで数える' => [[['2027-02-01', '09:00:00', '14:00:00'], ['2027-02-05', '09:00:00', '14:00:00']], '2027-01-01', '2027-02-19', 1800],
    // 8〜10日の平日3日で6時間、8〜19日の平日は10日 → 20時間
    '月の途中で始まって終わる契約は、その間だけ数える' => [[['2027-02-10', '09:00:00', '15:00:00']], '2027-02-08', '2027-02-19', 1200],
    // 13日（土）までの平日は10日で10時間 → 20時間
    '最後の記録が土曜なら、その日までの平日で割る' => [[['2027-02-12', '09:00:00', '14:00:00'], ['2027-02-13', '09:00:00', '14:00:00']], '2027-01-01', '2027-04-30', 1200],
    // 14日（日）までの平日も10日
    '最後の記録が日曜でも、その日までの平日で割る' => [[['2027-02-14', '09:00:00', '19:00:00']], '2027-01-01', '2027-04-30', 1200],
    // 5日までの平日5日で5時間 → 20時間（10日の作業中の区間を最後の日にすると12時間30分）
    '作業中の区間は、最後に記録した日にも入らない' => [[['2027-02-05', '09:00:00', '14:00:00'], ['2027-02-10', '09:00:00', null]], '2027-01-01', '2027-04-30', 1200],
    // 1〜3日の平日3日で100分 → 666分と3分の2（先に割って切り捨てると660分、四捨五入なら667分）
    '割り切れない値は、1分未満だけを切り捨てる' => [[['2027-02-03', '09:00:00', '10:40:00']], '2027-01-01', '2027-04-30', 666],
    // 1日だけの平日1日で7時間30分 → 150時間
    '月の初日の平日だけの記録' => [[['2027-02-01', '09:00:00', '16:30:00']], '2027-01-01', '2027-04-30', 9000],
    '月の最後の平日まで記録すれば、見込みは累計と同じ' => [[['2027-02-26', '09:00:00', '16:01:00']], '2027-01-01', '2027-04-30', 421],
    '月の末日の日曜に記録しても、見込みは累計と同じ' => [[['2027-02-28', '09:00:00', '16:01:00']], '2027-01-01', '2027-04-30', 421],
    // 5月は1日が土曜で平日21日。3日（月）までの平日は1日で2時間 → 42時間
    '土日で始まる月は、最初の月曜から数える' => [[['2027-05-01', '09:00:00', '10:00:00'], ['2027-05-03', '09:00:00', '10:00:00']], '2027-01-01', '2027-06-30', 2520],
    // 途中終了で期間外になった10日の3時間も累計に入れ、期間内の平日7日（1〜9日）の全部で割る → 累計と同じ7時間
    '最後の記録が契約の終了日より後なら、見込みは累計と同じ' => [[['2027-02-08', '09:00:00', '13:00:00'], ['2027-02-10', '09:00:00', '12:00:00']], '2027-01-01', '2027-02-09', 420],
    '長さが0分の区間だけなら、見込みは0分' => [[['2027-02-03', '09:00:00', '09:00:00']], '2027-01-01', '2027-04-30', 0],
]);

test('[U3-3] 終わった区間が無いか、最後に記録した日までに契約の期間内の平日が無ければ、月末見込みは求めない（0で割らない）', function (array $segments, string $start, string $end) {
    /** @var list<array{string, string, string|null}> $segments */
    expect(MonthEndProjection::minutes(homeMonthSegments($segments), CarbonImmutable::parse($start), CarbonImmutable::parse($end)))->toBeNull();
})->with([
    '記録が無い' => [[], '2027-01-01', '2027-04-30'],
    '作業中の区間だけ' => [[['2027-02-10', '09:00:00', null]], '2027-01-01', '2027-04-30'],
    '月初の土日だけの記録' => [[['2027-05-01', '09:00:00', '10:00:00'], ['2027-05-02', '09:00:00', '10:00:00']], '2027-01-01', '2027-06-30'],
    '土曜に始まる契約の、最初の土日だけの記録' => [[['2027-02-14', '09:00:00', '10:00:00']], '2027-02-13', '2027-04-30'],
    '土日だけの契約' => [[['2027-02-14', '09:00:00', '10:00:00']], '2027-02-13', '2027-02-14'],
    '契約の開始日より前の記録だけ' => [[['2027-02-10', '09:00:00', '10:00:00']], '2027-02-15', '2027-04-30'],
    '前の月に終わった契約の記録' => [[['2027-02-10', '09:00:00', '10:00:00']], '2027-01-01', '2027-01-31'],
]);

test('[U3-2] ホームの見込みも、契約の期間と作業終了のある区間だけで求める', function () {
    $engineer = homeMonthLogin();
    homeMonthTravel('2027-02-18 10:00:00');
    // 1〜17日の平日13日で13時間、19日までの平日は15日 → 15時間
    $a = homeMonthContract($engineer, '案件A', end: '2027-02-19');
    homeMonthRecord($a, '2027-02-17', '09:00:00', '22:00:00');
    // 15〜17日の平日3日で12時間、15日からの平日は10日 → 40時間
    $b = homeMonthContract($engineer, '案件B', start: '2027-02-15');
    homeMonthRecord($b, '2027-02-17', '09:00:00', '21:00:00');
    homeMonthRecord($b, '2027-02-18', '09:00:00', null);

    expect(homeMonthTimes(homeMonthHtml()))->toBe([
        '2027年2月の累計 13時間0分', '月末見込み 15時間0分',
        '2027年2月の累計 12時間0分', '月末見込み 40時間0分',
    ]);
});

test('[U3-2] 途中終了で今日が期間外になった契約も、作業中の間はホームに出て、期間外の記録も累計に入り、見込みは累計と同じになる', function () {
    $a = homeMonthContract(homeMonthLogin());
    homeMonthRecord($a, '2027-02-08', '09:00:00', '13:00:00');
    homeMonthRecord($a, '2027-02-12', '09:00:00', '12:00:00');
    homeMonthRecord($a, '2027-02-12', '19:00:00', null);
    app(EndContractEarly::class)->handle($a, OpenedRows::key($a), CarbonImmutable::parse('2027-02-09'));

    expect(homeMonthTimes(homeMonthHtml()))->toBe(['2027年2月の累計 7時間0分', '月末見込み 7時間0分']);
});

test('[U3-3] 見込みを求められない月は、時間の代わりに「まだ出せません」と出す', function (?string $date, ?string $end, string $total) {
    homeMonthTravel('2027-05-02 20:00:00');
    $a = homeMonthContract(homeMonthLogin(), end: '2027-06-30');
    if ($date !== null) {
        homeMonthRecord($a, $date, '09:00:00', $end);
    }

    expect(homeMonthTimes(homeMonthHtml()))->toBe(["2027年5月の累計 {$total}", '月末見込み まだ出せません']);
})->with([
    '記録が無い' => [null, null, '0時間0分'],
    '作業中の区間だけ' => ['2027-05-02', null, '0時間0分'],
    '月初の土日だけの記録' => ['2027-05-01', '11:00:00', '2時間0分'],
]);

test('[U3-3] 提出済み・確認済みの月は、見込みも求め方も出さず、報告に残した合計と状態を出す', function (WorkReportStatus $status, string $label) {
    $a = homeMonthContract(homeMonthLogin());
    homeMonthRecordSixDays($a);
    // 記録の和（48時間）でなく報告の合計を出すことを、違う値を置いて確かめる
    WorkReport::factory()->for($a)->createOne(['target_month' => '2027-02-01', 'status' => $status, 'total_minutes' => 2885]);

    $html = homeMonthHtml();
    expect(homeMonthTimes($html))->toBe(['2027年2月の合計 48時間5分'])
        ->and(homeMonthTexts($html, '//p[contains(., "2027年2月の稼働報告は'.$label.'なので")]'))->toHaveCount(1)
        ->and($html)->not->toContain('見込み');
})->with([
    '提出済み' => [WorkReportStatus::Submitted, '提出済み'],
    '確認済み' => [WorkReportStatus::Confirmed, '確認済み'],
]);

test('[U3-3] 差戻しの月と、前の月だけが提出済みの契約は、今の記録の累計と見込みを出す', function (WorkReportStatus $status, string $month) {
    $a = homeMonthContract(homeMonthLogin());
    homeMonthRecordSixDays($a);
    WorkReport::factory()->for($a)->createOne(['target_month' => $month, 'status' => $status]);

    expect(homeMonthTimes(homeMonthHtml()))->toBe(['2027年2月の累計 48時間0分', '月末見込み 96時間0分']);
})->with([
    '差戻し' => [WorkReportStatus::Returned, '2027-02-01'],
    '前の月が提出済み' => [WorkReportStatus::Submitted, '2027-01-01'],
]);

test('[U3-3] 契約が2件で片方だけ提出済みなら、契約ごとに合計か累計と見込みを出し、求め方は1回だけ出す', function () {
    $engineer = homeMonthLogin();
    $a = homeMonthContract($engineer);
    homeMonthRecord($a, '2027-02-01');
    WorkReport::factory()->for($a)->createOne(['target_month' => '2027-02-01', 'total_minutes' => 480]);
    homeMonthRecordSixDays(homeMonthContract($engineer, '案件B'));

    $html = homeMonthHtml();
    expect(homeMonthTimes($html))->toBe(['2027年2月の合計 8時間0分', '2027年2月の累計 48時間0分', '月末見込み 96時間0分'])
        ->and(homeMonthTexts($html, '//p[starts-with(., "'.HOME_MONTH_EXPLANATION.'")]'))->toHaveCount(1)
        // 作業開始へのリンクは、記録が増えても押せるよう、カードより上のまま
        ->and(homeMonthTexts($html, '//section/preceding::a[.="作業開始"]'))->toHaveCount(1);
});

test('[U3-4] ホームは、契約・記録・報告が増えても問い合わせの数が変わらず、全列と契約の条件の列を読まない', function () {
    $engineer = homeMonthLogin();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $counts = [];
    foreach ([1, 3] as $contracts) {
        for ($i = 0; $i < $contracts; $i++) {
            $contract = homeMonthContract($engineer);
            homeMonthRecordSixDays($contract);
            WorkReport::factory()->for($contract)->createOne(['target_month' => '2027-02-01', 'status' => WorkReportStatus::Returned]);
        }
        // 前の要求で読んだ関連を持ち越さないよう、ユーザーを読み直す
        actingAs($engineer->user()->sole());
        $queries = [];
        NarrowSelect::assertNarrow(fn () => homeMonthHtml(), ['contracts', 'projects', 'clients', 'work_records', 'work_reports']);
        $counts[] = count($queries);
        foreach (['rate', 'settlement', 'payment_terms'] as $column) {
            expect(implode(' ', $queries))->not->toContain($column);
        }
    }
    expect($counts[1])->toBe($counts[0]);
});
