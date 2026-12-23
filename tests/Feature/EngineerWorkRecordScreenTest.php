<?php

use App\Actions\AddWorkRecord;
use App\Actions\CloseWorkRecord;
use App\Actions\WorkRecordRules;
use App\Enums\ContractPartyType;
use App\Enums\UserRole;
use App\Exceptions\WorkRecordRuleViolationException;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkRecord;
use App\View\Notice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\NarrowSelect;
use Tests\Support\PageHeading;
use Tests\Support\PolicyProbe;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\followingRedirects;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;
use function Pest\Laravel\travelTo;

// 「稼働」の画面・手動入力（ExecPlan 015 U1）と、作業終了の無い区間を閉じる画面（同 U2。work-record-and-report-design.md「3.5」「3.6」、open-questions.md「2.1」「7.16」）。
// テストの名前の先頭の [U1-n]・[U2-n] は、ExecPlan の受け入れ条件の [U1]・[U2] の n 行目（[U1-7] のホームは EngineerHomeScreenTest）。
// 「今」は断らなければ2027年2月10日 10時0分（日本時間）。契約 A は1月1日〜1月31日（終了済み）、契約 B は2月1日〜3月31日

uses(RefreshDatabase::class);

/** 出してはいけない催促・警告の語（013 の [U3] と同じ） */
const WORK_MONTH_FORBIDDEN_WORDS = ['遅刻', '早退', '残業', '未記録', '未入力', '押し忘れ'];

const WORK_MONTH_EMPTY = 'この月の稼働記録はありません。';

beforeEach(fn () => workMonthTravel('2027-02-10 10:00:00'));

function workMonthTravel(string $time): void
{
    travelTo(CarbonImmutable::parse($time, 'Asia/Tokyo'));
}

/**
 * エンジニア（User と Engineer）を作ってログインする
 */
function workMonthLogin(): Engineer
{
    $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly())->createOne();
    actingAs($engineer->user()->sole());

    return $engineer;
}

/**
 * $engineer の契約 A（agent_engineer の1月1日〜1月31日）を作る
 *
 * @param  array<string, mixed>  $attributes
 */
function workMonthContract(Engineer $engineer, string $title = '案件A', array $attributes = []): Contract
{
    return Contract::factory()
        ->for(Project::factory()->for(Client::factory()->state(['name' => $title.'の会社']))->state(['title' => $title]))
        ->for($engineer)
        ->createOne([
            'contract_party_type' => ContractPartyType::AgentEngineer,
            'start_date' => '2027-01-01',
            'end_date' => '2027-01-31',
            ...$attributes,
        ]);
}

/**
 * $engineer の契約 B（2月1日〜3月31日）を作る
 */
function workMonthContractB(Engineer $engineer): Contract
{
    return workMonthContract($engineer, '案件B', ['start_date' => '2027-02-01', 'end_date' => '2027-03-31']);
}

/**
 * 手動入力で送る値
 *
 * @return array<string, string>
 */
function workMonthInput(Contract|int $contract, string $date, string $start, string $end): array
{
    return ['contract_id' => (string) ($contract instanceof Contract ? $contract->id : $contract), 'work_date' => $date, 'start_time' => $start, 'end_time' => $end];
}

/**
 * 手動入力を画面から送り、移り先の HTML を返す
 *
 * @param  array<string, mixed>  $input
 */
function workMonthSend(array $input): string
{
    return (string) followingRedirects()->from(route('engineer.work-records.create'))->post(route('engineer.work-records.store'), $input)->assertOk()->getContent();
}

function workMonthHtml(?string $month = null): string
{
    return (string) get(route('engineer.work-records.index', $month === null ? [] : ['month' => $month]))->assertOk()->getContent();
}

/**
 * 本文の枠の中で、XPath に当たる要素の文字（空白の並びは1つにまとめる）
 *
 * @return list<string>
 */
function workMonthTexts(string $html, string $xpath): array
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
 * 誤りの文
 *
 * @return list<string>
 */
function workMonthErrors(string $html): array
{
    return workMonthTexts($html, '//*[@role="alert"]');
}

/**
 * 通知表示の文
 *
 * @return list<string>
 */
function workMonthNotices(string $html): array
{
    return workMonthTexts($html, '//*[@role="'.Notice::ROLE.'"]');
}

/**
 * 契約の候補の値（選び忘れの空の選択肢を含む）
 *
 * @return list<string>
 */
function workMonthOptions(string $html): array
{
    return workMonthTexts($html, '//select[@name="contract_id"]/option/@value');
}

/**
 * DB に保存された区間（契約・日付・開始・終了。id の順）
 *
 * @return list<array{int, string, string, string|null}>
 */
function workMonthSegments(): array
{
    return array_values(DB::table('work_records')->orderBy('id')->get(['contract_id', 'work_date', 'start_time', 'end_time'])
        ->map(function (object $row): array {
            /** @var object{contract_id: int|string, work_date: string, start_time: string, end_time: string|null} $row */
            return [(int) $row->contract_id, $row->work_date, $row->start_time, $row->end_time];
        })
        ->all());
}

/**
 * 手動入力が拒否され、誤りの文が $errors だけ出て、入れた値が画面に残り、区間が変わらないことを確かめる
 *
 * @param  array<string, string>  $input
 * @param  list<string>  $errors
 */
function expectWorkMonthRejected(array $input, array $errors): void
{
    $before = workMonthSegments();
    $html = workMonthSend($input);

    PageHeading::assertOne($html, '手動入力');
    expect(workMonthErrors($html))->toBe($errors)
        ->and(workMonthNotices($html))->toBe([])
        ->and(workMonthTexts($html, '//option[@selected]/@value'))->toBe([$input['contract_id']]);
    foreach (['work_date', 'start_time', 'end_time'] as $name) {
        expect(workMonthTexts($html, "//input[@name=\"{$name}\"]/@value"))->toBe([$input[$name]]);
    }
    expect(workMonthSegments())->toBe($before);
}

/**
 * 手動入力が通り、区間が1件増えることを確かめる
 */
function expectWorkMonthAdded(Contract $contract, string $date, string $start, string $end): void
{
    $before = workMonthSegments();
    $html = workMonthSend(workMonthInput($contract, $date, $start, $end));

    expect(workMonthErrors($html))->toBe([])
        ->and(workMonthNotices($html))->toHaveCount(1)
        ->and(workMonthSegments())->toBe([...$before, [$contract->id, $date, $start.':00', $end.':00']]);
}

/**
 * 作業終了の無い区間を作る
 */
function workMonthOpenRecord(Contract $contract, string $date, string $start = '09:00:00'): WorkRecord
{
    return WorkRecord::factory()->for($contract)->inProgress()->createOne(['work_date' => $date, 'start_time' => $start]);
}

/**
 * 作業終了を入れる画面の URL（送り先も同じ）
 */
function workMonthCloseUrl(WorkRecord|int $record): string
{
    return route('engineer.work-records.close.edit', $record);
}

/**
 * 作業終了を画面から送り、移り先の HTML を返す
 *
 * @param  array<string, mixed>  $input
 */
function workMonthClose(WorkRecord $record, array $input): string
{
    return (string) followingRedirects()->from(workMonthCloseUrl($record))->put(workMonthCloseUrl($record), $input)->assertOk()->getContent();
}

/**
 * 作業終了が拒否され、同じ画面に誤りの文が $error だけ出て、入れた値が残り、区間が変わらないことを確かめる
 */
function expectWorkMonthCloseRejected(WorkRecord $record, string $end, string $error): void
{
    $before = workMonthSegments();
    $html = workMonthClose($record, ['end_time' => $end]);

    PageHeading::assertOne($html, '作業終了を入れる');
    expect(workMonthErrors($html))->toBe([$error])
        ->and(workMonthNotices($html))->toBe([])
        ->and(workMonthTexts($html, '//input[@name="end_time"]/@value'))->toBe([$end])
        ->and(workMonthSegments())->toBe($before);
}

test('[U1-1] 終わった契約 A の1月30日に2つの区間を続けて足すと、入れた値のとおりに保存され、1月の画面に日の合計と月の合計が出る', function () {
    $a = workMonthContract(workMonthLogin(), '案件 <b>A</b>');

    $january = workMonthHtml('2027-01');
    expect($january)->toContain(WORK_MONTH_EMPTY)
        ->and(workMonthTexts($january, '//a[.="手動入力"]/@href'))->toBe([route('engineer.work-records.create')]);

    $form = (string) get(route('engineer.work-records.create'))->assertOk()->getContent();
    expect(workMonthTexts($form, '//select[@name="contract_id"]/option'))->toBe(['選んでください', '案件 <b>A</b>（案件 <b>A</b>の会社、2027年1月1日〜2027年1月31日）'])
        ->and($form)->not->toContain('<b>');

    post(route('engineer.work-records.store'), workMonthInput($a, '2027-01-30', '13:00', '18:00'))
        ->assertRedirect(route('engineer.work-records.index', ['month' => '2027-01']));
    $html = workMonthSend(workMonthInput($a, '2027-01-30', '09:00', '12:00'));

    expect(workMonthSegments())->toBe([
        [$a->id, '2027-01-30', '13:00:00', '18:00:00'],
        [$a->id, '2027-01-30', '09:00:00', '12:00:00'],
    ])
        ->and(workMonthNotices($html))->toBe(['稼働記録を足しました（1月30日（土） 9:00〜12:00）'])
        ->and(workMonthErrors($html))->toBe([])
        ->and(workMonthTexts($html, '//h2'))->toBe(['2027年1月の稼働記録'])
        ->and(workMonthTexts($html, '//dl[1]//dd'))->toBe(['案件 <b>A</b>', '案件 <b>A</b>の会社', '2027年1月1日〜2027年1月31日', '8時間0分'])
        ->and(workMonthTexts($html, '//dl[2]/div/*'))->toBe(['1月30日（土）', '9:00〜12:00 13:00〜18:00 合計 8時間0分'])
        ->and(workMonthTexts($html, '//a[.="手動入力"]'))->toHaveCount(1);
});

test('[U1-2] 契約の期間の両端の日は足せ、期間の外の日は期間外の文で拒否される', function () {
    $engineer = workMonthLogin();
    $a = workMonthContract($engineer);
    $b = workMonthContractB($engineer);

    expectWorkMonthAdded($a, '2027-01-31', '09:00', '12:00');
    expectWorkMonthRejected(workMonthInput($a, '2027-02-01', '09:00', '12:00'), [AddWorkRecord::OUT_OF_PERIOD]);
    expectWorkMonthAdded($a, '2027-01-01', '09:00', '12:00');
    expectWorkMonthRejected(workMonthInput($a, '2026-12-31', '09:00', '12:00'), [AddWorkRecord::OUT_OF_PERIOD]);
    expectWorkMonthRejected(workMonthInput($b, '2027-01-31', '09:00', '12:00'), [AddWorkRecord::OUT_OF_PERIOD]);
    expectWorkMonthAdded($b, '2027-02-01', '09:00', '12:00');
    expectWorkMonthAdded($b, '2027-02-10', '08:00', '09:00');
    expect(AddWorkRecord::OUT_OF_PERIOD)->toContain('期間の外');
});

test('[U1-3] 今日より後の日付と、今日の今より後の時刻は拒否され、今の分までは足せる', function () {
    $b = workMonthContractB(workMonthLogin());
    // 秒は捨てて比べる
    workMonthTravel('2027-02-10 10:00:59');

    expectWorkMonthRejected(workMonthInput($b, '2027-02-11', '09:00', '09:30'), [WorkRecordRules::IN_FUTURE]);
    expectWorkMonthRejected(workMonthInput($b, '2027-02-10', '10:01', '10:01'), [WorkRecordRules::IN_FUTURE]);
    expectWorkMonthRejected(workMonthInput($b, '2027-02-10', '09:00', '10:01'), [WorkRecordRules::IN_FUTURE]);
    expectWorkMonthAdded($b, '2027-02-10', '09:00', '10:00');
});

test('[U1-3] 今日は日本時間で決める（協定世界時でまだ前日の時刻でも、日本時間の今日の記録を足せる）', function () {
    $b = workMonthContractB(workMonthLogin());
    workMonthTravel('2027-02-10 00:30:00');

    expectWorkMonthAdded($b, '2027-02-10', '00:00', '00:30');
    expectWorkMonthRejected(workMonthInput($b, '2027-02-10', '00:00', '00:31'), [WorkRecordRules::IN_FUTURE]);
});

test('[U1-3] 作業開始より前の作業終了は拒否され、同じ時刻と 0:00〜23:59 は足せる', function () {
    $a = workMonthContract(workMonthLogin());

    expectWorkMonthRejected(workMonthInput($a, '2027-01-30', '09:00', '08:59'), [WorkRecordRules::END_BEFORE_START]);
    expectWorkMonthAdded($a, '2027-01-30', '09:00', '09:00');
    expectWorkMonthAdded($a, '2027-01-29', '00:00', '23:59');

    expect(workMonthTexts(workMonthHtml('2027-01'), '//dl[2]/div/*'))->toBe([
        '1月29日（金）', '0:00〜23:59 合計 23時間59分',
        '1月30日（土）', '9:00〜9:00 合計 0時間0分',
    ]);
});

test('[U1-3] 空の欄と、日付・時刻の形でない値は、その欄の誤りの文で拒否される', function (string $name, string $value, string $message) {
    $a = workMonthContract(workMonthLogin());

    expectWorkMonthRejected([...workMonthInput($a, '2027-01-30', '09:00', '12:00'), $name => $value], [$message]);
})->with([
    '日付が空' => ['work_date', '', '日付を入力してください。'],
    '契約が空' => ['contract_id', '', '契約を選んでください。'],
    '作業開始が空' => ['start_time', '', '作業開始を入力してください。'],
    '作業終了が空' => ['end_time', '', '作業終了を入力してください。'],
    '日付の形でない' => ['work_date', '2027/01/30', '日付は日付（例: 2027-04-01）で入力してください。'],
    '無い日付' => ['work_date', '2027-01-32', '日付は日付（例: 2027-04-01）で入力してください。'],
    '時刻の形でない作業開始' => ['start_time', '9時', '作業開始は時刻（例: 09:00）で入力してください。'],
    '秒のある作業開始' => ['start_time', '09:00:30', '作業開始は時刻（例: 09:00）で入力してください。'],
    '24:00 の作業終了' => ['end_time', '24:00', '作業終了は時刻（例: 09:00）で入力してください。'],
]);

test('[U1-3] 欄が無い・配列・整数でない契約でも、誤りの文が出て、記録は増えず、例外で落ちない', function () {
    workMonthContract(workMonthLogin());

    expect(workMonthErrors(workMonthSend([])))->toHaveCount(4)
        ->and(workMonthErrors(workMonthSend(['contract_id' => ['1'], 'work_date' => ['x'], 'start_time' => ['x'], 'end_time' => ['x']])))->toHaveCount(4)
        ->and(workMonthErrors(workMonthSend(['contract_id' => 'x', 'work_date' => '2027-01-30', 'start_time' => '09:00', 'end_time' => '12:00'])))->toBe(['契約は選択肢から選んでください。'])
        ->and(workMonthSegments())->toBe([]);
});

test('[U1-4] 同じ区間の2つ目は拒否されて1件のまま。一部だけ重なる区間、ほかの日と契約の同じ時刻、作業終了の無い区間と同じ作業開始は足せる', function () {
    $engineer = workMonthLogin();
    $a = workMonthContract($engineer);
    $other = workMonthContract($engineer, '案件C', ['contract_party_type' => ContractPartyType::ClientEngineerDirect]);
    WorkRecord::factory()->for($a)->inProgress()->createOne(['work_date' => '2027-01-30', 'start_time' => '09:00:00']);

    expectWorkMonthAdded($a, '2027-01-30', '09:00', '12:00');
    expectWorkMonthRejected(workMonthInput($a, '2027-01-30', '09:00', '12:00'), [AddWorkRecord::DUPLICATE]);

    expectWorkMonthAdded($a, '2027-01-30', '09:00', '11:00');
    expectWorkMonthAdded($a, '2027-01-30', '10:00', '12:00');
    expectWorkMonthAdded($a, '2027-01-29', '09:00', '12:00');
    expectWorkMonthAdded($other, '2027-01-30', '09:00', '12:00');
});

test('[U1-5] 他人の契約・本人の agent_client の契約・無い契約は、同じ応答で拒否され、記録は増えない。候補にも出ない', function () {
    $engineer = workMonthLogin();
    $a = workMonthContract($engineer);
    $direct = workMonthContract($engineer, '案件C', ['contract_party_type' => ContractPartyType::ClientEngineerDirect]);
    $agentClient = workMonthContract($engineer, '当事者でない案件', ['contract_party_type' => ContractPartyType::AgentClient]);
    $others = workMonthContract(Engineer::factory()->createOne(), 'ほかの人の案件');
    $missing = $others->id + 1000;

    $form = (string) get(route('engineer.work-records.create'))->assertOk()->getContent();
    expect(workMonthOptions($form))->toBe(['', (string) $a->id, (string) $direct->id])
        ->and($form)->not->toContain('当事者でない案件')
        ->and($form)->not->toContain('ほかの人の案件');

    // 規則に合う値でも、ほかの規則（期間外・未来・同じ区間）に当たる値でも、契約の有無で応答が変わらない
    WorkRecord::factory()->for($others)->createOne(['work_date' => '2027-01-30', 'start_time' => '09:00:00', 'end_time' => '12:00:00']);
    $before = workMonthSegments();
    foreach (['2027-01-30', '2026-12-31', '2027-02-11'] as $date) {
        $pages = [];
        foreach ([$agentClient, $others, $missing] as $contract) {
            $html = workMonthSend(workMonthInput($contract, $date, '09:00', '12:00'));
            expect(workMonthErrors($html))->toBe([$date === '2027-02-11' ? WorkRecordRules::IN_FUTURE : WorkRecordRules::NOT_OWN]);
            $pages[] = workMonthTexts($html, '');
        }
        expect($pages[1])->toBe($pages[0])
            ->and($pages[2])->toBe($pages[0]);
    }
    expect(workMonthSegments())->toBe($before);
});

test('[U1-6] 月の画面には、本人の選んだ月の記録だけが、契約ごと・日ごとに出る。作業終了の無い区間は、今日のものは作業中、前の日のものは作業終了なしと出て、合計に入らない', function () {
    $engineer = workMonthLogin();
    // 開始日の順に出る（作る順と逆にする）
    $b = workMonthContractB($engineer);
    $a = workMonthContract($engineer);
    $c = workMonthContract($engineer, '案件C', ['contract_party_type' => ContractPartyType::ClientEngineerDirect, 'start_date' => '2027-01-02', 'end_date' => '2027-03-31']);
    $agentClient = workMonthContract($engineer, '当事者でない案件', ['contract_party_type' => ContractPartyType::AgentClient]);
    $others = workMonthContract(Engineer::factory()->createOne(), 'ほかの人の案件');
    foreach ([
        [$a, '2027-01-31', '09:00:00', '12:00:00'],
        [$a, '2027-01-01', '13:00:00', null],
        [$a, '2027-01-01', '09:05:00', '10:00:00'],
        [$c, '2027-01-15', '09:00:00', '10:30:00'],
        [$c, '2027-02-01', '01:11:00', '01:12:00'],
        [$c, '2026-12-31', '01:13:00', '01:14:00'],
        [$b, '2027-02-09', '09:00:00', null],
        [$b, '2027-02-10', '09:30:00', null],
        [$agentClient, '2027-01-15', '02:22:00', '02:23:00'],
        [$others, '2027-01-15', '03:33:00', '03:34:00'],
    ] as [$contract, $date, $start, $end]) {
        WorkRecord::factory()->for($contract)->createOne(['work_date' => $date, 'start_time' => $start, 'end_time' => $end]);
    }

    $january = workMonthHtml('2027-01');
    expect(workMonthTexts($january, '//dl[1]//dd'))->toBe([
        '案件A', '案件Aの会社', '2027年1月1日〜2027年1月31日', '3時間55分（作業終了の無い区間は含みません）',
        '案件C', '案件Cの会社', '2027年1月2日〜2027年3月31日', '1時間30分',
    ])
        ->and(workMonthTexts($january, '//dl[2]/div/*'))->toBe([
            '1月1日（金）', '9:05〜10:00 13:00〜（作業終了なし） 作業終了を入れる 合計 0時間55分（作業終了の無い区間は含みません）',
            '1月31日（日）', '9:00〜12:00 合計 3時間0分',
            '1月15日（金）', '9:00〜10:30 合計 1時間30分',
        ])
        ->and(array_map(null, workMonthTexts($january, '//a'), workMonthTexts($january, '//a/@href')))->toBe([
            ['手動入力', route('engineer.work-records.create')],
            ['前の月（2026年12月）', route('engineer.work-records.index', ['month' => '2026-12'])],
            ['次の月（2027年2月）', route('engineer.work-records.index', ['month' => '2027-02'])],
            ['作業終了を入れる', workMonthCloseUrl(WorkRecord::query()->where('start_time', '13:00:00')->sole())],
        ]);

    // 既定は今日の月
    $february = workMonthHtml();
    PageHeading::assertOne($february, '稼働');
    expect($february)->toContain('<title>稼働</title>')
        ->and($february)->toBe(workMonthHtml('2027-02'))
        ->and(workMonthTexts($february, '//h2'))->toBe(['2027年2月の稼働記録'])
        ->and(workMonthTexts($february, '//dl[2]/div/*'))->toBe([
            '2月1日（月）', '1:11〜1:12 合計 0時間1分',
            '2月9日（火）', '9:00〜（作業終了なし） 作業終了を入れる 合計 0時間0分（作業終了の無い区間は含みません）',
            '2月10日（水）', '9:30〜作業中 作業終了を入れる 合計 0時間0分（作業終了の無い区間は含みません）',
        ]);
});

test('[U1-6] 既定の月は日本時間で決める（協定世界時でまだ前の月の時刻でも、日本時間の今日の月が出る）', function () {
    workMonthLogin();
    workMonthTravel('2027-02-01 00:30:00');

    expect(workMonthTexts(workMonthHtml(), '//h2'))->toBe(['2027年2月の稼働記録']);
});

test('[U1-6] 月の値が年月の形でなければ 404', function (string $query) {
    workMonthLogin();

    get('/engineer/work-records?'.$query)->assertNotFound();
})->with(['month=', 'month=2027', 'month=2027-13', 'month=2027-00', 'month=2027-1', 'month=2027-01-01', 'month=0000-01', 'month=abc', 'month[]=2027-01', 'month=2027-01%0A1']);

test('[U1-6] 記録の無い月と、Engineer の無いエンジニアのロールのユーザーは空状態になる', function (bool $hasEngineer) {
    $others = workMonthContract(Engineer::factory()->createOne(), 'ほかの人の案件');
    WorkRecord::factory()->for($others)->createOne(['work_date' => '2027-01-15']);
    $hasEngineer ? workMonthContract(workMonthLogin()) : actingAs(User::factory()->engineerRoleOnly()->createOne());

    foreach ([null, '2027-01'] as $month) {
        $html = workMonthHtml($month);
        expect($html)->toContain(WORK_MONTH_EMPTY)
            ->and($html)->not->toContain('案件')
            ->and($html)->not->toContain('準備中');
    }
})->with(['記録の無いエンジニア' => [true], 'Engineer の無いユーザー' => [false]]);

test('[U1-8] 「稼働」と手動入力は、エンジニアのほかのロールには 403、未ログインならログイン画面へ送られ、記録しない', function () {
    $input = workMonthInput(workMonthContract(Engineer::factory()->createOne()), '2027-01-30', '09:00', '12:00');
    $routes = [route('engineer.work-records.index'), route('engineer.work-records.create')];

    foreach ($routes as $url) {
        get($url)->assertRedirect('/login');
    }
    post(route('engineer.work-records.store'), $input)->assertRedirect('/login');

    foreach ([UserRole::Owner, UserRole::Agent, UserRole::ClientContact] as $role) {
        actingAs(User::factory()->createOne(['role' => $role]));
        foreach ($routes as $url) {
            get($url)->assertForbidden();
        }
        post(route('engineer.work-records.store'), $input)->assertForbidden();
    }
    expect(workMonthSegments())->toBe([]);
});

test('[U1-8] Engineer の無いエンジニアのロールのユーザーの手動入力は、誤りの文が出て、記録は増えず、例外で落ちない', function () {
    $contract = workMonthContract(Engineer::factory()->createOne());
    actingAs(User::factory()->engineerRoleOnly()->createOne());

    $html = workMonthSend(workMonthInput($contract, '2027-01-30', '09:00', '12:00'));

    expect(workMonthErrors($html))->toBe([WorkRecordRules::NOT_OWN])
        ->and($html)->toContain('稼働記録を付けられる契約がありません。');
    expect(workMonthSegments())->toBe([]);
});

test('[U1-8] 手動入力は、操作のトランザクションだけを始め、エンジニアの行のロックを契約と記録の読み取りより先に取る', function () {
    $engineer = workMonthLogin();
    $a = workMonthContract($engineer);
    $begun = 0;
    Event::listen(TransactionBeginning::class, function () use (&$begun): void {
        $begun++;
    });
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = [$query->sql, $query->bindings];
    });

    post(route('engineer.work-records.store'), workMonthInput($a, '2027-01-30', '09:00', '12:00'))->assertSessionHas(Notice::SESSION_KEY);

    $locks = array_filter($queries, fn (array $query): bool => str_contains($query[0], 'for update'));
    $touches = array_keys(array_filter($queries, fn (array $query): bool => str_contains($query[0], '`contracts`') || str_contains($query[0], '`work_records`')));
    expect($begun)->toBe(1)
        ->and($locks)->toHaveCount(1)
        ->and(array_values($locks)[0][0])->toContain('from `engineers`')
        ->and(array_values($locks)[0][1])->toBe([$engineer->id])
        // 契約、同じ区間の有無、挿入
        ->and($touches)->toHaveCount(3)
        ->and($touches[0] ?? null)->toBeGreaterThan((int) array_key_first($locks));
});

test('[U1-9] 「稼働」と手動入力は、契約と記録が増えても問い合わせの数が変わらず、全列で読まない。契約の条件と催促の語も出ない', function (string $route, array $read) {
    /** @var list<string> $read */
    $engineer = workMonthLogin();
    $counts = [];
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    foreach ([1, 3] as $contracts) {
        for ($i = 0; $i < $contracts; $i++) {
            $contract = workMonthContractB($engineer);
            $contract->forceFill(['rate' => 7654321, 'settlement_min' => 143, 'settlement_max' => 187, 'payment_terms_days' => 47])->save();
            foreach (['2027-02-01', '2027-02-02'] as $date) {
                WorkRecord::factory()->for($contract)->createOne(['work_date' => $date]);
                WorkRecord::factory()->for($contract)->inProgress()->createOne(['work_date' => $date, 'start_time' => '13:00:00']);
            }
        }
        // 前の要求で読んだ関連を持ち越さないよう、ユーザーを読み直す
        actingAs($engineer->user()->sole());
        $count = 0;
        $html = (string) NarrowSelect::assertNarrow(fn () => get(route($route))->assertOk(), $read)->getContent();
        $counts[] = $count;

        $text = implode(' ', workMonthTexts($html, ''));
        expect($text)->toContain('案件Bの会社')
            ->toContain('時刻は精算の明細です。作業する時間帯を指定するものではありません。')
            ->toContain('記録は後からまとめて入れてもかまいません。');
        foreach ([...WORK_MONTH_FORBIDDEN_WORDS, '7,654,321', '7654321', '143', '187', '47', '単価', '精算幅', '支払いサイト'] as $value) {
            expect($text)->not->toContain($value);
        }
    }
    expect($counts[1])->toBe($counts[0]);
})->with([
    '稼働' => ['engineer.work-records.index', ['contracts', 'projects', 'clients', 'work_records']],
    '手動入力' => ['engineer.work-records.create', ['contracts', 'projects', 'clients']],
]);

test('[U2-1] 前日の作業終了の無い区間に作業終了を入れると、同じ区間が閉じて、その月の画面に日の合計が出る。理由は求めず、ほかの値は送っても変わらない', function () {
    $engineer = workMonthLogin();
    $a = workMonthContract($engineer);
    $b = workMonthContractB($engineer);
    $record = workMonthOpenRecord($b, '2027-02-09');

    expect(workMonthTexts(workMonthHtml(), '//a[.="作業終了を入れる"]/@href'))->toBe([workMonthCloseUrl($record)]);

    $form = (string) get(workMonthCloseUrl($record))->assertOk()->getContent();
    PageHeading::assertOne($form, '作業終了を入れる');
    expect(workMonthTexts($form, '//dd'))->toBe(['案件B', '案件Bの会社', '2月9日（火）', '9:00'])
        // 入れる欄は作業終了だけ（ほかは CSRF とメソッドの隠し欄）
        ->and(workMonthTexts($form, '//form//*[self::input or self::select or self::textarea]/@name'))->toBe(['_token', '_method', 'end_time'])
        ->and(workMonthTexts($form, '//a/@href'))->toBe([route('engineer.work-records.index', ['month' => '2027-02'])]);

    $html = workMonthClose($record, ['end_time' => '17:30', 'start_time' => '08:00', 'work_date' => '2027-01-30', 'contract_id' => (string) $a->id]);

    expect(workMonthSegments())->toBe([[$b->id, '2027-02-09', '09:00:00', '17:30:00']])
        ->and(WorkRecord::query()->sole()->id)->toBe($record->id)
        ->and(workMonthNotices($html))->toBe(['作業終了を記録しました（2月9日（火） 9:00〜17:30）'])
        ->and(workMonthErrors($html))->toBe([])
        ->and(workMonthTexts($html, '//h2'))->toBe(['2027年2月の稼働記録'])
        ->and(workMonthTexts($html, '//dl[2]/div/*'))->toBe(['2月9日（火）', '9:00〜17:30 合計 8時間30分'])
        ->and(workMonthTexts($html, '//a[.="作業終了を入れる"]'))->toBe([]);
});

test('[U2-1] 前の月の区間を閉じると、その区間の月の画面へ戻る', function () {
    $record = workMonthOpenRecord(workMonthContract(workMonthLogin()), '2027-01-30');

    put(workMonthCloseUrl($record), ['end_time' => '12:00'])->assertRedirect(route('engineer.work-records.index', ['month' => '2027-01']));
});

test('[U2-2] 作業開始より前の作業終了は拒否され、同じ時刻（0分）なら閉じられる', function () {
    $record = workMonthOpenRecord($b = workMonthContractB(workMonthLogin()), '2027-02-09');

    expectWorkMonthCloseRejected($record, '08:59', WorkRecordRules::END_BEFORE_START);
    workMonthClose($record, ['end_time' => '09:00']);
    expect(workMonthSegments())->toBe([[$b->id, '2027-02-09', '09:00:00', '09:00:00']]);
});

test('[U2-2] 今日の区間に今より後の作業終了は拒否され、今の分までなら閉じられる。前日の区間は今より後の時刻でも閉じられる', function () {
    $b = workMonthContractB(workMonthLogin());
    // 秒は捨てて比べる
    workMonthTravel('2027-02-10 10:00:59');
    $today = workMonthOpenRecord($b, '2027-02-10');
    $yesterday = workMonthOpenRecord($b, '2027-02-09');

    expectWorkMonthCloseRejected($today, '10:01', WorkRecordRules::IN_FUTURE);
    workMonthClose($today, ['end_time' => '10:00']);
    workMonthClose($yesterday, ['end_time' => '23:59']);
    expect(workMonthSegments())->toBe([
        [$b->id, '2027-02-10', '09:00:00', '10:00:00'],
        [$b->id, '2027-02-09', '09:00:00', '23:59:00'],
    ]);
});

test('[U2-2] 作業終了が空・時刻の形でない・配列・欄が無いなら、誤りの文が出て、区間は変わらず、例外で落ちない', function (array $input, string $message) {
    /** @var array<string, mixed> $input */
    $record = workMonthOpenRecord(workMonthContractB(workMonthLogin()), '2027-02-09');
    $before = workMonthSegments();

    $html = workMonthClose($record, $input);

    PageHeading::assertOne($html, '作業終了を入れる');
    expect(workMonthErrors($html))->toBe([$message])
        ->and(workMonthSegments())->toBe($before);
})->with([
    '空' => [['end_time' => ''], '作業終了を入力してください。'],
    '欄が無い' => [[], '作業終了を入力してください。'],
    '配列' => [['end_time' => ['17:30']], '作業終了は文字列で入力してください。'],
    '時刻の形でない' => [['end_time' => '24:00'], '作業終了は時刻（例: 09:00）で入力してください。'],
    '秒がある' => [['end_time' => '17:30:15'], '作業終了は時刻（例: 09:00）で入力してください。'],
]);

test('[U2-2] 途中終了で期間外になった契約の区間も閉じられる', function () {
    $b = workMonthContractB(workMonthLogin());
    $record = workMonthOpenRecord($b, '2027-02-09');
    $b->forceFill(['end_date' => '2027-02-08'])->save();

    get(workMonthCloseUrl($record))->assertOk();
    $html = workMonthClose($record, ['end_time' => '17:30']);

    expect(workMonthErrors($html))->toBe([])
        ->and(workMonthSegments())->toBe([[$b->id, '2027-02-09', '09:00:00', '17:30:00']]);
});

test('[U2-3] 画面を開いた後にボタンで作業終了が記録された区間へ送ると、その月の画面に誤りの文が出て、記録済みの作業終了は変わらない', function () {
    $b = workMonthContractB(workMonthLogin());
    $record = workMonthOpenRecord($b, '2027-02-10');
    get(workMonthCloseUrl($record))->assertOk();
    post(route('engineer.work-records.end.store', $b))->assertSessionHas(Notice::SESSION_KEY);

    foreach (['09:30', '10:00', '08:00'] as $end) {
        $html = workMonthClose($record, ['end_time' => $end]);

        PageHeading::assertOne($html, '稼働');
        expect(workMonthErrors($html))->toBe([CloseWorkRecord::ALREADY_ENDED])
            ->and(workMonthNotices($html))->toBe([])
            ->and(workMonthTexts($html, '//dl[2]/div/*'))->toBe(['2月10日（水）', '9:00〜10:00 合計 1時間0分'])
            ->and(workMonthSegments())->toBe([[$b->id, '2027-02-10', '09:00:00', '10:00:00']]);
    }

    // 閉じた区間の画面を開いても、同じ月の画面へ送る
    get(workMonthCloseUrl($record))->assertRedirect(route('engineer.work-records.index', ['month' => '2027-02']));
});

test('[U2-3] 作業終了の有無と契約のエンジニアは、渡された値でなく、ロックの中で読み直した値で決める', function (string $change, string $error) {
    $engineer = workMonthLogin();
    $b = workMonthContractB($engineer);
    $stale = workMonthOpenRecord($b, '2027-02-09');
    match ($change) {
        '作業終了' => WorkRecord::query()->whereKey($stale->id)->update(['end_time' => '12:00:00']),
        'エンジニア' => Contract::query()->whereKey($b->id)->update(['engineer_id' => Engineer::factory()->createOne()->id]),
        default => throw new LogicException($change),
    };
    $before = workMonthSegments();

    expect(fn () => app(CloseWorkRecord::class)->handle($engineer, $stale, '17:30:00', CarbonImmutable::now()))
        ->toThrow(WorkRecordRuleViolationException::class, $error)
        ->and(workMonthSegments())->toBe($before);
})->with([
    ['作業終了', CloseWorkRecord::ALREADY_ENDED],
    ['エンジニア', WorkRecordRules::NOT_OWN],
]);

test('[U2-4] 他人の記録・本人の agent_client の契約の記録・無い記録は、画面も送信も 404 で、区間は変わらない', function (bool $hasEngineer) {
    if ($hasEngineer) {
        $engineer = workMonthLogin();
        $agentClient = workMonthContract($engineer, '当事者でない案件', ['contract_party_type' => ContractPartyType::AgentClient]);
    } else {
        actingAs(User::factory()->engineerRoleOnly()->createOne());
        $agentClient = workMonthContract(Engineer::factory()->createOne(), '当事者でない案件', ['contract_party_type' => ContractPartyType::AgentClient]);
    }
    $others = workMonthContract(Engineer::factory()->createOne(), 'ほかの人の案件');
    $open = workMonthOpenRecord($others, '2027-01-30');
    $ids = [
        $open->id,
        workMonthOpenRecord($agentClient, '2027-01-30')->id,
        // 作業終了のある記録も、あることを漏らさない
        WorkRecord::factory()->for($others)->createOne(['work_date' => '2027-01-29'])->id,
        $open->id + 1000,
    ];
    $before = workMonthSegments();

    foreach ($ids as $id) {
        get(workMonthCloseUrl($id))->assertNotFound();
        // 送った値が形に合うかで応答が変わらない
        foreach (['12:00', '', '08:00'] as $end) {
            put(workMonthCloseUrl($id), ['end_time' => $end])->assertNotFound();
        }
    }
    get('/engineer/work-records/abc/close')->assertNotFound();
    expect(workMonthSegments())->toBe($before);
})->with(['エンジニア' => [true], 'Engineer の無いユーザー' => [false]]);

test('[U2-5] 作業終了を入れる画面は、エンジニアのほかのロールには 403、未ログインならログイン画面へ送られ、区間は変わらない。Policy もほかのロールに許さない', function () {
    $record = workMonthOpenRecord(workMonthContract($engineer = Engineer::factory()->createOne()), '2027-01-30');
    $before = workMonthSegments();

    get(workMonthCloseUrl($record))->assertRedirect('/login');
    put(workMonthCloseUrl($record), ['end_time' => '12:00'])->assertRedirect('/login');

    foreach ([UserRole::Owner, UserRole::Agent, UserRole::ClientContact] as $role) {
        // 本人の Engineer を持っていても、ロールがエンジニアでなければ許さない
        $user = $engineer->user()->sole();
        $user->forceFill(['role' => $role])->save();
        actingAs($user);
        get(workMonthCloseUrl($record))->assertForbidden();
        put(workMonthCloseUrl($record), ['end_time' => '12:00'])->assertForbidden();
        expect(PolicyProbe::status($user, 'update', $record))->toBe(404);
    }
    expect(workMonthSegments())->toBe($before);
});

test('[U2-5] 作業終了を入れる操作は、自分のトランザクションだけを始め、エンジニアの行のロックを、変える区間と契約の読み直しより先に取る', function () {
    $engineer = workMonthLogin();
    $record = workMonthOpenRecord(workMonthContractB($engineer), '2027-02-09');
    $begun = 0;
    $queries = [];
    Event::listen(TransactionBeginning::class, function () use (&$begun, &$queries): void {
        $begun++;
        // 見るのは、操作のトランザクションの中の問い合わせだけ（本人の記録かの判定は、その前に読む）
        $queries = [];
    });
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = [$query->sql, $query->bindings];
    });

    put(workMonthCloseUrl($record), ['end_time' => '17:30'])->assertSessionHas(Notice::SESSION_KEY);

    $sql = array_column($queries, 0);
    expect($begun)->toBe(1)
        ->and($sql[0] ?? '')->toContain('from `engineers`')->toContain('for update')
        ->and($queries[0][1] ?? null)->toBe([$engineer->id])
        ->and($sql[1] ?? '')->toStartWith('select')->toContain('from `work_records`')
        ->and($sql[2] ?? '')->toStartWith('select')->toContain('from `contracts`')
        ->and($sql[3] ?? '')->toStartWith('update `work_records`')
        ->and(array_filter($sql, fn (string $query): bool => str_contains($query, 'for update')))->toHaveCount(1);
});

test('[U2-5] 作業終了を入れる画面と送信は、全列で読まず、契約の条件と催促の語を出さない', function () {
    $engineer = workMonthLogin();
    $contract = workMonthContractB($engineer);
    $contract->forceFill(['rate' => 7654321, 'settlement_min' => 143, 'settlement_max' => 187, 'payment_terms_days' => 47])->save();
    $record = workMonthOpenRecord($contract, '2027-02-09');
    $read = ['contracts', 'projects', 'clients', 'work_records'];

    actingAs($engineer->user()->sole());
    $form = (string) NarrowSelect::assertNarrow(fn () => get(workMonthCloseUrl($record))->assertOk(), $read)->getContent();
    $month = workMonthHtml();
    actingAs($engineer->user()->sole());
    NarrowSelect::assertNarrow(fn () => put(workMonthCloseUrl($record), ['end_time' => '17:30'])->assertSessionHas(Notice::SESSION_KEY), $read);

    expect($form)->toContain('時刻は精算の明細です。作業する時間帯を指定するものではありません。')
        ->toContain('記録は後からまとめて入れてもかまいません。');
    foreach ([$form, $month] as $html) {
        $text = implode(' ', workMonthTexts($html, ''));
        foreach ([...WORK_MONTH_FORBIDDEN_WORDS, '7,654,321', '7654321', '143', '187', '47', '単価', '精算幅', '支払いサイト'] as $value) {
            expect($text)->not->toContain($value);
        }
    }
});
