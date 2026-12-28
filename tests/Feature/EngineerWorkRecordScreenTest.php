<?php

use App\Actions\AddWorkRecord;
use App\Actions\CloseWorkRecord;
use App\Actions\CorrectWorkRecord;
use App\Actions\WorkRecordRules;
use App\Actions\WorkRecordValues;
use App\Enums\ContractPartyType;
use App\Enums\UserRole;
use App\Exceptions\WorkRecordRuleViolationException;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkRecord;
use App\Models\WorkRecordRevision;
use App\View\Notice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\Support\NarrowSelect;
use Tests\Support\PageHeading;
use Tests\Support\PolicyProbe;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\followingRedirects;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;
use function Pest\Laravel\travelTo;

// 「稼働」の画面・手動入力（ExecPlan 015 U1）と、作業終了の無い区間を閉じる画面（同 U2）、記録済みの値を直す画面と修正履歴（同 U3。work-record-and-report-design.md「3.5」「3.6」、open-questions.md「2.1」「7.16」）。
// テストの名前の先頭の [U1-n]〜[U3-n] は、ExecPlan の受け入れ条件の [U1]〜[U3] の n 行目（[U1-7] のホームは EngineerHomeScreenTest）。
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

/**
 * 作業終了のある区間を作る
 */
function workMonthEndedRecord(Contract $contract, string $date, string $start = '09:00:00', string $end = '12:00:00'): WorkRecord
{
    return WorkRecord::factory()->for($contract)->createOne(['work_date' => $date, 'start_time' => $start, 'end_time' => $end]);
}

/**
 * 1件の記録の画面の URL（直した値の送り先も同じ）
 */
function workMonthRecordUrl(WorkRecord|int $record): string
{
    return route('engineer.work-records.show', $record);
}

function workMonthEditUrl(WorkRecord|int $record): string
{
    return route('engineer.work-records.edit', $record);
}

/**
 * 編集の画面を開き、欄に入っている値（送る値）を返す。$changes で欄を書き換える
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function workMonthEditInput(WorkRecord $record, array $changes = []): array
{
    $form = (string) get(workMonthEditUrl($record))->assertOk()->getContent();
    PageHeading::assertOne($form, '記録を直す');
    $value = fn (string $name): string => workMonthTexts($form, "//input[@name=\"{$name}\"]/@value")[0] ?? '';

    return [
        'opened_values' => $value('opened_values'),
        'contract_id' => workMonthTexts($form, '//option[@selected]/@value')[0] ?? '',
        'work_date' => $value('work_date'),
        'start_time' => $value('start_time'),
        'end_time' => $value('end_time'),
        'reason' => workMonthTexts($form, '//textarea[@name="reason"]')[0] ?? '',
        ...$changes,
    ];
}

/**
 * 直した値を画面から送り、移り先の HTML を返す
 *
 * @param  array<string, mixed>  $input
 */
function workMonthCorrect(WorkRecord $record, array $input): string
{
    return (string) followingRedirects()->from(workMonthEditUrl($record))->put(workMonthRecordUrl($record), $input)->assertOk()->getContent();
}

/**
 * DB に保存された修正履歴（id の順。id と修正日時は除く）
 *
 * @return list<array<string, mixed>>
 */
function workMonthRevisions(): array
{
    $rows = [];
    foreach (DB::table('work_record_revisions')->orderBy('id')->get() as $row) {
        /** @var array<string, mixed> $values */
        $values = (array) $row;
        unset($values['id'], $values['created_at']);
        $rows[] = $values;
    }

    return $rows;
}

/**
 * 修正が拒否され、編集の画面に誤りの文が $error だけ出て、入れた値と最初に開いた時点の値が残り、記録も履歴も変わらないことを確かめる
 *
 * @param  array<string, mixed>  $input
 */
function expectWorkMonthCorrectionRejected(WorkRecord $record, array $input, string $error): void
{
    $before = [workMonthSegments(), workMonthRevisions()];
    $html = workMonthCorrect($record, $input);

    PageHeading::assertOne($html, '記録を直す');
    expect(workMonthErrors($html))->toBe([$error])
        ->and(workMonthNotices($html))->toBe([]);
    foreach (['opened_values', 'work_date', 'start_time', 'end_time'] as $name) {
        expect(workMonthTexts($html, "//input[@name=\"{$name}\"]/@value"))->toBe([$input[$name]]);
    }
    expect([workMonthSegments(), workMonthRevisions()])->toBe($before);
}

test('[U1-1] 終わった契約 A の1月30日に2つの区間を続けて足すと、入れた値のとおりに保存され、1月の画面に日の合計と月の合計が出る', function () {
    $a = workMonthContract(workMonthLogin(), '案件 <b>A</b>');

    $january = workMonthHtml('2027-01');
    expect($january)->toContain(WORK_MONTH_EMPTY)
        ->and(workMonthTexts($january, '//a[.="手動入力"]/@href'))->toBe([route('engineer.work-records.create')]);

    $form = (string) get(route('engineer.work-records.create'))->assertOk()->getContent();
    expect(workMonthTexts($form, '//select[@name="contract_id"]/option'))->toBe(['選んでください', '2027年1月1日〜2027年1月31日 案件 <b>A</b>（案件 <b>A</b>の会社）'])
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

test('[U1-4] 同じ区間の2つ目は拒否されて1件のまま。一部だけ重なる区間と、作業終了の無い区間と同じ作業開始も拒否され（ExecPlan 021 U1）、ほかの日と契約の同じ時刻は足せる', function () {
    $engineer = workMonthLogin();
    $a = workMonthContract($engineer);
    $other = workMonthContract($engineer, '案件C', ['contract_party_type' => ContractPartyType::ClientEngineerDirect]);
    $open = workMonthOpenRecord($a, '2027-01-30');

    expectWorkMonthRejected(workMonthInput($a, '2027-01-30', '09:00', '12:00'), ['同じ契約の1月30日（土） 9:00〜（作業終了なし） の稼働記録と時間が重なります。作業終了の無い記録には、先に作業終了を入れてください。']);
    workMonthClose($open, ['end_time' => '09:00']);
    expectWorkMonthAdded($a, '2027-01-30', '09:00', '12:00');
    expectWorkMonthRejected(workMonthInput($a, '2027-01-30', '09:00', '12:00'), [AddWorkRecord::DUPLICATE]);

    $overlap = ['同じ契約の1月30日（土） 9:00〜12:00 の稼働記録と時間が重なります。日付と時刻を確かめてください。'];
    expectWorkMonthRejected(workMonthInput($a, '2027-01-30', '09:00', '11:00'), $overlap);
    expectWorkMonthRejected(workMonthInput($a, '2027-01-30', '10:00', '12:00'), $overlap);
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
            '1月1日（金）', '元日 9:05〜10:00 13:00〜（作業終了なし） 作業終了を入れる 合計 0時間55分（作業終了の無い区間は含みません）',
            '1月31日（日）', '9:00〜12:00 合計 3時間0分',
            '1月15日（金）', '9:00〜10:30 合計 1時間30分',
        ])
        ->and(array_map(null, workMonthTexts($january, '//a'), workMonthTexts($january, '//a/@href')))->toBe([
            ['手動入力', route('engineer.work-records.create')],
            ['年間カレンダー', route('engineer.work-records.calendar')],
            ['前の月（2026年12月）', route('engineer.work-records.index', ['month' => '2026-12'])],
            ['次の月（2027年2月）', route('engineer.work-records.index', ['month' => '2027-02'])],
            ['2027年1月の稼働報告', route('engineer.contracts.work-reports.show', [$a, '2027-01'])],
            ['9:05〜10:00', workMonthRecordUrl(WorkRecord::query()->where('start_time', '09:05:00')->sole())],
            ['作業終了を入れる', workMonthCloseUrl(WorkRecord::query()->where('start_time', '13:00:00')->sole())],
            ['9:00〜12:00', workMonthRecordUrl(WorkRecord::query()->where('work_date', '2027-01-31')->sole())],
            ['2027年1月の稼働報告', route('engineer.contracts.work-reports.show', [$c, '2027-01'])],
            ['9:00〜10:30', workMonthRecordUrl(WorkRecord::query()->where('end_time', '10:30:00')->sole())],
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
        // 契約、同じ区間の有無、同じ日の区間（重なりの検査。ExecPlan 021 U1）、挿入
        ->and($touches)->toHaveCount(4)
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
        ->and($sql[3] ?? '')->toStartWith('select')->toContain('from `work_reports`')
        // 重なりの検査（ExecPlan 021 U1）
        ->and($sql[4] ?? '')->toStartWith('select')->toContain('from `work_records`')
        ->and($sql[5] ?? '')->toStartWith('update `work_records`')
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

test('[U3-1] 1月30日の区間を理由付きで1月29日 9:30〜12:00 に直すと、一覧で移って合計が変わり、記録の画面に履歴が出る。もう一度直すと2件になり、1件目は変わらない', function () {
    $engineer = workMonthLogin();
    $engineer->user()->sole()->forceFill(['name' => '山田 <i>太郎</i>'])->save();
    $a = workMonthContract($engineer);
    $record = workMonthEndedRecord($a, '2027-01-30');
    workMonthEndedRecord($a, '2027-01-29', '13:00:00', '14:00:00');

    expect(workMonthTexts(workMonthHtml('2027-01'), '//a[.="9:00〜12:00"]/@href'))->toBe([workMonthRecordUrl($record)]);
    $before = (string) get(workMonthRecordUrl($record))->assertOk()->getContent();
    PageHeading::assertOne($before, '稼働記録');
    expect(workMonthTexts($before, '//dd'))->toBe(['2027年1月30日（土）', '9:00', '12:00', '案件A', '案件Aの会社', '2027年1月1日〜2027年1月31日'])
        ->and($before)->toContain('修正履歴はありません。')
        ->and(workMonthTexts($before, '//a[.="記録を直す"]/@href'))->toBe([workMonthEditUrl($record)]);

    $input = workMonthEditInput($record);
    expect($input)->toBe(['opened_values' => $input['opened_values'], 'contract_id' => (string) $a->id, 'work_date' => '2027-01-30', 'start_time' => '09:00', 'end_time' => '12:00', 'reason' => '']);
    $html = workMonthCorrect($record, [...$input, 'work_date' => '2027-01-29', 'start_time' => '09:30', 'reason' => '入力の<b>誤り</b>']);

    PageHeading::assertOne($html, '稼働記録');
    $contractName = '2027年1月1日〜2027年1月31日 案件A（案件Aの会社）';
    $firstRevision = [
        '2027年2月10日（水） 10:00',
        '山田 <i>太郎</i>',
        "日付 2027年1月30日（土） 契約 {$contractName} 作業開始 9:00 作業終了 12:00",
        "日付 2027年1月29日（金） 契約 {$contractName} 作業開始 9:30 作業終了 12:00",
        '入力の<b>誤り</b>',
    ];
    expect(workMonthNotices($html))->toBe(['稼働記録を直しました'])
        ->and(workMonthErrors($html))->toBe([])
        ->and(workMonthTexts($html, '/section//dt'))->toBe(['修正日時', '修正者', '修正前', '修正後', '修正理由'])
        ->and(workMonthTexts($html, '/section//dd'))->toBe($firstRevision)
        ->and($html)->not->toContain('<b>')
        ->and($html)->not->toContain('<i>')
        ->and(workMonthSegments())->toBe([
            [$a->id, '2027-01-29', '09:30:00', '12:00:00'],
            [$a->id, '2027-01-29', '13:00:00', '14:00:00'],
        ]);
    $savedFirst = [
        'work_record_id' => $record->id,
        'changed_by_user_id' => $engineer->user_id,
        'previous_contract_id' => $a->id,
        'previous_work_date' => '2027-01-30',
        'previous_start_time' => '09:00:00',
        'previous_end_time' => '12:00:00',
        'new_contract_id' => $a->id,
        'new_work_date' => '2027-01-29',
        'new_start_time' => '09:30:00',
        'new_end_time' => '12:00:00',
        'reason' => '入力の<b>誤り</b>',
    ];
    expect(workMonthRevisions())->toBe([$savedFirst])
        ->and(workMonthTexts(workMonthHtml('2027-01'), '//dl[2]/div/*'))->toBe(['1月29日（金）', '9:30〜12:00 13:00〜14:00 合計 3時間30分']);

    // 時刻だけを直しても、変わっていない日付と契約も前後とも残る。履歴は新しい順に出る
    workMonthTravel('2027-02-10 10:05:00');
    $html = workMonthCorrect($record, workMonthEditInput($record, ['end_time' => '11:30', 'reason' => "2つ目の理由\n2行目"]));

    expect(workMonthTexts($html, '/section//dd'))->toBe([
        '2027年2月10日（水） 10:05',
        '山田 <i>太郎</i>',
        "日付 2027年1月29日（金） 契約 {$contractName} 作業開始 9:30 作業終了 12:00",
        "日付 2027年1月29日（金） 契約 {$contractName} 作業開始 9:30 作業終了 11:30",
        '2つ目の理由 2行目',
        ...$firstRevision,
    ])
        ->and(workMonthRevisions())->toHaveCount(2)
        ->and(workMonthRevisions()[0])->toBe($savedFirst)
        ->and(workMonthTexts(workMonthHtml('2027-01'), '//dl[2]/div/*'))->toBe(['1月29日（金）', '9:30〜11:30 13:00〜14:00 合計 3時間0分']);
});

test('[U3-2] 契約だけを変える編集でも、前後の契約が履歴に残る。変えた後の日付が変えた後の契約の期間外なら拒否される', function () {
    $engineer = workMonthLogin();
    $a = workMonthContract($engineer);
    $b = workMonthContractB($engineer);
    $c = workMonthContract($engineer, '案件C', ['contract_party_type' => ContractPartyType::ClientEngineerDirect, 'start_date' => '2027-02-01', 'end_date' => '2027-03-31']);
    $record = workMonthEndedRecord($b, '2027-02-02');

    expect(workMonthOptions((string) get(workMonthEditUrl($record))->assertOk()->getContent()))->toBe([(string) $a->id, (string) $b->id, (string) $c->id]);
    expectWorkMonthCorrectionRejected($record, workMonthEditInput($record, ['contract_id' => (string) $a->id, 'reason' => '契約の誤り']), AddWorkRecord::OUT_OF_PERIOD);
    // 日付も契約も変えるなら、変えた後の契約の期間で見る（1月31日は B の外で A の中）
    expectWorkMonthCorrectionRejected($record, workMonthEditInput($record, ['work_date' => '2027-01-31', 'reason' => '日付の誤り']), AddWorkRecord::OUT_OF_PERIOD);

    $html = workMonthCorrect($record, workMonthEditInput($record, ['contract_id' => (string) $c->id, 'reason' => '契約の誤り']));
    expect(workMonthErrors($html))->toBe([])
        ->and(workMonthSegments())->toBe([[$c->id, '2027-02-02', '09:00:00', '12:00:00']])
        ->and(workMonthTexts($html, '/section//dd'))->toContain(
            '日付 2027年2月2日（火） 契約 2027年2月1日〜2027年3月31日 案件B（案件Bの会社） 作業開始 9:00 作業終了 12:00',
            '日付 2027年2月2日（火） 契約 2027年2月1日〜2027年3月31日 案件C（案件Cの会社） 作業開始 9:00 作業終了 12:00',
        );

    workMonthCorrect($record, workMonthEditInput($record, ['contract_id' => (string) $a->id, 'work_date' => '2027-01-31', 'reason' => '日付と契約の誤り']));
    expect(workMonthSegments())->toBe([[$a->id, '2027-01-31', '09:00:00', '12:00:00']])
        ->and(array_map(fn (array $row): array => [$row['previous_contract_id'], $row['new_contract_id']], workMonthRevisions()))->toBe([[$b->id, $c->id], [$c->id, $a->id]]);
});

test('[U3-2] 途中終了で期間外になった契約の記録は、時刻だけの編集なら通り、期間外の別の日へは変えられず、期間内の日へは変えられる', function () {
    $b = workMonthContractB(workMonthLogin());
    $record = workMonthEndedRecord($b, '2027-02-09');
    $b->forceFill(['end_date' => '2027-02-05'])->save();

    expect(workMonthErrors(workMonthCorrect($record, workMonthEditInput($record, ['end_time' => '11:00', 'reason' => '時刻の誤り']))))->toBe([])
        ->and(workMonthSegments())->toBe([[$b->id, '2027-02-09', '09:00:00', '11:00:00']]);
    expectWorkMonthCorrectionRejected($record, workMonthEditInput($record, ['work_date' => '2027-02-08', 'reason' => '日付の誤り']), AddWorkRecord::OUT_OF_PERIOD);
    workMonthCorrect($record, workMonthEditInput($record, ['work_date' => '2027-02-05', 'reason' => '日付の誤り']));
    expect(workMonthSegments())->toBe([[$b->id, '2027-02-05', '09:00:00', '11:00:00']])
        ->and(workMonthRevisions())->toHaveCount(2);
});

test('[U3-3] 理由が空か空白だけ・何も変えていない・作業終了が空・作業開始より前・未来になる編集は拒否され、記録も履歴も変わらない', function (array $changes, string $error) {
    /** @var array<string, string> $changes */
    $record = workMonthEndedRecord(workMonthContractB(workMonthLogin()), '2027-02-09');

    expectWorkMonthCorrectionRejected($record, workMonthEditInput($record, ['end_time' => '11:00', 'reason' => '時刻の誤り', ...$changes]), $error);
})->with([
    '理由が空' => [['reason' => ''], CorrectWorkRecord::REASON_REQUIRED],
    '理由が半角の空白だけ' => [['reason' => "  \n\t"], CorrectWorkRecord::REASON_REQUIRED],
    '理由が全角の空白だけ' => [['reason' => '　　'], CorrectWorkRecord::REASON_REQUIRED],
    '理由が長すぎる' => [['reason' => str_repeat('あ', 16001)], '修正理由は 16000 文字以内で入力してください。'],
    '何も変えていない' => [['end_time' => '12:00'], CorrectWorkRecord::UNCHANGED],
    '作業終了が空' => [['end_time' => ''], '作業終了を入力してください。'],
    '作業終了が作業開始より前' => [['end_time' => '08:59'], WorkRecordRules::END_BEFORE_START],
    '今日より後の日付' => [['work_date' => '2027-02-11'], WorkRecordRules::IN_FUTURE],
    '今日の、今より後の時刻' => [['work_date' => '2027-02-10', 'end_time' => '10:01'], WorkRecordRules::IN_FUTURE],
]);

test('[U3-3] 操作に直に渡した空白だけの理由も拒否し、上限の長さの理由は4バイトの文字でもそのまま残る', function () {
    $engineer = workMonthLogin();
    $record = workMonthEndedRecord($b = workMonthContractB($engineer), '2027-02-09');
    $new = new WorkRecordValues($b->id, CarbonImmutable::parse('2027-02-09'), '09:00:00', '11:00:00');

    expect(fn () => app(CorrectWorkRecord::class)->handle($engineer, $record, CorrectWorkRecord::openedKey($record), $new, " \n　", CarbonImmutable::now()))
        ->toThrow(WorkRecordRuleViolationException::class, CorrectWorkRecord::REASON_REQUIRED)
        ->and(workMonthRevisions())->toBe([]);

    $reason = str_repeat('𠮷', 16000);
    put(workMonthRecordUrl($record), workMonthEditInput($record, ['end_time' => '11:00', 'reason' => $reason]))->assertSessionHas(Notice::SESSION_KEY);
    expect(workMonthRevisions()[0]['reason'] ?? null)->toBe($reason);
});

test('[U3-3] 作業終了を同じ時刻にして0分にでき、今日の区間は今の分まで直せる', function () {
    $b = workMonthContractB(workMonthLogin());
    workMonthTravel('2027-02-10 10:00:59');
    $record = workMonthEndedRecord($b, '2027-02-10', '08:00:00', '09:00:00');

    workMonthCorrect($record, workMonthEditInput($record, ['end_time' => '10:00', 'reason' => '時刻の誤り']));
    expect(workMonthSegments())->toBe([[$b->id, '2027-02-10', '08:00:00', '10:00:00']]);
    workMonthCorrect($record, workMonthEditInput($record, ['end_time' => '08:00', 'reason' => '誤って足した']));
    expect(workMonthSegments())->toBe([[$b->id, '2027-02-10', '08:00:00', '08:00:00']]);
});

test('[U3-3] 作業終了の無い区間は、画面でも送信でも、作業終了を入れる画面へ送られて誤りの文が出る', function () {
    $b = workMonthContractB(workMonthLogin());
    $record = workMonthOpenRecord($b, '2027-02-09');
    $before = workMonthSegments();

    $show = (string) get(workMonthRecordUrl($record))->assertOk()->getContent();
    expect(workMonthTexts($show, '//dd')[2] ?? null)->toBe('まだありません')
        ->and(workMonthTexts($show, '//a/@href'))->toBe([workMonthCloseUrl($record), route('engineer.work-records.index', ['month' => '2027-02'])]);

    $pages = [
        (string) followingRedirects()->get(workMonthEditUrl($record))->assertOk()->getContent(),
        workMonthCorrect($record, [...workMonthInput($b, '2027-02-08', '08:00', '11:00'), 'opened_values' => '', 'reason' => '時刻の誤り']),
    ];
    foreach ($pages as $html) {
        PageHeading::assertOne($html, '作業終了を入れる');
        expect(workMonthErrors($html))->toBe([CorrectWorkRecord::NOT_ENDED]);
    }
    expect(workMonthSegments())->toBe($before)
        ->and(workMonthRevisions())->toBe([]);
});

test('[U3-3] 直す先に他人の契約・本人の agent_client の契約・無い契約を送ると、同じ応答で拒否され、記録も履歴も変わらない。候補にも出ない', function () {
    $engineer = workMonthLogin();
    $a = workMonthContract($engineer);
    $agentClient = workMonthContract($engineer, '当事者でない案件', ['contract_party_type' => ContractPartyType::AgentClient]);
    $others = workMonthContract(Engineer::factory()->createOne(), 'ほかの人の案件');
    $record = workMonthEndedRecord($a, '2027-01-30');

    expect(workMonthOptions((string) get(workMonthEditUrl($record))->getContent()))->toBe([(string) $a->id]);
    // 日付が契約の期間の中でも外でも、契約の有無で応答が変わらない
    foreach (['2027-01-30', '2026-12-31'] as $date) {
        $pages = [];
        foreach ([$agentClient->id, $others->id, $others->id + 1000] as $contractId) {
            $input = workMonthEditInput($record, ['contract_id' => (string) $contractId, 'work_date' => $date, 'reason' => '契約の誤り']);
            expectWorkMonthCorrectionRejected($record, $input, WorkRecordRules::NOT_OWN);
            $pages[] = workMonthTexts(workMonthCorrect($record, $input), '');
        }
        expect($pages[1])->toBe($pages[0])
            ->and($pages[2])->toBe($pages[0]);
    }
});

test('[U3-4] 作業終了だけを入れて閉じた区間には、履歴が残らない', function () {
    $record = workMonthOpenRecord(workMonthContractB(workMonthLogin()), '2027-02-09');

    workMonthClose($record, ['end_time' => '17:30']);

    expect($record->refresh()->end_time)->toBe('17:30:00')
        ->and(workMonthRevisions())->toBe([])
        ->and((string) get(workMonthRecordUrl($record))->getContent())->toContain('修正履歴はありません。');
});

test('[U3-5] 画面を開いた後に別の画面で直された区間へ古い画面から送ると、記録の画面に誤りの文が出て、先の修正が残る', function () {
    $b = workMonthContractB(workMonthLogin());
    $record = workMonthEndedRecord($b, '2027-02-09');
    $stale = workMonthEditInput($record, ['start_time' => '08:00', 'reason' => '古い画面']);
    $first = workMonthEditInput($record, ['end_time' => '11:00', 'reason' => '先の修正']);
    workMonthCorrect($record, $first);
    $saved = [workMonthSegments(), workMonthRevisions()];
    expect($saved[0])->toBe([[$b->id, '2027-02-09', '09:00:00', '11:00:00']])
        ->and($saved[1])->toHaveCount(1);

    // 理由の誤りで開き直した画面も、最初に開いた時点の値のまま送る（今の値に替わると、次の送信が先の修正を上書きする）
    $form = workMonthCorrect($record, [...$stale, 'reason' => '']);
    expect(workMonthTexts($form, '//input[@name="opened_values"]/@value'))->toBe([$stale['opened_values']]);

    // 古い画面・2回押し・開いた時点の値が無いか文字列でない送信
    foreach ([$stale, $first, array_diff_key($stale, ['opened_values' => true]), [...$stale, 'opened_values' => ['x']]] as $input) {
        $html = workMonthCorrect($record, $input);
        PageHeading::assertOne($html, '稼働記録');
        expect(workMonthErrors($html))->toBe([CorrectWorkRecord::STALE])
            ->and(workMonthNotices($html))->toBe([])
            ->and(workMonthTexts($html, '/section//dd'))->toContain('先の修正')
            ->and([workMonthSegments(), workMonthRevisions()])->toBe($saved);
    }
});

test('[U3-5] 直した後に元の値へ戻った記録と、値の同じ別の記録には、前に開いた画面の値を送っても直せない', function () {
    $b = workMonthContractB(workMonthLogin());
    $record = workMonthEndedRecord($b, '2027-02-09');
    $stale = workMonthEditInput($record, ['start_time' => '08:00', 'reason' => '古い画面']);
    workMonthCorrect($record, workMonthEditInput($record, ['end_time' => '11:00', 'reason' => '1回目']));
    workMonthCorrect($record, workMonthEditInput($record, ['end_time' => '12:00', 'reason' => '元へ戻す']));
    // 同じ値の記録は操作では作れない（重なる。ExecPlan 021 U1）ので、直した後に直接置く
    $same = workMonthEndedRecord($b, '2027-02-09');
    $saved = [workMonthSegments(), workMonthRevisions()];
    expect($saved[0])->toBe([[$b->id, '2027-02-09', '09:00:00', '12:00:00'], [$b->id, '2027-02-09', '09:00:00', '12:00:00']])
        ->and($saved[1])->toHaveCount(2);

    foreach ([$record, $same] as $target) {
        expect(workMonthErrors(workMonthCorrect($target, $stale)))->toBe([CorrectWorkRecord::STALE])
            ->and([workMonthSegments(), workMonthRevisions()])->toBe($saved);
    }
});

test('[U3-5] 記録の画面は、今の値と修正履歴を1つのトランザクションの中で読む', function () {
    $record = workMonthEndedRecord(workMonthContractB(workMonthLogin()), '2027-02-09');
    $outside = DB::transactionLevel();
    $levels = [];
    DB::listen(function (QueryExecuted $query) use (&$levels): void {
        if (preg_match('/from `(work_records|work_record_revisions)`/', $query->sql, $table) === 1) {
            $levels[$table[1]] = DB::transactionLevel();
        }
    });

    get(workMonthRecordUrl($record))->assertOk();

    expect($levels)->toBe(['work_records' => $outside + 1, 'work_record_revisions' => $outside + 1]);
});

test('[U3-5] 履歴の修正前の値と契約のエンジニアは、渡された記録でなく、ロックの中で読み直した値で決める', function () {
    $engineer = workMonthLogin();
    $b = workMonthContractB($engineer);
    $passed = workMonthEndedRecord($b, '2027-02-09');
    WorkRecord::query()->whereKey($passed->id)->update(['end_time' => '11:00:00']);
    $openedKey = CorrectWorkRecord::openedKey(WorkRecord::query()->findOrFail($passed->id));
    $new = new WorkRecordValues($b->id, CarbonImmutable::parse('2027-02-09'), '09:00:00', '10:00:00');
    $correct = fn (string $key): WorkRecord => app(CorrectWorkRecord::class)->handle($engineer, $passed, $key, $new, '時刻の誤り', CarbonImmutable::now());

    expect(fn () => $correct(CorrectWorkRecord::openedKey($passed)))->toThrow(WorkRecordRuleViolationException::class, CorrectWorkRecord::STALE);
    $correct($openedKey);
    expect(array_column(workMonthRevisions(), 'previous_end_time'))->toBe(['11:00:00']);

    Contract::query()->whereKey($b->id)->update(['engineer_id' => Engineer::factory()->createOne()->id]);
    expect(fn () => $correct($openedKey))->toThrow(WorkRecordRuleViolationException::class, WorkRecordRules::NOT_OWN)
        ->and(workMonthRevisions())->toHaveCount(1);
});

test('[U3-5] 履歴の保存か記録の更新のどちらかが失敗したら、記録も履歴も変わらない', function (string $failing) {
    $engineer = workMonthLogin();
    $b = workMonthContractB($engineer);
    $record = workMonthEndedRecord($b, '2027-02-09');
    $statements = [];
    DB::connection()->beforeExecuting(function (string $sql) use ($failing, &$statements): void {
        if (preg_match('/\A(insert into|update) `work_record/', $sql) === 1) {
            $statements[] = (string) strtok($sql, '(');
            if (str_starts_with($sql, $failing)) {
                throw new RuntimeException('保存の失敗');
            }
        }
    });
    $new = new WorkRecordValues($b->id, CarbonImmutable::parse('2027-02-09'), '09:00:00', '11:00:00');

    expect(fn () => app(CorrectWorkRecord::class)->handle($engineer, $record, CorrectWorkRecord::openedKey($record), $new, '時刻の誤り', CarbonImmutable::now()))
        ->toThrow(RuntimeException::class, '保存の失敗')
        // 履歴を先に保存する（更新が失敗するときは、履歴の保存が済んでいる）
        ->and($statements)->toHaveCount($failing === 'insert into `work_record_revisions`' ? 1 : 2)
        ->and($statements[0] ?? '')->toStartWith('insert into `work_record_revisions`')
        ->and(workMonthSegments())->toBe([[$b->id, '2027-02-09', '09:00:00', '12:00:00']])
        ->and(workMonthRevisions())->toBe([]);
})->with(['履歴の保存' => ['insert into `work_record_revisions`'], '記録の更新' => ['update `work_records`']]);

test('[U3-6] 他人の記録・本人の agent_client の契約の記録・無い記録は、見る画面も直す画面も送信も 404 で、記録も履歴も変わらない', function (bool $hasEngineer) {
    $hasEngineer ? $engineer = workMonthLogin() : actingAs(User::factory()->engineerRoleOnly()->createOne());
    $agentClient = workMonthContract($engineer ?? Engineer::factory()->createOne(), '当事者でない案件', ['contract_party_type' => ContractPartyType::AgentClient]);
    $others = workMonthContract(Engineer::factory()->createOne(), 'ほかの人の案件');
    $ended = workMonthEndedRecord($others, '2027-01-30');
    $ids = [$ended->id, workMonthOpenRecord($others, '2027-01-29')->id, workMonthEndedRecord($agentClient, '2027-01-30')->id, $ended->id + 1000];
    $before = workMonthSegments();

    foreach ($ids as $id) {
        get(workMonthRecordUrl($id))->assertNotFound();
        get(workMonthEditUrl($id))->assertNotFound();
        // 送った値が形に合うかで応答が変わらない
        $input = [...workMonthInput($others, '2027-01-30', '09:00', '11:00'), 'opened_values' => CorrectWorkRecord::openedKey($ended), 'reason' => '時刻の誤り'];
        foreach ([$input, [], [...$input, 'reason' => '']] as $sent) {
            put(workMonthRecordUrl($id), $sent)->assertNotFound();
        }
    }
    get('/engineer/work-records/abc')->assertNotFound();
    get('/engineer/work-records/abc/edit')->assertNotFound();
    expect(workMonthSegments())->toBe($before)
        ->and(workMonthRevisions())->toBe([]);
})->with(['エンジニア' => [true], 'Engineer の無いユーザー' => [false]]);

test('[U3-6] 記録の画面と直す画面は、エンジニアのほかのロールには 403、未ログインならログイン画面へ送られ、何も変わらない。Policy もほかのロールに許さない', function () {
    $record = workMonthEndedRecord($a = workMonthContract($engineer = Engineer::factory()->createOne()), '2027-01-30');
    $input = [...workMonthInput($a, '2027-01-30', '09:00', '11:00'), 'opened_values' => CorrectWorkRecord::openedKey($record), 'reason' => '時刻の誤り'];
    $before = workMonthSegments();

    get(workMonthRecordUrl($record))->assertRedirect('/login');
    get(workMonthEditUrl($record))->assertRedirect('/login');
    put(workMonthRecordUrl($record), $input)->assertRedirect('/login');

    foreach ([UserRole::Owner, UserRole::Agent, UserRole::ClientContact] as $role) {
        // 本人の Engineer を持っていても、ロールがエンジニアでなければ許さない
        $user = $engineer->user()->sole();
        $user->forceFill(['role' => $role])->save();
        actingAs($user);
        get(workMonthRecordUrl($record))->assertForbidden();
        get(workMonthEditUrl($record))->assertForbidden();
        put(workMonthRecordUrl($record), $input)->assertForbidden();
        expect(PolicyProbe::status($user, 'view', $record))->toBe(404)
            ->and(PolicyProbe::status($user, 'update', $record))->toBe(404);
    }
    expect(workMonthSegments())->toBe($before)
        ->and(workMonthRevisions())->toBe([]);
});

test('[U3-6] 直す操作は、自分のトランザクションだけを始め、エンジニアの行のロック、記録と契約の読み直し、履歴の保存、記録の更新の順に行う', function () {
    $engineer = workMonthLogin();
    $record = workMonthEndedRecord(workMonthContractB($engineer), '2027-02-09');
    $input = workMonthEditInput($record, ['work_date' => '2027-02-08', 'reason' => '日付の誤り']);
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

    put(workMonthRecordUrl($record), $input)->assertSessionHas(Notice::SESSION_KEY);

    $sql = array_column($queries, 0);
    expect($begun)->toBe(1)
        ->and($sql[0] ?? '')->toContain('from `engineers`')->toContain('for update')
        ->and($queries[0][1] ?? null)->toBe([$engineer->id])
        ->and($sql[1] ?? '')->toStartWith('select')->toContain('from `work_records`')
        ->and($sql[2] ?? '')->toStartWith('select')->toContain('from `contracts`')
        ->and($sql[3] ?? '')->toStartWith('select')->toContain('from `work_reports`')
        ->and($sql[4] ?? '')->toStartWith('select')->toContain('from `work_record_revisions`')
        ->and($sql[5] ?? '')->toStartWith('select')->toContain('from `contracts`')
        ->and($sql[6] ?? '')->toStartWith('select')->toContain('from `work_reports`')
        // 重なりの検査（ExecPlan 021 U1）
        ->and($sql[7] ?? '')->toStartWith('select')->toContain('from `work_records`')
        ->and($sql[8] ?? '')->toStartWith('insert into `work_record_revisions`')
        ->and($sql[9] ?? '')->toStartWith('update `work_records`')
        ->and(array_filter($sql, fn (string $query): bool => str_contains($query, 'for update')))->toHaveCount(1);
});

test('[U3-6] 記録の画面と直す画面は、契約と履歴が増えても問い合わせの数が変わらず、全列で読まない。契約の条件と催促の語も出ない', function (string $route, array $read) {
    /** @var list<string> $read */
    $engineer = workMonthLogin();
    $terms = ['rate' => 7654321, 'settlement_min' => 143, 'settlement_max' => 187, 'payment_terms_days' => 47];
    $contract = workMonthContractB($engineer);
    $contract->forceFill($terms)->save();
    $record = workMonthEndedRecord($contract, '2027-02-09');
    $counts = [];
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    foreach ([1, 3] as $corrections) {
        for ($i = 0; $i < $corrections; $i++) {
            $next = workMonthContractB($engineer);
            $next->forceFill($terms)->save();
            workMonthCorrect($record, workMonthEditInput($record, ['contract_id' => (string) $next->id, 'reason' => '契約の誤り']));
        }
        // 前の要求で読んだ関連を持ち越さないよう、ユーザーを読み直す
        actingAs($engineer->user()->sole());
        $count = 0;
        $html = (string) NarrowSelect::assertNarrow(fn () => get(route($route, $record))->assertOk(), $read)->getContent();
        $counts[] = $count;

        $text = implode(' ', workMonthTexts($html, ''));
        expect($text)->toContain('案件Bの会社')
            ->toContain('時刻は精算の明細です。作業する時間帯を指定するものではありません。')
            ->toContain('記録は後からまとめて入れてもかまいません。');
        foreach ([...WORK_MONTH_FORBIDDEN_WORDS, '7,654,321', '7654321', '143', '187', '47', '単価', '精算幅', '支払いサイト'] as $value) {
            expect($text)->not->toContain($value);
        }
    }
    expect(workMonthRevisions())->toHaveCount(4)
        ->and($counts[1])->toBe($counts[0]);
})->with([
    '記録' => ['engineer.work-records.show', ['contracts', 'projects', 'clients', 'work_records', 'work_record_revisions', 'users']],
    '直す画面' => ['engineer.work-records.edit', ['contracts', 'projects', 'clients', 'work_records']],
]);

test('[U3-6] 直す送信は、契約・案件・クライアント・記録を全列で読まない', function () {
    $engineer = workMonthLogin();
    $record = workMonthEndedRecord(workMonthContractB($engineer), '2027-02-09');
    $input = workMonthEditInput($record, ['work_date' => '2027-02-08', 'reason' => '日付の誤り']);

    actingAs($engineer->user()->sole());
    NarrowSelect::assertNarrow(
        fn () => put(workMonthRecordUrl($record), $input)->assertSessionHas(Notice::SESSION_KEY),
        ['contracts', 'projects', 'clients', 'work_records'],
    );
});

test('[U3-7] work_record_revisions の列はすべて必須で、設計メモの表と過不足なく一致する', function () {
    $columns = array_column(Schema::getColumns('work_record_revisions'), 'nullable', 'name');

    expect(array_keys($columns, false, true))->toEqualCanonicalizing([
        'id', 'work_record_id', 'changed_by_user_id',
        'previous_contract_id', 'previous_work_date', 'previous_start_time', 'previous_end_time',
        'new_contract_id', 'new_work_date', 'new_start_time', 'new_end_time',
        'reason', 'created_at',
    ])
        ->and(array_keys($columns, true, true))->toBe([]);
});

test('[U3-7] 履歴のある記録・契約・ユーザーは消せず、履歴の列は一括代入できない', function () {
    $engineer = workMonthLogin();
    $b = workMonthContractB($engineer);
    $c = workMonthContract($engineer, '案件C', ['start_date' => '2027-02-01', 'end_date' => '2027-03-31']);
    $record = workMonthEndedRecord($b, '2027-02-09');
    workMonthCorrect($record, workMonthEditInput($record, ['contract_id' => (string) $c->id, 'reason' => '契約の誤り']));
    $revision = WorkRecordRevision::query()->with(['workRecord', 'changedBy', 'previousContract', 'newContract'])->sole();

    expect([$revision->workRecord?->id, $revision->changedBy?->id, $revision->previousContract?->id, $revision->newContract?->id])
        ->toBe([$record->id, $engineer->user_id, $b->id, $c->id])
        ->and($revision->created_at->format('Y-m-d H:i:s'))->toBe('2027-02-10 10:00:00');
    foreach (['work_records' => $record->id, 'contracts' => $b->id] as $table => $id) {
        expect(fn () => DB::table($table)->where('id', $id)->delete())->toThrow(QueryException::class, 'work_record_revisions');
    }
    foreach (Schema::getForeignKeys('work_record_revisions') as $key) {
        // MySQL は restrict を no action と区別せずに返すことがある（どちらも消すのを拒否する）
        expect($key['on_delete'])->toBeIn(['restrict', 'no action']);
    }
    expect(Schema::getForeignKeys('work_record_revisions'))->toHaveCount(4);
    foreach (array_keys($revision->getAttributes()) as $column) {
        expect(fn () => $revision->fill([$column => 'x']))->toThrow(MassAssignmentException::class);
    }
});
