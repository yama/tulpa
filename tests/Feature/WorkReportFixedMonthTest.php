<?php

use App\Actions\AddWorkRecord;
use App\Actions\CloseWorkRecord;
use App\Actions\CorrectWorkRecord;
use App\Actions\EndWork;
use App\Actions\StartWork;
use App\Actions\WorkRecordValues;
use App\Enums\ContractPartyType;
use App\Enums\WorkReportStatus;
use App\Exceptions\WorkRecordRuleViolationException;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use App\View\Notice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\NarrowSelect;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\followingRedirects;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;

// 提出済み・確認済みの月の稼働記録が変わらないこと（ExecPlan 016 U2。work-record-and-report-design.md「5.2」「5.4」、open-questions.md「2.2」）。
// テストの名前の先頭の [U2-n] は、ExecPlan の受け入れ条件の [U2] の n 行目。[U2-5] は、013・015 のテストがそのまま通ることで確かめる。
// 「今」は断らなければ2027年2月10日（水）10時0分（日本時間）。契約 A と B は、本人の別の案件の agent_engineer で1月1日〜4月30日

uses(RefreshDatabase::class);

/** 出してはいけない催促・警告の語（015 の [U1] と同じ）と、契約の条件（fixedMonthContract の値） */
const FIXED_MONTH_FORBIDDEN_WORDS = ['遅刻', '早退', '残業', '未記録', '未入力', '押し忘れ', '7,654,321', '7654321', '143', '187', '47', '単価', '精算幅', '支払いサイト'];

/** 2月の報告が提出済みのときの理由の文 */
const FIXED_MONTH_REASON = 'この契約の2027年2月の稼働報告は提出済みなので、差し戻されるまで、この月の記録は足すことも変えることもできません。';

/** 移す先の月（2月）の報告が提出済みのときの文 */
const FIXED_MONTH_NEW_REASON = '直した後の契約の2027年2月の稼働報告は提出済みなので、差し戻されるまで、この月の記録は足すことも変えることもできません。';

beforeEach(fn () => fixedMonthTravel('2027-02-10 10:00:00'));

function fixedMonthTravel(string $time): void
{
    travelTo(CarbonImmutable::parse($time, 'Asia/Tokyo'));
}

function fixedMonthLogin(): Engineer
{
    $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly())->createOne();
    actingAs($engineer->user()->sole());

    return $engineer;
}

function fixedMonthContract(Engineer $engineer, string $title = '案件A'): Contract
{
    return Contract::factory()
        ->for(Project::factory()->for(Client::factory()->state(['name' => $title.'の会社']))->state(['title' => $title]))
        ->for($engineer)
        ->createOne([
            'contract_party_type' => ContractPartyType::AgentEngineer,
            'start_date' => '2027-01-01',
            'end_date' => '2027-04-30',
            'rate' => 7654321, 'settlement_min' => 143, 'settlement_max' => 187, 'payment_terms_days' => 47,
        ]);
}

function fixedMonthRecord(Contract $contract, string $date, string $start = '08:00:00', ?string $end = '09:00:00'): WorkRecord
{
    return WorkRecord::factory()->for($contract)->createOne(['work_date' => $date, 'start_time' => $start, 'end_time' => $end]);
}

/**
 * 2月（既定）の報告を、操作を通さずに置く
 */
function fixedMonthReport(Contract $contract, WorkReportStatus $status = WorkReportStatus::Submitted, string $month = '2027-02-01'): void
{
    WorkReport::factory()->for($contract)->createOne(['target_month' => $month, 'status' => $status]);
}

/**
 * 本文の枠の中で、XPath に当たる要素の文字（空白の並びは1つにまとめる）
 *
 * @return list<string>
 */
function fixedMonthTexts(string $html, string $xpath): array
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
 * 画面を開いた HTML。どの画面でも、催促・警告の語と契約の条件が出ないことを一緒に確かめる
 */
function fixedMonthHtml(string $url): string
{
    $html = (string) get($url)->assertOk()->getContent();
    $text = implode(' ', fixedMonthTexts($html, ''));
    foreach (FIXED_MONTH_FORBIDDEN_WORDS as $word) {
        expect($text)->not->toContain($word);
    }

    return $html;
}

/**
 * 誤りの表示でない、理由の文（「稼働報告は…なので」）
 *
 * @return list<string>
 */
function fixedMonthReasons(string $html): array
{
    return fixedMonthTexts($html, '//p[not(@role) and contains(., "の稼働報告は")]');
}

/**
 * @return list<string>
 */
function fixedMonthErrors(string $html): array
{
    return fixedMonthTexts($html, '//*[@role="alert"]');
}

/**
 * ボタンの文字と送り先
 *
 * @return list<array{string|null, string|null}>
 */
function fixedMonthButtons(string $html): array
{
    return array_map(null, fixedMonthTexts($html, '//form//button'), fixedMonthTexts($html, '//form/@action'));
}

/**
 * DB の記録と修正履歴の全部の列（書き換えが何も無かったことを比べる）
 *
 * @return array{string, string}
 */
function fixedMonthRows(): array
{
    return [
        DB::table('work_records')->orderBy('id')->get()->toJson(),
        DB::table('work_record_revisions')->orderBy('id')->get()->toJson(),
    ];
}

/**
 * 記録の作業開始と作業終了を1時間ずつ遅らせる編集（9:00〜10:00）に、$changes を重ねて送り、移り先の HTML を返す。
 * 直す画面は、止まる月だと欄が出ないので、開いた時点の値は操作と同じ関数で作る（止まる理由が「古い画面」にならないように）
 *
 * @param  array<string, string>  $changes
 */
function fixedMonthCorrect(WorkRecord $record, array $changes = []): string
{
    return (string) followingRedirects()->put(route('engineer.work-records.update', $record), [
        'opened_values' => CorrectWorkRecord::openedKey($record->refresh()),
        'contract_id' => (string) $record->contract_id,
        'work_date' => $record->work_date->toDateString(),
        'start_time' => '09:00', 'end_time' => '10:00', 'reason' => '入力の誤り',
        ...$changes,
    ])->assertOk()->getContent();
}

/**
 * @return array<string, string>
 */
function fixedMonthInput(Contract $contract, string $date): array
{
    return ['contract_id' => (string) $contract->id, 'work_date' => $date, 'start_time' => '06:00', 'end_time' => '07:00'];
}

/**
 * 作業開始・手動入力・編集の3つを送り、どれも通ることを確かめる（今日の月の日付で使う）
 */
function expectFixedMonthRecordable(Contract $contract, WorkRecord $record, string $date): void
{
    $count = WorkRecord::query()->count();
    post(route('engineer.work-records.start.store', $contract))->assertSessionHas(Notice::SESSION_KEY)->assertSessionHasNoErrors();
    post(route('engineer.work-records.end.store', $contract))->assertSessionHas(Notice::SESSION_KEY)->assertSessionHasNoErrors();
    post(route('engineer.work-records.store'), fixedMonthInput($contract, $date))->assertSessionHas(Notice::SESSION_KEY)->assertSessionHasNoErrors();
    expect(fixedMonthErrors(fixedMonthCorrect($record)))->toBe([])
        ->and($record->refresh()->start_time)->toBe('09:00:00')
        ->and(WorkRecord::query()->count())->toBe($count + 2);
}

test('[U2-1] 2月の報告が提出済み・確認済みなら、その契約の2月の作業開始・手動入力・編集は、月と状態の分かる文で拒否され、記録も履歴も変わらない', function (WorkReportStatus $status, string $label) {
    $a = fixedMonthContract(fixedMonthLogin());
    $record = fixedMonthRecord($a, '2027-02-10');
    fixedMonthReport($a, $status);
    $reason = str_replace('提出済み', $label, FIXED_MONTH_REASON);
    $before = fixedMonthRows();

    $started = (string) followingRedirects()->post(route('engineer.work-records.start.store', $a))->assertOk()->getContent();
    $added = (string) followingRedirects()->post(route('engineer.work-records.store'), fixedMonthInput($a, '2027-02-10'))->assertOk()->getContent();
    $corrected = fixedMonthCorrect($record);

    foreach ([$started, $added, $corrected] as $html) {
        expect(fixedMonthErrors($html))->toBe([$reason])
            ->and(fixedMonthTexts($html, '//*[@role="'.Notice::ROLE.'"]'))->toBe([]);
    }
    // 手動入力は、入れた値を残す
    expect(fixedMonthTexts($added, '//input[@type!="hidden"]/@value'))->toBe(['2027-02-10', '06:00', '07:00'])
        ->and(fixedMonthTexts($added, '//select/option[@selected]/@value'))->toBe([(string) $a->id])
        // 編集の移り先は、欄の代わりに理由の出る画面。誤りの表示と同じ文を重ねない
        ->and(fixedMonthReasons($corrected))->toBe([])
        ->and(fixedMonthButtons($corrected))->toBe([])
        ->and(fixedMonthRows())->toBe($before);
})->with([
    '提出済み' => [WorkReportStatus::Submitted, '提出済み'],
    '確認済み' => [WorkReportStatus::Confirmed, '確認済み'],
]);

test('[U2-1] 止まるのは月の初日から末日までで、前の月と次の月の日の手動入力は通る', function () {
    fixedMonthTravel('2027-03-10 10:00:00');
    $a = fixedMonthContract(fixedMonthLogin());
    fixedMonthReport($a);

    foreach (['2027-01-31' => false, '2027-02-01' => true, '2027-02-28' => true, '2027-03-01' => false] as $date => $rejected) {
        $html = (string) followingRedirects()->post(route('engineer.work-records.store'), fixedMonthInput($a, $date))->assertOk()->getContent();
        expect(fixedMonthErrors($html))->toBe($rejected ? [FIXED_MONTH_REASON] : []);
    }
    expect(WorkRecord::query()->orderBy('work_date')->get()->map(fn (WorkRecord $record): string => $record->work_date->toDateString())->all())->toBe(['2027-01-31', '2027-03-01']);
});

test('[U2-1] A の2月が固まっていても、B の2月の記録は足せて直せる', function (WorkReportStatus $status) {
    $engineer = fixedMonthLogin();
    fixedMonthReport(fixedMonthContract($engineer), $status);
    $b = fixedMonthContract($engineer, '案件B');

    expectFixedMonthRecordable($b, fixedMonthRecord($b, '2027-02-09'), '2027-02-08');
})->with([WorkReportStatus::Submitted, WorkReportStatus::Confirmed]);

test('[U2-1] A の2月が固まっていても、3月になれば A の3月の記録は足せて直せる', function (WorkReportStatus $status) {
    $a = fixedMonthContract(fixedMonthLogin());
    fixedMonthReport($a, $status);
    fixedMonthTravel('2027-03-10 10:00:00');

    expectFixedMonthRecordable($a, fixedMonthRecord($a, '2027-03-09'), '2027-03-08');
})->with([WorkReportStatus::Submitted, WorkReportStatus::Confirmed]);

test('[U2-1] 差戻しと下書きの状態なら、その月の記録を足せて直せて閉じられ、画面にも入口が出る', function (WorkReportStatus $status) {
    $a = fixedMonthContract(fixedMonthLogin());
    $record = fixedMonthRecord($a, '2027-02-09');
    $open = fixedMonthRecord($a, '2027-02-08', '13:00:00', null);
    fixedMonthReport($a, $status);

    expect(fixedMonthButtons(fixedMonthHtml(route('engineer.dashboard'))))->toBe([['作業開始', route('engineer.work-records.start.store', $a)]])
        ->and(fixedMonthTexts(fixedMonthHtml(route('engineer.work-records.index')), '//a[.="作業終了を入れる"]'))->toHaveCount(1)
        ->and(fixedMonthTexts(fixedMonthHtml(route('engineer.work-records.show', $record)), '//a[.="記録を直す"]'))->toHaveCount(1)
        ->and(fixedMonthButtons(fixedMonthHtml(route('engineer.work-records.edit', $record))))->toHaveCount(1);
    expectFixedMonthRecordable($a, $record, '2027-02-08');
    expect(fixedMonthErrors((string) followingRedirects()->put(route('engineer.work-records.close.update', $open), ['end_time' => '14:00'])->assertOk()->getContent()))->toBe([])
        ->and($open->refresh()->end_time)->toBe('14:00:00');
})->with([WorkReportStatus::Returned, WorkReportStatus::Draft]);

test('[U2-2] 提出済みの月から外へ移す編集は、日付で移すのも契約で移すのも拒否される', function (string $by) {
    $engineer = fixedMonthLogin();
    $a = fixedMonthContract($engineer);
    $b = fixedMonthContract($engineer, '案件B');
    $record = fixedMonthRecord($a, '2027-02-09');
    // 固まっているのは、直す前の契約と月だけ
    fixedMonthReport($a);
    $before = fixedMonthRows();

    $html = fixedMonthCorrect($record, $by === '日付' ? ['work_date' => '2027-01-29'] : ['contract_id' => (string) $b->id]);

    expect(fixedMonthErrors($html))->toBe([FIXED_MONTH_REASON])
        ->and(fixedMonthRows())->toBe($before);
})->with(['日付', '契約']);

test('[U2-2] 外から提出済みの月へ移す編集は、日付で移すのも契約で移すのも拒否され、入れた値が残る', function (string $by) {
    $engineer = fixedMonthLogin();
    $a = fixedMonthContract($engineer);
    $b = fixedMonthContract($engineer, '案件B');
    $record = $by === '日付' ? fixedMonthRecord($a, '2027-01-29') : fixedMonthRecord($b, '2027-02-09');
    // 固まっているのは、直した後の契約と月だけ
    fixedMonthReport($a);
    $before = fixedMonthRows();

    $html = fixedMonthCorrect($record, $by === '日付' ? ['work_date' => '2027-02-09'] : ['contract_id' => (string) $a->id]);

    expect(fixedMonthErrors($html))->toBe([FIXED_MONTH_NEW_REASON])
        ->and(fixedMonthTexts($html, '//input[@name="work_date"]/@value'))->toBe(['2027-02-09'])
        ->and(fixedMonthTexts($html, '//select/option[@selected]/@value'))->toBe([(string) $a->id])
        ->and(fixedMonthRows())->toBe($before);
})->with(['日付', '契約']);

test('[U2-2] 固まっていない契約と月の間なら、同じ契約の別の月や、同じ月の別の契約が固まっていても移せる', function () {
    $engineer = fixedMonthLogin();
    $a = fixedMonthContract($engineer);
    $b = fixedMonthContract($engineer, '案件B');
    $record = fixedMonthRecord($a, '2027-01-29');
    fixedMonthReport($a);
    fixedMonthReport($b, month: '2027-01-01');

    expect(fixedMonthErrors(fixedMonthCorrect($record, ['contract_id' => (string) $b->id, 'work_date' => '2027-02-09'])))->toBe([])
        ->and($record->refresh()->contract_id)->toBe($b->id)
        ->and($record->work_date->toDateString())->toBe('2027-02-09');
});

test('[U2-3] 固まった月に作業終了の無い記録があっても、作業終了のボタンと閉じる操作は拒否され、記録は変わらない', function (WorkReportStatus $status, string $label) {
    $a = fixedMonthContract(fixedMonthLogin());
    $record = fixedMonthRecord($a, '2027-02-10', '08:00:00', null);
    fixedMonthReport($a, $status);
    $reason = str_replace('提出済み', $label, FIXED_MONTH_REASON);
    $before = fixedMonthRows();

    $ended = (string) followingRedirects()->post(route('engineer.work-records.end.store', $a))->assertOk()->getContent();
    $closed = (string) followingRedirects()->put(route('engineer.work-records.close.update', $record), ['end_time' => '09:00'])->assertOk()->getContent();

    expect(fixedMonthErrors($ended))->toBe([$reason])
        ->and(fixedMonthErrors($closed))->toBe([$reason])
        ->and(fixedMonthReasons($closed))->toBe([])
        ->and(fixedMonthRows())->toBe($before)
        // 閉じられないので、作業終了のボタンも、作業終了を入れる・直す画面の欄も出さない
        ->and(fixedMonthButtons(fixedMonthHtml(route('engineer.dashboard'))))->toBe([]);
    foreach (['engineer.work-records.close.edit', 'engineer.work-records.edit'] as $route) {
        $html = fixedMonthHtml(route($route, $record));
        expect(fixedMonthReasons($html))->toBe([$reason])
            ->and(fixedMonthErrors($html))->toBe([])
            ->and(fixedMonthTexts($html, '//form'))->toBe([]);
    }
})->with([
    '提出済み' => [WorkReportStatus::Submitted, '提出済み'],
    '確認済み' => [WorkReportStatus::Confirmed, '確認済み'],
]);

test('[U2-1][U2-3] 5つの操作は、報告を、エンジニアの行のロックの後・記録と履歴の書き込みの前に読んで決める', function (string $operation) {
    $engineer = fixedMonthLogin();
    $a = fixedMonthContract($engineer);
    $open = in_array($operation, ['作業終了', '閉じる'], true);
    $record = fixedMonthRecord($a, $operation === '作業開始' ? '2027-02-09' : '2027-02-10', '08:00:00', $open ? null : '09:00:00');
    $day = CarbonImmutable::parse('2027-02-10');
    $now = CarbonImmutable::now();
    $run = [
        '作業開始' => fn () => app(StartWork::class)->handle($engineer, $a, $now),
        '作業終了' => fn () => app(EndWork::class)->handle($engineer, $a, $now),
        '手動入力' => fn () => app(AddWorkRecord::class)->handle($engineer, $a->id, $day, '06:00:00', '07:00:00', $now),
        '閉じる' => fn () => app(CloseWorkRecord::class)->handle($engineer, $record, '09:00:00', $now),
        '編集' => fn () => app(CorrectWorkRecord::class)->handle($engineer, $record, CorrectWorkRecord::openedKey($record), new WorkRecordValues($a->id, $day, '08:30:00', '09:00:00'), '入力の誤り', $now),
    ][$operation];
    // 別の画面の提出が、エンジニアの行のロックを待つ間に済んだとみなす（ロックの問い合わせの直後に報告を置く）
    $placed = false;
    DB::listen(function (QueryExecuted $query) use (&$placed, $a): void {
        if (! $placed && str_contains($query->sql, 'for update')) {
            $placed = true;
            fixedMonthReport($a);
        }
    });
    $before = fixedMonthRows();

    expect($run)->toThrow(WorkRecordRuleViolationException::class, FIXED_MONTH_REASON)
        ->and($placed)->toBeTrue()
        ->and(fixedMonthRows())->toBe($before);
})->with(['作業開始', '作業終了', '手動入力', '閉じる', '編集']);

test('[U2-4] 「稼働」と報告の画面は、固まった月の記録と修正履歴への入口を出し、作業終了を入れるリンクの代わりに理由を出す', function () {
    $engineer = fixedMonthLogin();
    $a = fixedMonthContract($engineer);
    $b = fixedMonthContract($engineer, '案件B');
    $record = fixedMonthRecord($a, '2027-02-09');
    fixedMonthRecord($a, '2027-02-08', '13:00:00', null);
    $openB = fixedMonthRecord($b, '2027-02-08', '15:00:00', null);
    fixedMonthReport($a);
    $links = '//dd//a/@href';

    $month = fixedMonthHtml(route('engineer.work-records.index'));
    expect(fixedMonthReasons($month))->toBe([FIXED_MONTH_REASON])
        ->and(fixedMonthTexts($month, $links))->toBe([route('engineer.work-records.show', $record), route('engineer.work-records.close.edit', $openB)])
        ->and(implode(' ', fixedMonthTexts($month, '')))->toContain('13:00〜（作業終了なし）', '記録を直す画面と修正履歴へ進めます');

    $report = fixedMonthHtml(route('engineer.contracts.work-reports.show', [$a, '2027-02']));
    expect(fixedMonthReasons($report))->toBe([FIXED_MONTH_REASON])
        ->and(fixedMonthTexts($report, $links))->toBe([route('engineer.work-records.show', $record)])
        ->and(fixedMonthTexts($report, '//a[.="作業終了を入れる"]'))->toBe([]);

    // その月の契約がすべて固まっていれば、直せるとは書かない
    fixedMonthReport($b);
    $all = fixedMonthHtml(route('engineer.work-records.index'));
    expect(fixedMonthReasons($all))->toHaveCount(2)
        ->and(implode(' ', fixedMonthTexts($all, '')))->toContain('終わった区間の時刻を押すと、修正履歴へ進めます。')
        ->and($all)->not->toContain('記録を直す画面');
});

test('[U2-4] 固まった月の記録の画面は、値と修正履歴を出し、直す入口の代わりに理由を出す。直す画面を直に開いても、欄の代わりに理由が出る', function () {
    $a = fixedMonthContract(fixedMonthLogin());
    $record = fixedMonthRecord($a, '2027-02-09');
    fixedMonthCorrect($record, ['reason' => '開始の誤り']);
    $open = fixedMonthRecord($a, '2027-02-08', '13:00:00', null);
    fixedMonthReport($a);

    $html = fixedMonthHtml(route('engineer.work-records.show', $record));
    expect(fixedMonthReasons($html))->toBe([FIXED_MONTH_REASON])
        ->and(fixedMonthTexts($html, '//a/@href'))->toBe([route('engineer.work-records.index', ['month' => '2027-02'])])
        ->and(fixedMonthTexts($html, '//dt[.="修正理由"]/following-sibling::dd[1]'))->toBe(['開始の誤り']);

    $html = fixedMonthHtml(route('engineer.work-records.show', $open));
    expect(fixedMonthReasons($html))->toBe([FIXED_MONTH_REASON])
        ->and(fixedMonthTexts($html, '//a/@href'))->toBe([route('engineer.work-records.index', ['month' => '2027-02'])]);

    $html = fixedMonthHtml(route('engineer.work-records.edit', $record));
    expect(fixedMonthReasons($html))->toBe([FIXED_MONTH_REASON])
        ->and(fixedMonthTexts($html, '//h1'))->toBe(['記録を直す'])
        ->and(fixedMonthTexts($html, '//dd'))->toBe(['案件A', '案件Aの会社', '2027年2月9日（火）', '9:00', '10:00'])
        ->and(fixedMonthTexts($html, '//form'))->toBe([])
        ->and(fixedMonthTexts($html, '//a/@href'))->toBe([route('engineer.work-records.show', $record)]);
});

test('[U2-4] ホームは、契約が1件で今月が固まっていれば、作業開始の代わりに理由を出す。前の月が固まっているだけなら作業開始を出す', function (WorkReportStatus $status, string $label) {
    $a = fixedMonthContract(fixedMonthLogin());
    fixedMonthReport($a, $status, '2027-01-01');
    $html = fixedMonthHtml(route('engineer.dashboard'));
    expect(fixedMonthReasons($html))->toBe([])
        ->and(fixedMonthButtons($html))->toBe([['作業開始', route('engineer.work-records.start.store', $a)]]);

    fixedMonthReport($a, $status);
    $html = fixedMonthHtml(route('engineer.dashboard'));
    expect(fixedMonthReasons($html))->toBe([str_replace('提出済み', $label, FIXED_MONTH_REASON)])
        ->and(fixedMonthButtons($html))->toBe([])
        ->and(fixedMonthTexts($html, '//a'))->toBe(['案件A', '「稼働」で過去の日の記録を入れる']);
})->with([
    '提出済み' => [WorkReportStatus::Submitted, '提出済み'],
    '確認済み' => [WorkReportStatus::Confirmed, '確認済み'],
]);

test('[U2-4] 契約が2件で片方だけ固まっていれば、ホームは選ぶ画面へのリンクを出し、選ぶ画面は、固まった契約に理由を、もう片方に作業開始を出す', function () {
    $engineer = fixedMonthLogin();
    $a = fixedMonthContract($engineer);
    $b = fixedMonthContract($engineer, '案件B');
    fixedMonthReport($a);
    // 案件名から契約の詳細へ進める（ExecPlan 039 U3）
    $contractLinks = [route('engineer.contracts.show', $a), route('engineer.contracts.show', $b)];

    $home = fixedMonthHtml(route('engineer.dashboard'));
    expect(fixedMonthReasons($home))->toBe([FIXED_MONTH_REASON])
        ->and(fixedMonthButtons($home))->toBe([])
        ->and(fixedMonthTexts($home, '//a/@href'))->toBe([route('engineer.work-records.start.create'), ...$contractLinks, route('engineer.work-records.index')]);

    $choose = fixedMonthHtml(route('engineer.work-records.start.create'));
    expect(fixedMonthReasons($choose))->toBe([FIXED_MONTH_REASON])
        ->and(fixedMonthTexts($choose, '//dt[.="案件"]/following-sibling::dd[1]'))->toBe(['案件A', '案件B'])
        ->and(fixedMonthTexts($choose, '//p[.="記録する契約を選んでください。"]'))->toHaveCount(1)
        ->and(fixedMonthButtons($choose))->toBe([['作業開始', route('engineer.work-records.start.store', $b)]]);

    // B が作業中なら、作業終了のリンクになる
    post(route('engineer.work-records.start.store', $b))->assertSessionHas(Notice::SESSION_KEY);
    expect(fixedMonthTexts(fixedMonthHtml(route('engineer.dashboard')), '//a/@href'))->toBe([route('engineer.work-records.end.create'), ...$contractLinks, route('engineer.work-records.index')])
        ->and(fixedMonthButtons(fixedMonthHtml(route('engineer.work-records.end.create'))))->toBe([['作業終了', route('engineer.work-records.end.store', $b)]]);
});

test('[U2-4] 契約が2件でどちらも固まっていても、ホームと選ぶ画面は開け、作業開始のリンクもボタンも出さず、契約ごとに理由を出す', function () {
    $engineer = fixedMonthLogin();
    $a = fixedMonthContract($engineer);
    $b = fixedMonthContract($engineer, '案件B');
    fixedMonthReport($a);
    fixedMonthReport($b, WorkReportStatus::Confirmed);
    $reasons = [FIXED_MONTH_REASON, str_replace('提出済み', '確認済み', FIXED_MONTH_REASON)];

    $home = fixedMonthHtml(route('engineer.dashboard'));
    expect(fixedMonthReasons($home))->toBe($reasons)
        ->and(fixedMonthButtons($home))->toBe([])
        ->and(fixedMonthTexts($home, '//a/@href'))->toBe([route('engineer.contracts.show', $a), route('engineer.contracts.show', $b), route('engineer.work-records.index')]);

    $choose = fixedMonthHtml(route('engineer.work-records.start.create'));
    expect(fixedMonthReasons($choose))->toBe($reasons)
        ->and(fixedMonthButtons($choose))->toBe([])
        ->and($choose)->not->toContain('記録する契約を選んでください。');
});

test('[U2-4] 状態を読む画面は、契約・記録・報告が増えても問い合わせの数が変わらず、全列で読まない', function (string $route) {
    $engineer = fixedMonthLogin();
    $first = null;
    $counts = [];
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    foreach ([2, 3] as $contracts) {
        for ($i = 0; $i < $contracts; $i++) {
            $contract = fixedMonthContract($engineer);
            fixedMonthRecord($contract, '2027-02-10');
            $first ??= fixedMonthRecord($contract, '2027-02-09');
            fixedMonthReport($contract);
            fixedMonthReport($contract, month: '2027-01-01');
        }
        // 前の要求で読んだ関連を持ち越さないよう、ユーザーを読み直す
        actingAs($engineer->user()->sole());
        $count = 0;
        $parameters = in_array($route, ['engineer.work-records.show', 'engineer.work-records.edit'], true) ? [$first] : [];
        NarrowSelect::assertNarrow(fn () => get(route($route, $parameters))->assertOk(), ['contracts', 'projects', 'clients', 'work_records', 'work_reports']);
        $counts[] = $count;
    }
    expect($counts[1])->toBe($counts[0]);
})->with(['engineer.dashboard', 'engineer.work-records.start.create', 'engineer.work-records.index', 'engineer.work-records.show', 'engineer.work-records.edit']);
