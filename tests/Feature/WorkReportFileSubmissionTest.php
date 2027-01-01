<?php

use App\Actions\ChangeContractTerms;
use App\Actions\ContractTerms;
use App\Actions\CorrectContract;
use App\Actions\EndContractEarly;
use App\Actions\SubmitWorkReport;
use App\Actions\SubmitWorkReportWithFile;
use App\Actions\WorkReportFileLimit;
use App\Enums\ContractPartyType;
use App\Enums\WorkReportStatus;
use App\Exceptions\ContractRuleViolationException;
use App\Exceptions\WorkReportFileNotStoredException;
use App\Http\Requests\WorkReportFileRequest;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use App\Models\WorkReportFile;
use App\View\Notice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToRetrieveMetadata;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\NarrowSelect;
use Tests\Support\OpenedRows;
use Tests\Support\PageHeading;
use Tests\Support\WorkReportUploads;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\call;
use function Pest\Laravel\followingRedirects;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;
use function Pest\Laravel\travelTo;
use function Pest\Laravel\withoutExceptionHandling;
use function Pest\Laravel\withServerVariables;

// 現場指定のファイルと、手で入れた合計での稼働報告の提出（ExecPlan 022 U1・U2。work-record-and-report-design.md「7」、open-questions.md「2.7」、
// hosting-and-operations-constraints.md「3.3」）。テストの名前の先頭の [U1-n]・[U2-n] は、ExecPlan の受け入れ条件の [U1]・[U2] の n 行目。
// マイグレーションの適用と取り消しは MigrationRollbackTest、種類の列の制約は EnumCheckGateTest と EnumCheckConstraintTest が見る。
// 「今」は断らなければ2027年2月10日（水）10時0分（日本時間）。エンジニア E に、別の案件の agent_engineer の契約 A と C（1月1日〜4月30日）があり、
// A の1月の記録は28日の 9:00〜17:30 と29日の 9:00〜12:00（和は690分）。C に記録は無い。クライアント担当者 P は、A と C の案件の会社

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake(WorkReportFile::DISK);
    // 上限は PHP の設定で変わる（初めの値は 2M）。動かす場所によらず Tulpa の上限（5MB）で見るため、十分に大きい設定を渡す
    app()->instance(WorkReportFileLimit::class, new WorkReportFileLimit('100M', '100M'));
    fileReportTravel('2027-02-10 10:00:00');
});

function fileReportTravel(string $time): void
{
    travelTo(CarbonImmutable::parse($time, 'Asia/Tokyo'));
}

/**
 * E でログインし、契約 A と C を作る
 *
 * @return array{Engineer, Contract, Contract}
 */
function fileReportWorld(): array
{
    $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly())->createOne();
    $client = Client::factory()->createOne(['name' => '会社X']);
    $a = fileReportContract($engineer, $client, '案件A');
    $c = fileReportContract($engineer, $client, '案件C');
    fileReportRecord($a, '2027-01-28', '09:00:00', '17:30:00');
    fileReportRecord($a, '2027-01-29');
    actingAs($engineer->user()->sole());

    return [$engineer, $a, $c];
}

function fileReportContract(Engineer $engineer, Client $client, string $title, string $start = '2027-01-01', string $end = '2027-04-30', ContractPartyType $party = ContractPartyType::AgentEngineer): Contract
{
    return Contract::factory()->for(Project::factory()->for($client)->state(['title' => $title]))->for($engineer)
        ->createOne(['contract_party_type' => $party, 'start_date' => $start, 'end_date' => $end]);
}

/**
 * E の、期間だけが違う別の案件の契約
 */
function fileReportPeriod(string $start, string $end): Contract
{
    return fileReportContract(fileReportWorld()[0], Client::factory()->createOne(), '期間の違う案件', $start, $end);
}

function fileReportRecord(Contract $contract, string $date, string $start = '09:00:00', ?string $end = '12:00:00'): WorkRecord
{
    return WorkRecord::factory()->for($contract)->createOne(['work_date' => $date, 'start_time' => $start, 'end_time' => $end]);
}

/**
 * 入力の画面の URL（送り先も同じ）
 */
function fileReportUrl(Contract|int $contract, string $month = '2027-01'): string
{
    return route('engineer.contracts.work-report-files.create', [$contract, $month]);
}

function fileReportShowUrl(Contract $contract, string $month = '2027-01'): string
{
    return route('engineer.contracts.work-reports.show', [$contract, $month]);
}

function fileReportHtml(string $url): string
{
    return (string) get($url)->assertOk()->getContent();
}

/**
 * 本文の枠の中で、XPath に当たる要素の文字（空白の並びは1つにまとめる）
 *
 * @return list<string>
 */
function fileReportTexts(string $html, string $xpath): array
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
 * 項目の名前 => 値
 *
 * @return array<string, string>
 */
function fileReportItems(string $html): array
{
    return array_combine(fileReportTexts($html, '//dt'), fileReportTexts($html, '//dd'));
}

/**
 * @return list<string>
 */
function fileReportErrors(string $html): array
{
    return fileReportTexts($html, '//*[@role="alert"]');
}

/**
 * 今の記録と報告に合う、画面を開いた時点の値（画面が入力欄を出さない月へ、直接送るのに使う）
 */
function fileReportKey(Contract $contract, string $month = '2027-01'): string
{
    $target = CarbonImmutable::parse($month.'-01');

    return SubmitWorkReport::openedKey(SubmitWorkReport::records($contract->id, $target), SubmitWorkReport::report($contract->id, $target));
}

/**
 * 直接送り、移り先の HTML を返す。$input で欄を替える（null なら欄を送らない）
 *
 * @param  array<string, mixed>  $input
 */
function fileReportSend(Contract $contract, string $month = '2027-01', array $input = []): string
{
    return (string) followingRedirects()->post(fileReportUrl($contract, $month), fileReportInput($contract, $month, $input))->assertOk()->getContent();
}

/**
 * @param  array<string, mixed>  $input
 * @return array<string, mixed>
 */
function fileReportInput(Contract $contract, string $month = '2027-01', array $input = []): array
{
    return array_filter([
        'opened_records' => fileReportKey($contract, $month),
        'file' => WorkReportUploads::upload('報告.pdf', WorkReportUploads::pdf()),
        'hours' => '40',
        'minutes' => '0',
        ...$input,
    ], fn (mixed $value): bool => $value !== null);
}

/**
 * @return list<string>
 */
function fileReportStored(): array
{
    return Storage::disk(WorkReportFile::DISK)->allFiles();
}

/**
 * 報告・履歴・ファイルの行・保存されたファイルの数
 *
 * @return array{int, int, int, int}
 */
function fileReportCounts(): array
{
    return [DB::table('work_reports')->count(), DB::table('work_report_events')->count(), DB::table('work_report_files')->count(), count(fileReportStored())];
}

/**
 * 契約の月の報告（状態・合計）と、履歴（種類・合計・報告と同じファイルか）
 *
 * @return array{string, int, list<array{string, int, bool}>}
 */
function fileReportRows(Contract $contract, string $month = '2027-01'): array
{
    $report = WorkReport::query()->whereBelongsTo($contract)->where('target_month', $month.'-01')->sole();
    $events = [];
    foreach ($report->events()->orderBy('id')->get() as $event) {
        $events[] = [$event->type->value, $event->total_minutes, $event->work_report_file_id === $report->work_report_file_id];
    }

    return [$report->status->value, $report->total_minutes, $events];
}

/**
 * A と C の案件の会社の担当者 P
 */
function fileReportClientContact(Contract $contract): User
{
    $user = User::factory()->clientContact()->createOne();
    ClientContact::factory()->for($contract->project()->sole()->client()->sole())->for($user)->createOne();

    return $user;
}

test('[U1-1] 契約の詳細から月を選び、記録の無い1月を PDF と 152時間30分で提出すると、合計・ファイルの名前・提出日時が出て、その月に記録を足せなくなる', function () {
    [$engineer, , $c] = fileReportWorld();

    // URL を打たずに、リンクだけで進む
    $detail = fileReportHtml(route('engineer.contracts.show', $c));
    $choose = fileReportTexts($detail, '//a[contains(., "現場指定のファイル")]/@href');
    expect($choose)->toHaveCount(1);
    $months = fileReportHtml($choose[0] ?? '');
    expect(fileReportTexts($months, '//tbody//td'))->toBe(['2027年2月', '下書き', '2027年1月', '下書き']);
    $january = fileReportTexts($months, '//a[.="2027年1月"]/@href')[0] ?? '';
    $form = fileReportHtml($january);
    PageHeading::assertOne($form, '2027年1月の稼働報告をファイルで提出');
    expect(fileReportItems($form))->toBe(['案件' => '案件C（会社X）'])
        ->and(implode(' ', fileReportTexts($form, '//form')))
        ->toContain('PDF（.pdf）か Excel（.xlsx）')
        ->toContain('提出すると、差し戻されるまで、この契約の2027年1月の記録を足すことも変えることもできません。')
        ->and(fileReportTexts($form, '//form/@enctype'))->toBe(['multipart/form-data'])
        ->and(fileReportTexts($form, '//form/@autocomplete'))->toBe(['off']);

    $html = (string) followingRedirects()->post(fileReportTexts($form, '//form/@action')[0] ?? '', [
        'opened_records' => fileReportTexts($form, '//input[@name="opened_records"]/@value')[0] ?? '',
        'file' => WorkReportUploads::upload('1月 <b>報告.pdf', WorkReportUploads::pdf()),
        'hours' => '152',
        'minutes' => '30',
    ])->assertOk()->getContent();

    expect(fileReportTexts($html, '//*[@role="'.Notice::ROLE.'"]'))->toBe(['2027年1月の稼働報告を提出しました'])
        ->and(fileReportErrors($html))->toBe([])
        ->and($html)->not->toContain('<b>')
        ->and(fileReportItems($html))->toBe([
            '案件' => '案件C',
            'クライアント' => '会社X',
            '状態' => '提出済み',
            '報告の合計' => '152時間30分',
            '現場指定のファイル' => '1月 <b>報告.pdf',
            '提出日時' => '2027年2月10日（水） 10:00',
        ])
        ->and(fileReportRows($c))->toBe(['submitted', 9150, [['submitted', 9150, true]]])
        ->and(fileReportCounts())->toBe([1, 1, 1, 1])
        ->and(DB::table('work_report_events')->value('acted_by_user_id'))->toBe($engineer->user_id);

    post(route('engineer.work-records.store'), ['contract_id' => (string) $c->id, 'work_date' => '2027-01-15', 'start_time' => '09:00', 'end_time' => '10:00'])
        ->assertSessionHasErrors('work_record');
    expect($c->workRecords()->count())->toBe(0)
        // 提出した月は、選ぶ画面でも入力の画面でも、もう入れられない
        ->and(fileReportTexts(fileReportHtml(route('engineer.contracts.work-report-files.index', $c)), '//tbody//a'))->toBe(['2027年2月'])
        ->and(fileReportTexts(fileReportHtml(fileReportUrl($c)), '//form'))->toBe([])
        ->and(fileReportTexts(fileReportHtml(fileReportShowUrl($c)), '//a[contains(., "ファイル")]'))->toBe([]);
});

test('[U1-2] 記録のある1月をファイルと 160時間30分で出すと、報告の合計と稼働記録の合計が両方出て、一覧は報告の合計になり、記録は変わらない', function () {
    [, $a] = fileReportWorld();
    $records = DB::table('work_records')->orderBy('id')->get()->toJson();
    expect(fileReportItems(fileReportHtml(fileReportUrl($a))))->toBe(['案件' => '案件A（会社X）', '稼働記録の合計' => '11時間30分'])
        ->and(fileReportTexts(fileReportHtml(fileReportShowUrl($a)), '//a[.="現場指定のファイルで提出する"]/@href'))->toBe([fileReportUrl($a)]);

    $html = fileReportSend($a, input: ['hours' => '160', 'minutes' => '30']);

    expect(fileReportRows($a))->toBe(['submitted', 9630, [['submitted', 9630, true]]])
        ->and(fileReportItems($html))->toBe([
            '案件' => '案件A', 'クライアント' => '会社X', '状態' => '提出済み', '報告の合計' => '160時間30分', '現場指定のファイル' => '報告.pdf',
            '稼働記録の合計' => '11時間30分', '提出日時' => '2027年2月10日（水） 10:00', ...array_slice(fileReportItems($html), 7),
        ])
        ->and(fileReportTexts(fileReportHtml(route('engineer.contracts.show', $a)), '//table//tbody//td'))->toBe(['2027年1月', '提出済み', '160時間30分'])
        ->and(DB::table('work_records')->orderBy('id')->get()->toJson())->toBe($records);
    foreach (['不一致', '誤り', '警告', '違い', '未入力'] as $word) {
        expect(implode(' ', fileReportTexts($html, '')))->not->toContain($word);
    }
});

test('[U1-3] 今月をファイルで出すと、ホームの今月の合計がその時間になり、その契約の作業開始だけが拒否される', function () {
    [, $a, $c] = fileReportWorld();
    expect(fileReportErrors(fileReportSend($c, '2027-02', ['hours' => '40', 'minutes' => '0'])))->toBe([]);

    expect(implode(' ', fileReportTexts(fileReportHtml(route('engineer.dashboard')), '')))->toContain('2027年2月の合計 40時間0分');
    post(route('engineer.work-records.start.store', $c))->assertSessionHasErrors('work_record');
    expect($c->workRecords()->count())->toBe(0);
    post(route('engineer.work-records.start.store', $a))->assertSessionHasNoErrors();
    expect($a->workRecords()->where('work_date', '2027-02-10')->count())->toBe(1);
});

test('[U1-4] 今日までに契約の期間に入る日が無い月は、画面に入力欄が無く、直接送っても拒否される', function (string $start, string $end, string $month) {
    $contract = fileReportPeriod($start, $end);
    $html = fileReportHtml(fileReportUrl($contract, $month));
    expect(fileReportTexts($html, '//form'))->toBe([])
        ->and(fileReportTexts($html, '//p[.="'.SubmitWorkReportWithFile::NO_DAY_IN_PERIOD.'"]'))->toHaveCount(1);

    $rejected = fileReportSend($contract, $month);
    expect(fileReportErrors($rejected))->toBe([SubmitWorkReportWithFile::NO_DAY_IN_PERIOD])
        // 同じ文を2つ並べない
        ->and(substr_count($rejected, SubmitWorkReportWithFile::NO_DAY_IN_PERIOD))->toBe(1)
        ->and(fileReportCounts())->toBe([0, 0, 0, 0]);
})->with([
    'まだ始まっていない月' => ['2027-01-01', '2027-04-30', '2027-03'],
    '契約より前の月' => ['2027-01-01', '2027-04-30', '2026-12'],
    '契約が終わった後の月' => ['2027-01-01', '2027-01-15', '2027-02'],
    '契約が翌月から始まる月' => ['2027-02-05', '2027-04-30', '2027-01'],
    '[U1-5] 今月の、まだ始まっていない契約' => ['2027-02-20', '2027-04-30', '2027-02'],
]);

test('[U1-4] 契約の期間に1日でも入る月は出せる', function (string $start, string $end) {
    $contract = fileReportPeriod($start, $end);

    expect(fileReportErrors(fileReportSend($contract)))->toBe([])
        ->and(fileReportCounts())->toBe([1, 1, 1, 1]);
})->with(['末日に始まる' => ['2027-01-31', '2027-04-30'], '月の途中で終わる' => ['2027-01-01', '2027-01-15'], '1日に終わる' => ['2026-12-01', '2027-01-01']]);

test('[U1-4] 月を選ぶ画面は、出せる月だけを新しい順に並べ、契約の詳細は、出せる月があるときだけ入口を出す', function (string $start, string $end, array $months) {
    $contract = fileReportPeriod($start, $end);

    $html = fileReportHtml(route('engineer.contracts.work-report-files.index', $contract));
    $detail = fileReportHtml(route('engineer.contracts.show', $contract));
    expect(fileReportTexts($html, '//tbody//a'))->toBe($months)
        ->and(fileReportTexts($detail, '//a[contains(., "現場指定のファイル")]'))->toHaveCount($months === [] ? 0 : 1)
        // 終わった契約の終了日を、月の計算で書き換えない
        ->and(implode(' ', fileReportTexts($detail, '')))->toContain('〜'.CarbonImmutable::parse($end)->format('Y年n月j日'));
})->with([
    '続いている' => ['2026-11-30', '2027-04-30', ['2027年2月', '2027年1月', '2026年12月', '2026年11月']],
    '終わった' => ['2027-01-01', '2027-01-15', ['2027年1月']],
    'まだ始まっていない' => ['2027-02-20', '2027-04-30', []],
]);

test('[U1-5] 2月20日に始まる契約の2月は、2月20日になれば出せる', function () {
    $contract = fileReportPeriod('2027-02-20', '2027-04-30');
    fileReportTravel('2027-02-19 23:59:59');
    expect(fileReportErrors(fileReportSend($contract, '2027-02')))->toBe([SubmitWorkReportWithFile::NO_DAY_IN_PERIOD]);
    fileReportTravel('2027-02-20 00:00:00');
    expect(fileReportErrors(fileReportSend($contract, '2027-02')))->toBe([])
        ->and(fileReportCounts())->toBe([1, 1, 1, 1]);
});

test('[U1-6] 作業終了の無い記録が残る月は、稼働記録の和での提出と同じ文で拒否され、作業終了を入れると通る', function () {
    [, $a] = fileReportWorld();
    $open = fileReportRecord($a, '2027-01-30', '09:00:00', null);

    expect(fileReportTexts(fileReportHtml(fileReportUrl($a)), '//p[.="'.SubmitWorkReport::NOT_ENDED.'"]'))->toHaveCount(1)
        ->and(fileReportTexts(fileReportHtml(fileReportShowUrl($a)), '//a[contains(., "ファイル")]'))->toBe([])
        ->and(fileReportErrors(fileReportSend($a)))->toBe([SubmitWorkReport::NOT_ENDED])
        ->and(fileReportCounts())->toBe([0, 0, 0, 0]);

    put(route('engineer.work-records.close.update', $open), ['end_time' => '10:00'])->assertSessionHas(Notice::SESSION_KEY);
    expect(fileReportErrors(fileReportSend($a)))->toBe([])
        ->and(fileReportCounts())->toBe([1, 1, 1, 1]);
});

test('[U1-6] 時間の重なる記録が残る月は、稼働記録の和での提出と同じ文で拒否され、重ならない時刻に直すと通る', function () {
    [, $a] = fileReportWorld();
    $overlapping = fileReportRecord($a, '2027-01-28', '10:00:00', '11:00:00');

    expect(fileReportErrors(fileReportSend($a)))->toBe([SubmitWorkReport::OVERLAPPING])
        ->and(fileReportCounts())->toBe([0, 0, 0, 0]);

    $edit = fileReportHtml(route('engineer.work-records.edit', $overlapping));
    put(route('engineer.work-records.update', $overlapping), [
        'opened_values' => fileReportTexts($edit, '//input[@name="opened_values"]/@value')[0] ?? '',
        'contract_id' => (string) $a->id, 'work_date' => '2027-01-28', 'start_time' => '10:00', 'end_time' => '10:00', 'reason' => '入力の誤り',
    ])->assertSessionHas(Notice::SESSION_KEY);
    expect(fileReportErrors(fileReportSend($a)))->toBe([])
        ->and(fileReportCounts())->toBe([1, 1, 1, 1]);
});

test('[U1-7] 合計は、1分からその月の日数 × 24時間までを受け付ける', function (string $month, string $hours, string $minutes, int $total) {
    [, , $c] = fileReportWorld();

    expect(fileReportErrors(fileReportSend($c, $month, ['hours' => $hours, 'minutes' => $minutes])))->toBe([])
        ->and(fileReportRows($c, $month))->toBe(['submitted', $total, [['submitted', $total, true]]]);
})->with([
    ['2027-01', '0', '1', 1], ['2027-01', '744', '0', 44640], ['2027-02', '672', '0', 40320],
    // 先頭に 0 を付けて入れる
    ['2027-01', '152', '00', 9120], ['2027-01', '152', '05', 9125], ['2027-01', '0160', '30', 9630], ['2027-01', '000', '01', 1], ['2027-01', '0744', '000', 44640],
]);

test('[U1-7] 範囲の外の合計と、時間と分の形でない合計は拒否され、何も増えない', function (string $month, ?string $hours, ?string $minutes, ?string $shown = null) {
    [, , $c] = fileReportWorld();

    $html = fileReportSend($c, $month, ['hours' => $hours, 'minutes' => $minutes]);
    expect(fileReportErrors($html))->not->toBe([])
        // 入れた値は欄に残る（先頭の 0 は除いた、同じ値になる）
        ->and(fileReportTexts($html, '//input[@name="hours"]/@value'))->toBe([$shown ?? $hours ?? ''])
        ->and(fileReportCounts())->toBe([0, 0, 0, 0]);
})->with([
    '0分' => ['2027-01', '0', '0'],
    '1月の上限の次' => ['2027-01', '744', '1'],
    '2月の上限の次' => ['2027-02', '672', '1'],
    '負の時間' => ['2027-01', '-1', '0'],
    '負の分' => ['2027-01', '1', '-1'],
    '60分' => ['2027-01', '10', '60'],
    '小数' => ['2027-01', '152.5', '0'],
    '空' => ['2027-01', '', ''],
    '時間だけ' => ['2027-01', '152', ''],
    '分の欄が無い' => ['2027-01', '152', null],
    '先頭に 0 の付いた0分' => ['2027-01', '000', '00', '0'],
    '先頭に 0 の付いた60分' => ['2027-01', '10', '060'],
    '先頭に 0 の付いた上限の次' => ['2027-01', '0744', '01', '744'],
    '先頭に 0 の付いた小数' => ['2027-01', '0152.5', '0'],
    '先頭に 0 の付いた負の時間' => ['2027-01', '-01', '0'],
    '符号の後の 0' => ['2027-01', '+01', '0'],
    '指数' => ['2027-01', '01e2', '0'],
    '16進' => ['2027-01', '0x10', '0'],
    '全角の数字' => ['2027-01', '１５２', '0'],
    '先頭に 0 の付いた全角の数字' => ['2027-01', '0１５２', '0'],
    '間の空白' => ['2027-01', '01 52', '0'],
    '空白だけ' => ['2027-01', '152', ' '],
    '整数に収まらない' => ['2027-01', '9223372036854775807', '0'],
]);

test('[U1-7] 時間と分は、半角の数字だけを受け付け、ほかの形は誤りの文を1つだけ出して拒否する', function (string $field, string $label, string $value) {
    [, , $c] = fileReportWorld();

    $html = fileReportSend($c, input: ['hours' => '1', 'minutes' => '1', $field => $value]);

    expect(fileReportErrors($html))->toBe(["{$label}は半角の数字だけで入力してください。"])
        // 入れた値は欄に残る（空白の並びは、比べるときに1つにまとまる）
        ->and(fileReportTexts($html, "//input[@name='{$field}']/@value"))->toBe([(string) preg_replace('/\s+/u', ' ', $value)])
        ->and(fileReportCounts())->toBe([0, 0, 0, 0]);
})->with(['時間' => ['hours', '報告の合計（時間）'], '分' => ['minutes', '報告の合計（分）']])
    ->with(['正の符号' => '+1', '負の 0' => '-0', '正の 0' => '+0', '負の数' => '-1', '小数' => '1.0', '全角' => '１０', '間の空白' => '1 0', '間の全角の空白' => '1　0', '間の改行' => "1\n0"]);

test('[U1-7] 合計の上限を超えたときの文は、その月の上限を伝える', function () {
    [, , $c] = fileReportWorld();

    expect(fileReportErrors(fileReportSend($c, '2027-02', ['hours' => '672', 'minutes' => '1'])))->toBe(['報告の合計は、0時間1分から672時間0分までで入れてください。']);
});

test('[U1-8] PDF と Excel を受け付け、種類と大きさは中身から決める。申告された種類は見ない', function (string $name, string $content, string $type) {
    [, , $c] = fileReportWorld();

    expect(fileReportErrors(fileReportSend($c, input: ['file' => WorkReportUploads::upload($name, $content, 'text/html')])))->toBe([])
        ->and(WorkReportFile::query()->sole()->only(['name', 'size']))->toBe(['name' => $name, 'size' => strlen($content)])
        ->and(DB::table('work_report_files')->value('type'))->toBe($type)
        ->and(Storage::disk(WorkReportFile::DISK)->get(WorkReportFile::query()->sole()->path))->toBe($content);
})->with([
    'PDF' => ['報告.pdf', WorkReportUploads::pdf(), 'pdf'],
    '大文字の拡張子' => ['REPORT.PDF', WorkReportUploads::pdf(), 'pdf'],
    'Excel（種類を書いた部品が先頭）' => ['報告.xlsx', WorkReportUploads::xlsx(WorkReportUploads::TYPES_FIRST), 'xlsx'],
    'Excel（種類を書いた部品が末尾）' => ['報告.xlsx', WorkReportUploads::xlsx(WorkReportUploads::TYPES_LAST), 'xlsx'],
]);

test('[U1-9] 拡張子と中身が食い違うファイルと、5MB を超えるファイルは、申告された種類が PDF でも拒否され、何も増えない', function (string $name, string $content, string $message) {
    [, , $c] = fileReportWorld();

    $html = fileReportSend($c, input: ['file' => WorkReportUploads::upload($name, $content, 'application/pdf')]);
    expect(fileReportErrors($html))->toBe([$message])
        ->and(fileReportTexts($html, '//input[@name="hours"]/@value'))->toBe(['40'])
        ->and(fileReportCounts())->toBe([0, 0, 0, 0]);
})->with([
    '中身が PDF の .xlsx' => ['報告.xlsx', WorkReportUploads::pdf(), WorkReportFileRequest::UNSUPPORTED],
    '中身が Excel の .pdf' => ['報告.pdf', WorkReportUploads::xlsx(), WorkReportFileRequest::UNSUPPORTED],
    '中身が HTML の .pdf' => ['報告.pdf', '<!DOCTYPE html><html><body>報告</body></html>', WorkReportFileRequest::UNSUPPORTED],
    '5242881 バイト' => ['報告.pdf', WorkReportUploads::pdf(5242881), '現場指定のファイルが大きすぎます。1つ 5MB までのファイルを1つ選んでください。'],
]);

test('[U1-9] ファイルが無い・文字列・受け取りに失敗した送信は、日本語の文で拒否され、何も増えない', function (Closure $file, string $message) {
    [, , $c] = fileReportWorld();

    expect(fileReportErrors(fileReportSend($c, input: ['file' => $file()])))->toBe([$message])
        ->and(fileReportCounts())->toBe([0, 0, 0, 0]);
})->with([
    '無い' => [fn () => null, '現場指定のファイルを選んでください。'],
    '文字列' => [fn () => '報告.pdf', '1つ 5MB までのファイルを1つ選んでください。'],
    '受け取りに失敗' => [fn () => new UploadedFile('', '報告.pdf', null, UPLOAD_ERR_INI_SIZE, true), '現場指定のファイルを受け取れませんでした。1つ 5MB までのファイルを1つ選んでください。'],
]);

test('[U1-11] 同じ内容を2回送ると、2回目は「すでに提出」の文で拒否され、報告・履歴・保存されたファイルは1つずつ', function () {
    [, , $c] = fileReportWorld();
    $key = fileReportKey($c);

    expect(fileReportErrors(fileReportSend($c, input: ['opened_records' => $key])))->toBe([])
        ->and(fileReportErrors(fileReportSend($c, input: ['opened_records' => $key])))->toBe([SubmitWorkReport::ALREADY_SUBMITTED])
        ->and(fileReportCounts())->toBe([1, 1, 1, 1]);
});

test('[U1-11] 画面を開いた後に記録が増えていたら拒否され、ファイルは保存されない。移り先の画面からは出し直せる', function () {
    [, $a] = fileReportWorld();
    $key = fileReportTexts(fileReportHtml(fileReportUrl($a)), '//input[@name="opened_records"]/@value')[0] ?? '';
    fileReportRecord($a, '2027-01-30');

    $html = fileReportSend($a, input: ['opened_records' => $key, 'hours' => '160']);
    expect(fileReportErrors($html))->toBe([SubmitWorkReport::STALE])
        ->and(fileReportCounts())->toBe([0, 0, 0, 0])
        ->and(fileReportItems($html))->toMatchArray(['稼働記録の合計' => '14時間30分'])
        ->and(fileReportTexts($html, '//input[@name="hours"]/@value'))->toBe(['160']);

    $current = fileReportTexts($html, '//input[@name="opened_records"]/@value')[0] ?? '';
    expect(fileReportErrors(fileReportSend($a, input: ['opened_records' => $current])))->toBe([])
        ->and(fileReportCounts())->toBe([1, 1, 1, 1]);
});

test('[U1-11] 欄の誤りで開き直した画面は、最初に開いた時点の値のまま送るので、間に増えた記録に気づかずに提出できない。値が無い・配列でも、例外で落ちずに拒否される', function () {
    [, $a] = fileReportWorld();
    $key = fileReportKey($a);
    fileReportRecord($a, '2027-01-30');

    expect(fileReportTexts(fileReportSend($a, input: ['opened_records' => $key, 'hours' => '']), '//input[@name="opened_records"]/@value'))->toBe([$key]);
    foreach ([null, ['x'], ''] as $opened) {
        expect(fileReportErrors(fileReportSend($a, input: ['opened_records' => $opened])))->toBe([SubmitWorkReport::STALE]);
    }
    expect(fileReportCounts())->toBe([0, 0, 0, 0]);
});

test('[U1-12] ファイルは、既定のディスクが公開のものでも非公開のディスクに乱数の名前で置かれ、public/ に増えず、/storage/ に続けた URL は 404', function () {
    Storage::fake('public');
    config(['filesystems.default' => 'public']);
    [, , $c] = fileReportWorld();
    $public = count(File::allFiles(public_path()));

    fileReportSend($c, input: ['file' => WorkReportUploads::upload('meishou-mejirushi.pdf', WorkReportUploads::pdf())]);

    $path = WorkReportFile::query()->sole()->path;
    expect(fileReportStored())->toBe([$path])
        ->and($path)->toMatch('#\Awork-report-files/[A-Za-z0-9]{40}\.pdf\z#')
        ->and($path)->not->toContain('mejirushi')
        ->and(Storage::disk('public')->allFiles())->toBe([])
        ->and(count(File::allFiles(public_path())))->toBe($public)
        ->and(config('filesystems.disks.local'))->toMatchArray(['serve' => false])
        ->and(config('filesystems.disks.local'))->not->toHaveKey('url');
    get('/storage/'.$path)->assertNotFound();
});

test('[U1-13] 記録も修正履歴も無く、ファイルの報告だけがある契約は、開始日より前と判定させても、エンジニアを替える訂正が拒否される', function () {
    $contract = fileReportPeriod('2027-02-20', '2027-04-30');
    fileReportTravel('2027-02-20 10:00:00');
    expect(fileReportErrors(fileReportSend($contract, '2027-02')))->toBe([]);
    $rows = fn (): array => array_map(fn (string $table): string => DB::table($table)->orderBy('id')->get()->toJson(), ['contracts', 'work_reports', 'work_report_events', 'work_report_files']);
    [$before, $stored] = [$rows(), fileReportStored()];

    fileReportTravel('2027-02-19 10:00:00');
    expect(fn () => app(CorrectContract::class)->handle(
        $contract->refresh(), OpenedRows::key($contract), $contract->project()->sole(), Engineer::factory()->createOne(), ContractPartyType::AgentEngineer,
        CarbonImmutable::parse('2027-02-20'), CarbonImmutable::parse('2027-04-30'), new ContractTerms(500000, null, null, 30),
    ))->toThrow(ContractRuleViolationException::class, CorrectContract::HAS_WORK_REPORTS)
        ->and($rows())->toBe($before)
        ->and(fileReportStored())->toBe($stored);
});

test('[U1-14] 記録の無いファイルの報告でも、確認済みの月に掛かる途中終了と条件の変更は拒否され、掛からなければ通る', function () {
    [, , $c] = fileReportWorld();
    fileReportSend($c);
    fileReportSend($c, '2027-02');
    $confirm = fn (string $month) => WorkReport::query()->whereBelongsTo($c)->where('target_month', $month)->sole()->forceFill(['status' => WorkReportStatus::Confirmed])->save();
    $end = fn (string $date) => app(EndContractEarly::class)->handle($c->refresh(), OpenedRows::key($c), CarbonImmutable::parse($date));
    $change = fn (string $date) => app(ChangeContractTerms::class)->handle($c->refresh(), OpenedRows::key($c), CarbonImmutable::parse($date), CarbonImmutable::parse('2027-04-30'), new ContractTerms(987654, null, null, 30));

    $confirm('2027-02-01');
    expect(fn () => $change('2027-02-01'))->toThrow(ContractRuleViolationException::class, '2027年2月の稼働報告は確認済み')
        ->and($change('2027-03-01')->start_date->toDateString())->toBe('2027-03-01');

    WorkReport::query()->whereBelongsTo($c)->where('target_month', '2027-02-01')->sole()->forceFill(['status' => WorkReportStatus::Submitted])->save();
    $confirm('2027-01-01');
    expect(fn () => $end('2027-01-30'))->toThrow(ContractRuleViolationException::class, '2027年1月の稼働報告は確認済み')
        ->and($end('2027-01-31')->end_date->toDateString())->toBe('2027-01-31');
});

// 詳細の画面のファイルの項目は、ExecPlan 025 U1 で足した
test('[U1-15] クライアント担当者の一覧と詳細に、合計は出て、稼働記録の合計は出ない。ファイルの名前と取り出しのリンクは詳細に出て、一覧には、名前もファイルがあることも出ない', function () {
    [, $a, $c] = fileReportWorld();
    foreach ([$a, $c] as $contract) {
        fileReportSend($contract, input: ['hours' => '160', 'minutes' => '30', 'file' => WorkReportUploads::upload('名前の目印.pdf', WorkReportUploads::pdf())]);
    }
    actingAs(fileReportClientContact($a));

    $list = fileReportHtml(route('client.dashboard'));
    $pages = [$list];
    foreach (WorkReport::query()->get() as $report) {
        $pages[] = $detail = fileReportHtml(route('client.work-reports.show', $report));
        expect(fileReportTexts($detail, '//a[@href="'.route('client.work-reports.file', $report).'"]'))->toBe(['名前の目印.pdf']);
    }
    expect($pages)->toHaveCount(3);
    foreach ($pages as $html) {
        expect($html)->toContain('160時間30分');
        foreach ([WorkReportFile::DIRECTORY, '11時間30分', '690', '稼働記録の合計'] as $hidden) {
            expect($html)->not->toContain($hidden);
        }
    }
    foreach (['名前の目印', 'ファイル', '.pdf', 'PDF'] as $hidden) {
        expect($list)->not->toContain($hidden);
    }
});

test('[U1-16] ほかのエンジニアは、月を選ぶ画面・入力の画面・提出のどれも 404、エージェント・オーナー・クライアント担当者は 403、未ログインはログイン画面へ送られ、何も増えない', function () {
    [$engineer, $a] = fileReportWorld();
    $agentClient = fileReportContract($engineer, Client::factory()->createOne(), '当事者でない案件', party: ContractPartyType::AgentClient);
    $contact = fileReportClientContact($a);
    /** @param  Closure(TestResponse<Response>): mixed  $assert */
    $assert = function (Contract|int $contract, Closure $assert) use ($a): void {
        $assert(get(route('engineer.contracts.work-report-files.index', $contract)));
        $assert(get(fileReportUrl($contract)));
        $assert(post(fileReportUrl($contract), fileReportInput($a)));
        // 欄の誤りより先に判定する
        $assert(post(fileReportUrl($contract)));
    };

    $assert($agentClient, fn (TestResponse $response) => $response->assertNotFound());
    $assert($agentClient->id + 1000, fn (TestResponse $response) => $response->assertNotFound());
    actingAs(Engineer::factory()->for(User::factory()->engineerRoleOnly())->createOne()->user()->sole());
    $assert($a, fn (TestResponse $response) => $response->assertNotFound());
    actingAs(User::factory()->engineerRoleOnly()->createOne());
    $assert($a, fn (TestResponse $response) => $response->assertNotFound());
    foreach ([User::factory()->agent()->createOne(), User::factory()->owner()->createOne(), $contact] as $user) {
        actingAs($user);
        $assert($a, fn (TestResponse $response) => $response->assertForbidden());
    }
    auth()->logout();
    $assert($a, fn (TestResponse $response) => $response->assertRedirect('/login'));
    expect(fileReportCounts())->toBe([0, 0, 0, 0]);
});

test('[U1-16] 月が年月の形でなければ、見るのも提出するのも 404', function (string $month) {
    [, , $c] = fileReportWorld();
    $url = "/engineer/contracts/{$c->id}/work-report-files/{$month}";

    get($url)->assertNotFound();
    post($url, fileReportInput($c))->assertNotFound();
    post($url)->assertNotFound();
    expect(fileReportCounts())->toBe([0, 0, 0, 0]);
})->with(['2027', '2027-13', '2027-1', '2027-01-01', 'abc', '2027-01%0A']);

test('[U1-16] 月の形の判定は、入力の画面（コントローラーの monthOf）と提出（WorkReportFileRequest）で食い違わない', function (string $month, bool $valid) {
    [, , $c] = fileReportWorld();
    $url = "/engineer/contracts/{$c->id}/work-report-files/{$month}";

    get($url)->assertStatus($valid ? 200 : 404);
    // 欄を送らないので、月の形が正しければ、欄の誤りで入力の画面へ戻る
    post($url)->assertStatus($valid ? 302 : 404);
})->with([
    ['2027-01', true], ['2027-09', true], ['2027-10', true], ['2027-12', true], ['1000-01', true], ['9999-12', true],
    ['2027-00', false], ['2027-13', false], ['2027-20', false], ['2027-1', false], ['2027-001', false], ['0999-01', false], ['0000-01', false],
    ['999-01', false], ['10000-01', false], ['202701', false], ['2027-01-01', false], ['2027-01%0A', false], ['%202027-01', false], ['２０２７-01', false],
]);

test('[U1-17] 提出は、自分のトランザクションだけを始め、エンジニアの行のロック、契約・記録・報告の読み直し、ファイル・報告・履歴の保存の順に行う', function () {
    [$engineer, , $c] = fileReportWorld();
    $input = fileReportInput($c);
    $begun = 0;
    $queries = [];
    Event::listen(TransactionBeginning::class, function () use (&$begun, &$queries): void {
        $begun++;
        // 見るのは、操作のトランザクションの中の問い合わせだけ（本人の契約かの判定は、その前に読む）
        $queries = [];
    });
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = [$query->sql, $query->bindings];
    });

    post(fileReportUrl($c), $input)->assertSessionHas(Notice::SESSION_KEY);

    $sql = array_column($queries, 0);
    expect($begun)->toBe(1)
        ->and($sql)->toHaveCount(7)
        ->and($sql[0] ?? '')->toContain('from `engineers`')->toContain('for update')
        ->and($queries[0][1] ?? null)->toBe([$engineer->id])
        ->and($sql[1] ?? '')->toStartWith('select')->toContain('from `contracts`')
        ->and($sql[2] ?? '')->toStartWith('select')->toContain('from `work_records`')
        ->and($sql[3] ?? '')->toStartWith('select')->toContain('from `work_reports`')
        ->and($sql[4] ?? '')->toStartWith('insert into `work_report_files`')
        ->and($sql[5] ?? '')->toStartWith('insert into `work_reports`')
        ->and($sql[6] ?? '')->toStartWith('insert into `work_report_events`');
});

test('[U1-17] 契約のエンジニアは、渡された値でなく、ロックの中で読み直した値で決める。拒否してもファイルは残らない', function () {
    [, , $c] = fileReportWorld();
    $input = fileReportInput($c);
    DB::listen(function (QueryExecuted $query) use ($c): void {
        // ロックの直後に、別の操作が契約のエンジニアを替えたのと同じ状態を作る
        if (str_contains($query->sql, 'for update')) {
            DB::table('contracts')->where('id', $c->id)->update(['engineer_id' => Engineer::factory()->createOne()->id]);
        }
    });

    post(fileReportUrl($c), $input)->assertSessionHasErrors('work_record');
    expect(fileReportCounts())->toBe([0, 0, 0, 0]);
});

test('差し戻された月を稼働記録の和で出し直すと、報告はファイルを指さなくなり、前の提出の履歴は前のファイルを指したまま', function () {
    [, $a] = fileReportWorld();
    fileReportSend($a, input: ['hours' => '160']);
    WorkReport::query()->sole()->forceFill(['status' => WorkReportStatus::Returned])->save();
    // 差し戻されている間も、前の提出の合計とファイルを出す
    expect(fileReportItems(fileReportHtml(fileReportShowUrl($a))))->toMatchArray(['状態' => '差戻し', '報告の合計' => '160時間0分', '現場指定のファイル' => '報告.pdf']);

    post(route('engineer.contracts.work-reports.store', [$a, '2027-01']), ['opened_records' => fileReportKey($a)])->assertSessionHas(Notice::SESSION_KEY);

    $file = WorkReportFile::query()->sole()->id;
    expect(WorkReport::query()->sole()->only(['total_minutes', 'work_report_file_id']))->toBe(['total_minutes' => 690, 'work_report_file_id' => null])
        ->and(DB::table('work_report_events')->orderBy('id')->pluck('work_report_file_id')->all())->toBe([$file, null])
        ->and(array_slice(array_keys(fileReportItems(fileReportHtml(fileReportShowUrl($a)))), 0, 5))->toBe(['案件', 'クライアント', '状態', '月の合計', '提出日時']);
});

/** 誤りで戻った入力の画面が、ファイルの欄の説明に出す文 */
const FILE_REPORT_RESELECT = '選んだファイルは残っていません。もう一度選んでください。';

/**
 * 入力の画面へ戻り、合計（40時間0分）は欄に残り、ファイルを選び直すことが出て、報告も保存されたファイルも無い
 *
 * @param  list<string>  $errors
 */
function assertFileReportReturned(string $html, array $errors): void
{
    expect(fileReportErrors($html))->toBe($errors)
        ->and(fileReportTexts($html, '//input[@name="hours"]/@value'))->toBe(['40'])
        ->and(fileReportTexts($html, '//input[@name="minutes"]/@value'))->toBe(['0'])
        ->and(fileReportTexts($html, '//*[@id="hint-file"]')[0] ?? '')->toContain(FILE_REPORT_RESELECT)
        ->and(fileReportTexts($html, '//*[@role="'.Notice::ROLE.'"]'))->toBe([])
        ->and(fileReportCountsWithoutDisk())->toBe([0, 0, 0]);
}

test('[U2-1] 紛らわしいファイルは、PDF と申告しても拒否され、受け付ける種類・パスワード・直し方を伝える', function (string $name, string $content) {
    [, , $c] = fileReportWorld();

    assertFileReportReturned(fileReportSend($c, input: ['file' => WorkReportUploads::upload($name, $content, 'application/pdf')]), [WorkReportFileRequest::UNSUPPORTED]);
    expect(fileReportStored())->toBe([])
        ->and(WorkReportFileRequest::UNSUPPORTED)->toContain('PDF（.pdf）と Excel（.xlsx）だけ')->toContain('パスワードは外して')->toContain('Excel で開いて保存し直すか、PDF に');
})->with([
    'Word を .xlsx に変えた' => ['報告.xlsx', WorkReportUploads::docx()],
    'ただの zip を .xlsx に変えた' => ['報告.xlsx', WorkReportUploads::zip(['a.txt' => '報告'])],
    'パスワード付きの Excel の形（OLE）を .xlsx に変えた' => ['報告.xlsx', WorkReportUploads::ole()],
    '.xls' => ['報告.xls', WorkReportUploads::ole()],
    '中身が .xlsx の .xls' => ['報告.xls', WorkReportUploads::xlsx()],
    '.xlsm' => ['報告.xlsm', WorkReportUploads::xlsx()],
    '.csv' => ['報告.csv', "日付,時間\n2027-01-28,8\n"],
    '拡張子の無い PDF' => ['報告', WorkReportUploads::pdf()],
    '.pdf の後に別の拡張子' => ['報告.pdf.exe', WorkReportUploads::pdf()],
    '空の .pdf' => ['報告.pdf', ''],
    '空の .xlsx' => ['報告.xlsx', ''],
]);

test('[U2-1] 紛らわしいファイルの中身は、狙った種類と判定されている', function (string $content, string $mimeType) {
    expect(WorkReportUploads::upload('x', $content)->getMimeType())->toBe($mimeType);
})->with([
    'Word' => [WorkReportUploads::docx(), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
    'zip' => [WorkReportUploads::zip(['a.txt' => '報告']), 'application/zip'],
    'OLE' => [WorkReportUploads::ole(), 'application/x-ole-storage'],
]);

test('[U2-2] 5242880 バイトちょうどの PDF を受け付ける', function () {
    [, , $c] = fileReportWorld();

    expect(fileReportErrors(fileReportSend($c, input: ['file' => WorkReportUploads::upload('報告.pdf', WorkReportUploads::pdf(5242880))])))->toBe([])
        ->and(WorkReportFile::query()->sole()->size)->toBe(5242880)
        ->and(fileReportCounts())->toBe([1, 1, 1, 1]);
});

test('[U2-2] 2つ以上のファイルを送ると拒否する', function (string $field) {
    [, , $c] = fileReportWorld();

    assertFileReportReturned(fileReportSend($c, input: [$field => [WorkReportUploads::upload('1.pdf', WorkReportUploads::pdf()), WorkReportUploads::upload('2.pdf', WorkReportUploads::pdf())]]), ['1つ 5MB までのファイルを1つ選んでください。']);
    expect(fileReportStored())->toBe([]);
})->with([
    '同じ欄に2つ' => ['file'],
    'ほかの名前の欄にも' => ['other'],
]);

test('[U2-2] 何も選ばれていない別のファイルの欄は、ファイルに数えない', function (bool $asNull) {
    [, , $c] = fileReportWorld();
    $input = fileReportInput($c);
    $file = $input['file'];
    unset($input['file']);
    // ブラウザが送る空の欄は、Laravel が要求を作るときに取り除く。取り除かれずに null で残っても、数えない
    if ($asNull) {
        Event::listen(RouteMatched::class, fn (RouteMatched $event) => $event->request->files->set('other', ['x' => null]));
    }
    $empty = ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0];

    call('POST', fileReportUrl($c), $input, [], ['file' => $file, 'other' => $empty])->assertSessionHasNoErrors();
    expect(fileReportCounts())->toBe([1, 1, 1, 1]);
})->with(['ブラウザが送る形' => [false], 'null で残った形' => [true]]);

test('[U2-2] サーバーの側の理由で PHP が受け取れなかったファイルは、大きさでなく保存できなかったことを伝え、理由の番号だけをログに残す', function (int $error, bool $server) {
    [, , $c] = fileReportWorld();
    $logs = [];
    Log::listen(function (MessageLogged $log) use (&$logs): void {
        $logs[] = $log->context;
    });

    assertFileReportReturned(fileReportSend($c, input: ['file' => new UploadedFile('', '報告.pdf', null, $error, true)]), [
        $server ? WorkReportFileNotStoredException::MESSAGE : '現場指定のファイルを受け取れませんでした。1つ 5MB までのファイルを1つ選んでください。',
    ]);
    expect($logs)->toBe($server ? [['upload_error' => $error]] : []);
})->with([
    '一時ディレクトリが無い' => [UPLOAD_ERR_NO_TMP_DIR, true],
    '書けない' => [UPLOAD_ERR_CANT_WRITE, true],
    '拡張機能が止めた' => [UPLOAD_ERR_EXTENSION, true],
    '大きすぎる' => [UPLOAD_ERR_INI_SIZE, false],
    '途中で切れた' => [UPLOAD_ERR_PARTIAL, false],
]);

test('[U2-2] 実際に送れる上限は、5MB・upload_max_filesize・post_max_size からほかの項目の分を引いた値のうち、いちばん小さいもの', function (string $upload, string $post, int $kilobytes, string $label) {
    $limit = new WorkReportFileLimit($upload, $post);

    expect([$limit->kilobytes, $limit->label()])->toBe([$kilobytes, $label]);
})->with([
    'PHP の既定' => ['2M', '8M', 2048, '2MB'],
    'どちらも大きい' => ['100M', '100M', 5120, '5MB'],
    'post_max_size が無制限' => ['10M', '0', 5120, '5MB'],
    'どちらも無制限' => ['0', '0', 5120, '5MB'],
    'post_max_size が 5MB' => ['10M', '5M', 5104, '4.9MB'],
    'post_max_size が upload_max_filesize と同じ' => ['2M', '2M', 2032, '1.9MB'],
    'バイトの数' => ['1572864', '8M', 1536, '1.5MB'],
    '1MB に満たない' => ['512K', '1G', 512, '512KB'],
    '本文の分も無い' => ['2M', '8K', 0, '0KB'],
]);

test('[U2-2] 渡さなければ、動いている PHP の設定で決める', function () {
    expect(new WorkReportFileLimit)->toEqual(new WorkReportFileLimit((string) ini_get('upload_max_filesize'), (string) ini_get('post_max_size')));
});

test('[U2-2] PHP の上限が Tulpa より小さければ、入力の画面・検査・誤りの文・413 の画面が、同じその上限を使う', function () {
    [, , $c] = fileReportWorld();
    app()->instance(WorkReportFileLimit::class, new WorkReportFileLimit('2M', '8M'));

    expect(fileReportTexts(fileReportHtml(fileReportUrl($c)), '//*[@id="hint-file"]'))->toBe(['PDF（.pdf）か Excel（.xlsx）を1つ。2MB まで。']);
    // PHP が受け取らなかった印（中身は無い）と、PHP の設定と違って届いてしまった、上限を超えるファイル
    $html = fileReportSend($c, input: ['file' => new UploadedFile('', '報告.pdf', null, UPLOAD_ERR_INI_SIZE, true)]);
    assertFileReportReturned($html, ['現場指定のファイルを受け取れませんでした。1つ 2MB までのファイルを1つ選んでください。']);
    $html = fileReportSend($c, input: ['file' => WorkReportUploads::upload('報告.pdf', WorkReportUploads::pdf(2097153))]);
    assertFileReportReturned($html, ['現場指定のファイルが大きすぎます。1つ 2MB までのファイルを1つ選んでください。']);
    expect(fileReportStored())->toBe([]);
    withServerVariables(['CONTENT_LENGTH' => (string) PHP_INT_MAX])->post(fileReportUrl($c))->assertStatus(413)->assertSee('1つ 2MB までの');
    withServerVariables([]);

    expect(fileReportErrors(fileReportSend($c, input: ['file' => WorkReportUploads::upload('報告.pdf', WorkReportUploads::pdf(2097152))])))->toBe([]);
});

test('[U2-2] post_max_size が 5MB のとき、受け付ける上限のファイルに、画面のほかの項目と長い名前を足した本文が、5MB に収まる', function () {
    [, , $c] = fileReportWorld();
    $limit = new WorkReportFileLimit('10M', '5M');
    app()->instance(WorkReportFileLimit::class, $limit);
    $html = fileReportHtml(fileReportUrl($c));
    expect(fileReportTexts($html, '//*[@id="hint-file"]'))->toBe(['PDF（.pdf）か Excel（.xlsx）を1つ。4.9MB まで。'])
        ->and($limit->kilobytes)->toBeGreaterThanOrEqual((int) ceil(4.9 * 1024));

    // ブラウザが送る本文を組む。区切りは RFC 2046 の最長（70文字）、名前は255文字の日本語
    $boundary = str_repeat('b', 70);
    $names = fileReportTexts($html, '//form//input/@name');
    expect($names)->toBe(['_token', 'opened_records', 'file', 'hours', 'minutes']);
    $body = '';
    foreach ($names as $name) {
        $value = $name === 'file' ? str_repeat('x', $limit->kilobytes * 1024) : (fileReportTexts($html, '//input[@name="'.$name.'"]/@value')[0] ?? '');
        $file = $name === 'file' ? '; filename="'.str_repeat('長', 250).".xlsx\"\r\nContent-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" : '';
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"{$file}\r\n\r\n".($value === '' ? '1000' : $value)."\r\n";
    }
    expect(strlen($body."--{$boundary}--\r\n"))->toBeLessThanOrEqual(5 * 1024 * 1024);
});

test('[U2-3] post_max_size を超える長さを申告した送信は、413 で、大きさのこと・戻り方・合計も入れ直すことを伝える画面になり、何も増えない', function () {
    config(['app.debug' => false]);
    [, , $c] = fileReportWorld();

    $response = withServerVariables(['CONTENT_LENGTH' => (string) PHP_INT_MAX])->post(fileReportUrl($c), fileReportInput($c));

    $response->assertStatus(413);
    $html = (string) $response->getContent();
    PageHeading::assertOne($html, '送った内容が大きすぎます');
    expect(fileReportTexts($html, '//p'))->toBe([
        'ファイルが大きすぎて、受け取れませんでした。何も保存していません。',
        '最初の画面から、もう一度開いてください。1つ 5MB までのファイルを選び直し、稼働報告の合計など、ほかの欄も入れ直してください。',
        '最初の画面へ戻る',
    ])->and($html)->not->toContain('POST data')
        ->and(fileReportCounts())->toBe([0, 0, 0, 0]);
});

test('[U2-4] ファイルが正しくても、合計の誤りと規則の誤りで戻った画面は、ファイルを選び直すことを伝える。最初に開いた画面では伝えない', function () {
    [, , $c] = fileReportWorld();
    $hint = fn (string $html): string => fileReportTexts($html, '//*[@id="hint-file"]')[0] ?? '';

    expect($hint(fileReportHtml(fileReportUrl($c))))->not->toContain(FILE_REPORT_RESELECT)
        ->and($hint(fileReportSend($c, input: ['minutes' => '60'])))->toContain(FILE_REPORT_RESELECT)
        ->and($hint(fileReportSend($c, input: ['opened_records' => 'x'])))->toContain(FILE_REPORT_RESELECT);
});

test('[U2-5] ファイルを保存できなければ、入力の画面へ戻って伝え、報告もファイルの行も書きかけのファイルも残らず、ログには場所と大きさだけを残す', function (bool $written, ?int $size, bool $deletes) {
    [, , $c] = fileReportWorld();
    $input = fileReportInput($c);
    // 本物の置き場所に、書きかけを置く
    $real = Storage::disk(WorkReportFile::DISK);
    $disk = Mockery::mock(FilesystemAdapter::class);
    $paths = [];
    $disk->shouldReceive('putFileAs')->once()->andReturnUsing(function (string $directory, UploadedFile $file, string $name) use ($real, $written, &$paths): string|false {
        $real->put($paths[] = $directory.'/'.$name, '%PDF');

        return $written ? $directory.'/'.$name : false;
    });
    $disk->shouldReceive('size')->andReturnUsing(fn (string $path): int => $size ?? throw UnableToRetrieveMetadata::fileSize($path));
    $disk->shouldReceive('delete')->once()->andReturnUsing(fn (string $path): bool => $deletes && $real->delete($path));
    Storage::set(WorkReportFile::DISK, $disk);
    $logs = [];
    Log::listen(function (MessageLogged $log) use (&$logs): void {
        $logs[] = [$log->message, $log->context];
    });

    $html = (string) followingRedirects()->post(fileReportUrl($c), $input)->assertOk()->getContent();

    assertFileReportReturned($html, [(new WorkReportFileNotStoredException)->getMessage()]);
    $path = $paths[0] ?? '';
    expect($real->allFiles())->toBe($deletes ? [] : [$path])
        ->and($logs)->toBe([
            ['現場指定のファイルを保存できなかった', ['path' => $path, 'size' => strlen(WorkReportUploads::pdf()), 'stored_size' => $written ? $size : null]],
            ...($deletes ? [] : [['提出できなかった稼働報告のファイルを消せなかった', ['path' => $path]]]),
        ]);
})->with([
    'false が返る' => [false, 4, true],
    'false が返り、書きかけも消せない' => [false, 4, false],
    '保存された大きさが小さい' => [true, 4, true],
    '保存された大きさが0' => [true, 0, true],
    '保存された大きさを読めない' => [true, null, true],
]);

test('[U2-5] ファイルを保存できなかったことを記録できなくても、書きかけのファイルは消え、報告もファイルの行も残らない', function () {
    [, , $c] = fileReportWorld();
    $input = fileReportInput($c);
    $real = WorkReportUploads::cutOffDisk();
    Log::listen(fn () => throw new RuntimeException('ログに書けない'));
    withoutExceptionHandling();

    expect(fn () => post(fileReportUrl($c), $input))->toThrow(RuntimeException::class, 'ログに書けない');
    expect($real->allFiles())->toBe([])
        ->and(fileReportCountsWithoutDisk())->toBe([0, 0, 0]);
});

test('[U2-5] 置き場所のディレクトリを作れないときも、入力の画面へ戻って伝える', function () {
    [, , $c] = fileReportWorld();
    // 同じ名前のファイルがあると、ディレクトリを作れない（権限で止める形は、root で動く環境では効かない）
    Storage::disk(WorkReportFile::DISK)->put(WorkReportFile::DIRECTORY, 'x');

    assertFileReportReturned(fileReportSend($c), [(new WorkReportFileNotStoredException)->getMessage()]);
    expect(fileReportStored())->toBe([WorkReportFile::DIRECTORY]);
});

test('[U2-5] 置き場所のルートを作れず、ディスクを用意できないときも、入力の画面へ戻って伝え、合計が残り、ログには場所と大きさだけを残す', function () {
    [, , $c] = fileReportWorld();
    WorkReportUploads::breakDisk();
    $logs = [];
    Log::listen(function (MessageLogged $log) use (&$logs): void {
        $logs[] = [$log->message, array_keys($log->context), $log->context['path'] ?? null];
    });

    $html = fileReportSend($c, input: ['hours' => '152', 'minutes' => '30']);

    expect(fileReportErrors($html))->toBe([WorkReportFileNotStoredException::MESSAGE])
        ->and(fileReportTexts($html, '//input[@name="hours" or @name="minutes"]/@value'))->toBe(['152', '30'])
        ->and(fileReportCountsWithoutDisk())->toBe([0, 0, 0])
        ->and($logs)->toBe([
            ['現場指定のファイルを保存できなかった', ['path', 'size', 'stored_size'], $path = $logs[0][2] ?? ''],
            ['提出できなかった稼働報告のファイルを消せなかった', ['path'], $path],
        ])
        ->and($path)->toStartWith(WorkReportFile::DIRECTORY.'/');
});

test('[U2-5] 行を書き終えた後の確定で失敗したら、確定していることがあるのでファイルを消さず、元の失敗を隠さずに、場所だけをログに残す', function () {
    [, , $c] = fileReportWorld();
    // テストのトランザクションの中では COMMIT が走らないので、確定の直後に呼ばれる処理で失敗させる（操作から見れば、同じ所で例外が出る）
    WorkReportFile::created(fn () => DB::afterCommit(fn () => throw new RuntimeException('確定できない')));
    $logs = [];
    Log::listen(function (MessageLogged $log) use (&$logs): void {
        $logs[] = $log->context;
    });
    withoutExceptionHandling();

    expect(fn () => post(fileReportUrl($c), fileReportInput($c)))->toThrow(RuntimeException::class, '確定できない')
        ->and(fileReportStored())->toHaveCount(1)
        ->and($logs)->toBe([['path' => fileReportStored()[0] ?? '']]);
});

/**
 * 報告・履歴・ファイルの行の数（ディスクを差し替えたテスト用）
 *
 * @return array{int, int, int}
 */
function fileReportCountsWithoutDisk(): array
{
    return [DB::table('work_reports')->count(), DB::table('work_report_events')->count(), DB::table('work_report_files')->count()];
}

test('[U2-5] 保存した後に履歴を書けなければ、報告は残らず、保存したファイルも消える。消せなければ、元の失敗を隠さずに場所をログに残す', function (bool $deletes, bool $throws = false) {
    [, , $c] = fileReportWorld();
    $input = fileReportInput($c);
    if (! $deletes) {
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('putFileAs')->once()->andReturn('x');
        $disk->shouldReceive('size')->once()->andReturn(strlen(WorkReportUploads::pdf()));
        $disk->shouldReceive('delete')->once()->with(Mockery::on(function (string $path) use (&$deleted): bool {
            $deleted = $path;

            return true;
        }))->andReturnUsing(fn (): bool => $throws ? throw UnableToCreateDirectory::atLocation('x') : false);
        Storage::set(WorkReportFile::DISK, $disk);
        Log::shouldReceive('error')->once()->with(Mockery::type('string'), Mockery::on(function (array $context) use (&$deleted): bool {
            return $context === ['path' => $deleted];
        }));
    }
    DB::beforeExecuting(function (string $sql): void {
        if (str_starts_with($sql, 'insert into `work_report_events`')) {
            throw new RuntimeException('履歴を書けない');
        }
    });
    withoutExceptionHandling();

    expect(fn () => post(fileReportUrl($c), $input))->toThrow(RuntimeException::class, '履歴を書けない')
        ->and(fileReportCountsWithoutDisk())->toBe([0, 0, 0]);
    if ($deletes) {
        expect(fileReportStored())->toBe([]);
    }
})->with(['消せる' => [true], '消せない' => [false], '消すときに例外が出る' => [false, true]]);

test('長すぎる名前と、制御文字・改行・文字の向きを変える記号・壊れた文字を含む名前でも提出でき、拡張子は残る', function (string $name, string $shown) {
    [, , $c] = fileReportWorld();

    expect(fileReportErrors(fileReportSend($c, input: ['file' => WorkReportUploads::upload($name, WorkReportUploads::pdf())])))->toBe([])
        ->and(WorkReportFile::query()->sole()->name)->toBe($shown);
})->with([
    '300文字' => [str_repeat('長', 296).'.pdf', str_repeat('長', 251).'.pdf'],
    '制御文字など' => ["1月\n報\u{202E}告\u{0007}.pdf\u{200F}", '1月報告.pdf'],
    '壊れた文字' => ["報告\xFF.pdf", '報告?.pdf'],
]);

test('画面は、記録と月が増えても問い合わせの数が変わらず、全列で読まない', function (string $route) {
    [$engineer, $a] = fileReportWorld();
    $counts = [];
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    foreach ([['2027-02-01'], ['2027-02-02', '2027-02-03', '2027-02-04']] as $dates) {
        foreach ($dates as $date) {
            fileReportRecord($a, $date);
        }
        WorkReport::factory()->for($a)->createOne(['target_month' => count($dates) === 1 ? '2027-03-01' : '2027-01-01']);
        // 前の要求で読んだ関連を持ち越さないよう、ユーザーを読み直す
        actingAs($engineer->user()->sole());
        $count = 0;
        NarrowSelect::assertNarrow(
            fn () => get($route === '入力' ? fileReportUrl($a, '2027-02') : route('engineer.contracts.work-report-files.index', $a))->assertOk(),
            ['contracts', 'projects', 'clients', 'work_reports', ...($route === '入力' ? ['work_records'] : [])],
        );
        $counts[] = $count;
    }
    expect($counts[1])->toBe($counts[0]);
})->with(['入力', '月を選ぶ']);

test('提出に使ったファイルの行は、報告か履歴が指している間は消せず、列は一括代入できない', function () {
    [, , $c] = fileReportWorld();
    fileReportSend($c);
    $file = WorkReportFile::query()->sole();

    expect(fn () => DB::table('work_report_files')->delete())->toThrow(QueryException::class, 'work_report_file_id');
    DB::table('work_reports')->update(['work_report_file_id' => null]);
    expect(fn () => DB::table('work_report_files')->delete())->toThrow(QueryException::class, 'work_report_events');
    foreach (array_keys($file->getAttributes()) as $column) {
        expect(fn () => $file->fill([$column => 'x']))->toThrow(MassAssignmentException::class);
    }
});
