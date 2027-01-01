<?php

use App\Actions\ConfirmWorkReport;
use App\Actions\ReturnWorkReport;
use App\Actions\WorkReportRules;
use App\Enums\ContractPartyType;
use App\Enums\UserRole;
use App\Enums\WorkReportEventType;
use App\Enums\WorkReportStatus;
use App\Exceptions\WorkRecordRuleViolationException;
use App\Exceptions\WorkReportOutOfPeriodException;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use App\Models\WorkReportEvent;
use App\Policies\WorkReportPolicy;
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

use function Pest\Laravel\actingAs;
use function Pest\Laravel\followingRedirects;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;
use function Pest\Laravel\travelTo;

// クライアント担当者の稼働報告の一覧・詳細・確認・差戻し（ExecPlan 017 U1。work-record-and-report-design.md「5.3」「5.5」「6.2」、
// access-control-and-roles.md「4」の補足、open-questions.md「2.3」「7.18」）。
// テストの名前の先頭の [U1-n] は、ExecPlan の受け入れ条件の [U1] の n 行目。[U1-5] は、どの画面を開くときも
// clientReportAssertHidden が確かめる。[U1-9] の適用と取り消しは MigrationRollbackTest、
// 履歴の種類の列の制約は EnumCheckGateTest と EnumCheckConstraintTest も見る。
// 「今」は2027年2月10日（水）10時0分（日本時間）。会社 X の案件に、エンジニア E の agent_engineer の契約 A（1月1日〜4月30日）があり、
// 1月の報告（合計 11時間0分）は提出済み。担当者 P と Q は会社 X、R は会社 Y

uses(RefreshDatabase::class);

/** 画面のどこにも出してはいけない目印の値（契約の条件・社内用メモ・単価レンジ・ほかの担当者の氏名）と、項目の名前 */
const CLIENT_REPORT_HIDDEN = [
    '7,654,321', '7654321', '143', '187', '47日', '6,111,111', '6111111', '6,222,222', '6222222', '社内用メモの目印', '担当者Pの氏名', '担当者Qの氏名',
    '単価', '精算幅', '支払いサイト', '社内用メモ',
    '1月29日', '1月31日', '2027-01-29', '2027-01-31', '9:07', '09:07', '18:07', '10:11', '12:11', '作業開始', '作業終了', '9時間0分', '2時間0分',
];

beforeEach(fn () => travelTo(CarbonImmutable::parse('2027-02-10 10:00:00', 'Asia/Tokyo')));

/**
 * 会社の担当者のユーザー（氏名は「担当者◯の氏名」）
 */
function clientReportContact(Client $client, string $name): User
{
    $user = User::factory()->clientContact()->createOne(['name' => "担当者{$name}の氏名"]);
    ClientContact::factory()->for($client)->for($user)->createOne(['name' => "担当者{$name}の氏名"]);

    return $user;
}

/**
 * E の契約 A の1月の報告（提出済み。1月29日に9時間と1月31日に2時間）。会社・契約は報告から辿る
 */
function clientReport(string $title = '案件A'): WorkReport
{
    $project = Project::factory()
        ->for(Client::factory()->state(['name' => '会社X', 'notes' => '社内用メモの目印']))
        ->createOne(['title' => $title, 'rate_min' => 6111111, 'rate_max' => 6222222]);
    $contract = Contract::factory()->for($project)
        ->for(Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['name' => 'エンジニアEの氏名'])))
        ->createOne([
            'contract_party_type' => ContractPartyType::AgentEngineer, 'start_date' => '2027-01-01', 'end_date' => '2027-04-30',
            'rate' => 7654321, 'settlement_min' => 143, 'settlement_max' => 187, 'payment_terms_days' => 47,
        ]);
    WorkRecord::factory()->for($contract)->createOne(['work_date' => '2027-01-29', 'start_time' => '09:07:00', 'end_time' => '18:07:00']);
    WorkRecord::factory()->for($contract)->createOne(['work_date' => '2027-01-31', 'start_time' => '10:11:00', 'end_time' => '12:11:00']);
    $report = WorkReport::factory()->for($contract)->createOne(['total_minutes' => 660, 'submitted_at' => '2027-02-01 09:30:00']);
    clientReportEvent($report, WorkReportEventType::Submitted, clientReportEngineer($report)->user()->sole());

    return $report;
}

function clientReportCompany(WorkReport $report): Client
{
    return $report->contract()->sole()->project()->sole()->client()->sole();
}

function clientReportEngineer(WorkReport $report): Engineer
{
    return $report->contract()->sole()->engineer()->sole();
}

/**
 * 操作を通さずに履歴を置く
 */
function clientReportEvent(WorkReport $report, WorkReportEventType $type, User $actor, ?string $comment = null): void
{
    WorkReportEvent::factory()->for($report)->createOne(['type' => $type, 'acted_by_user_id' => $actor->id, 'total_minutes' => 660, 'comment' => $comment]);
}

function clientReportUrl(WorkReport|int $report, string $action = 'show'): string
{
    return route("client.work-reports.{$action}", $report);
}

/**
 * 本文の枠の中で、XPath に当たる要素の文字（空白の並びは1つにまとめる）
 *
 * @return list<string>
 */
function clientReportTexts(string $html, string $xpath): array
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
 * 画面を開いた HTML。どの画面でも、出してはいけない値が出ないことを一緒に確かめる
 */
function clientReportHtml(string $url): string
{
    return clientReportAssertHidden((string) get($url)->assertOk()->getContent());
}

function clientReportAssertHidden(string $html): string
{
    // 属性の値（id・CSRF のトークン）や部品のファイル名と偶然に一致しうる短い数字だけは、画面の文字と入力欄の値を見る。
    // ログインしている本人の氏名も、画面の枠（ヘッダー）に出るので、本文の枠の中に無いことを見る。
    // ほかは、属性・コメント・<head> も含む HTML 全体に無いことを見る
    $ownName = auth()->user()?->name;
    $text = implode(' ', [...clientReportTexts($html, ''), ...clientReportTexts($html, '//textarea')]);
    foreach (CLIENT_REPORT_HIDDEN as $value) {
        expect($value === $ownName || preg_match('/\A\d{1,3}\z/', $value) === 1 ? $text : $html)->not->toContain($value);
    }

    return $html;
}

function clientReportItem(string $html, string $term): ?string
{
    return clientReportTexts($html, "//dt[.=\"{$term}\"]/following-sibling::dd[1]")[0] ?? null;
}

/**
 * 一覧の、見出しのまとまりの行（空なら []）
 *
 * @return list<string>
 */
function clientReportCells(string $html, string $heading): array
{
    return clientReportTexts($html, "//section[h2=\"{$heading}\"]//tbody//td");
}

/**
 * 画面に出ている、画面を開いた時点の報告（フォームが無ければ空文字）
 */
function clientReportOpenedKey(string $html): string
{
    return clientReportTexts($html, '//form//input[@name="opened_report"]/@value')[0] ?? '';
}

/**
 * @param  array<string, mixed>  $input
 */
function clientReportSend(WorkReport $report, string $action, array $input): string
{
    return clientReportAssertHidden((string) followingRedirects()->from(clientReportUrl($report))->post(clientReportUrl($report, $action), $input)->assertOk()->getContent());
}

/**
 * @return list<string>
 */
function clientReportErrors(string $html): array
{
    return clientReportTexts($html, '//*[@role="alert"]');
}

/**
 * 報告の今の状態と、履歴（種類・行った人・合計・コメント・日時。id の順）
 *
 * @return array{string, list<list<mixed>>}
 */
function clientReportState(WorkReport $report): array
{
    return [
        $report->refresh()->status->value,
        array_values(DB::table('work_report_events')->where('work_report_id', $report->id)->orderBy('id')
            ->get(['type', 'acted_by_user_id', 'total_minutes', 'comment', 'occurred_at'])
            ->map(fn (object $row): array => array_values((array) $row))->all()),
    ];
}

test('[U1-1] ログインすると入口に確認待ちの報告が出て、詳細で確認すると確認済みになり、履歴が残り、エンジニアはその月の記録を足すことも直すこともできない', function () {
    $report = clientReport('案件 <b>A</b>');
    $p = clientReportContact(clientReportCompany($report), 'P');
    $submitted = clientReportState($report)[1];

    post('/login', ['email' => $p->email, 'password' => 'password'])->assertRedirect(route('home'));
    get('/')->assertRedirect('/client');
    $list = clientReportHtml('/client');
    PageHeading::assertOne($list, '稼働報告');
    expect($list)->toContain('<title>稼働報告</title>')
        ->and($list)->not->toContain('<b>')
        ->and(clientReportTexts($list, '//h2'))->toBe(['確認待ち', '差戻し・確認済み'])
        ->and(clientReportCells($list, '確認待ち'))->toBe(['2027年1月', '案件 <b>A</b>', 'エンジニアEの氏名', '確認待ち', '11時間0分', '2027年2月1日（月） 9:30'])
        ->and(clientReportCells($list, '差戻し・確認済み'))->toBe([])
        ->and(clientReportTexts($list, '//tbody//a/@href'))->toBe([clientReportUrl($report)]);

    $html = clientReportHtml(clientReportUrl($report));
    PageHeading::assertOne($html, '2027年1月の稼働報告');
    expect(clientReportItem($html, '案件'))->toBe('案件 <b>A</b>')
        ->and(clientReportItem($html, 'エンジニア'))->toBe('エンジニアEの氏名')
        ->and(clientReportItem($html, '対象月'))->toBe('2027年1月')
        ->and(clientReportItem($html, '状態'))->toBe('確認待ち')
        ->and(clientReportItem($html, '月の合計'))->toBe('11時間0分')
        ->and(clientReportItem($html, '提出日時'))->toBe('2027年2月1日（月） 9:30')
        ->and(clientReportTexts($html, '//button'))->toBe(['確認する', '差し戻す']);

    $confirmed = clientReportSend($report, 'confirm', ['opened_report' => clientReportOpenedKey($html)]);
    expect(clientReportTexts($confirmed, '//*[@role="'.Notice::ROLE.'"]'))->toBe(['2027年1月の稼働報告を確認しました'])
        ->and(clientReportErrors($confirmed))->toBe([])
        ->and(clientReportItem($confirmed, '状態'))->toBe('確認済み')
        ->and(clientReportTexts($confirmed, '//button'))->toBe([])
        ->and(clientReportState($report))->toBe(['confirmed', [...$submitted, ['confirmed', $p->id, 660, null, '2027-02-10 10:00:00']]])
        ->and($report->total_minutes)->toBe(660)
        ->and($report->submitted_at->format('Y-m-d H:i:s'))->toBe('2027-02-01 09:30:00');
    $list = clientReportHtml('/client');
    expect(clientReportCells($list, '確認待ち'))->toBe([])
        ->and(clientReportCells($list, '差戻し・確認済み')[3] ?? null)->toBe('確認済み');

    actingAs(clientReportEngineer($report)->user()->sole());
    $records = DB::table('work_records')->orderBy('id')->get()->all();
    $values = ['contract_id' => (string) $report->contract_id, 'work_date' => '2027-01-30', 'start_time' => '09:00', 'end_time' => '10:00'];
    $fixed = ['work_record' => 'この契約の2027年1月の稼働報告は確認済みなので、差し戻されるまで、この月の記録は足すことも変えることもできません。'];
    post(route('engineer.work-records.store'), $values)->assertSessionHasErrors($fixed);
    $record = WorkRecord::query()->firstOrFail();
    put(route('engineer.work-records.update', $record), [...$values, 'reason' => '入力の誤り', 'opened_values' => 'x'])->assertSessionHasErrors($fixed);
    expect(DB::table('work_records')->orderBy('id')->get()->all())->toEqual($records);
});

test('[U1-1] 一覧は、確認待ちを提出の古い順に先に出し、差戻しと確認済みを対象月の新しい順に分けて出す', function () {
    $report = clientReport();
    $make = fn (string $month, string $submittedAt, WorkReportStatus $status) => WorkReport::factory()
        ->createOne(['contract_id' => $report->contract_id, 'target_month' => $month, 'submitted_at' => $submittedAt, 'status' => $status]);
    $make('2027-02-01', '2027-01-30 09:00:00', WorkReportStatus::Submitted);
    $make('2026-11-01', '2027-02-03 09:00:00', WorkReportStatus::Confirmed);
    $make('2026-12-01', '2027-02-02 09:00:00', WorkReportStatus::Returned);
    actingAs(clientReportContact(clientReportCompany($report), 'P'));

    $list = clientReportHtml('/client');
    $months = fn (string $heading): array => clientReportTexts($list, "//section[h2=\"{$heading}\"]//tbody//a");
    expect($months('確認待ち'))->toBe(['2027年2月', '2027年1月'])
        ->and($months('差戻し・確認済み'))->toBe(['2026年12月', '2026年11月'])
        ->and(clientReportCells($list, '差戻し・確認済み')[3] ?? null)->toBe('差戻し');
});

test('[U1-2] コメントを入れて差し戻すと差戻しになり、履歴が残る。同じ会社のどの担当者でもできる', function (string $name) {
    $report = clientReport();
    $company = clientReportCompany($report);
    $users = ['P' => clientReportContact($company, 'P'), 'Q' => clientReportContact($company, 'Q')];
    $submitted = clientReportState($report)[1];
    actingAs($users[$name]);

    $html = clientReportHtml(clientReportUrl($report));
    $returned = clientReportSend($report, 'return', ['opened_report' => clientReportOpenedKey($html), 'comment' => "　合計を <b>確かめて</b> ください\n2行目 "]);

    expect(clientReportTexts($returned, '//*[@role="'.Notice::ROLE.'"]'))->toBe(['2027年1月の稼働報告を差し戻しました'])
        ->and($returned)->not->toContain('<b>')
        ->and(clientReportItem($returned, '状態'))->toBe('差戻し')
        ->and(clientReportItem($returned, '2027年2月10日（水） 10:00'))->toBe('合計を <b>確かめて</b> ください 2行目')
        ->and(clientReportTexts($returned, '//button'))->toBe([])
        ->and(clientReportState($report))->toBe(['returned', [...$submitted, ['returned', $users[$name]->id, 660, "合計を <b>確かめて</b> ください\n2行目", '2027-02-10 10:00:00']]]);
})->with(['P', 'Q']);

test('[U1-2] 同じ会社のもう1人の担当者も、報告を見て確認できる', function () {
    $report = clientReport();
    clientReportContact(clientReportCompany($report), 'P');
    $q = clientReportContact(clientReportCompany($report), 'Q');
    actingAs($q);

    clientReportSend($report, 'confirm', ['opened_report' => clientReportOpenedKey(clientReportHtml(clientReportUrl($report)))]);
    expect(clientReportState($report)[1][1] ?? null)->toBe(['confirmed', $q->id, 660, null, '2027-02-10 10:00:00']);
});

test('[U1-2] コメントが空・空白だけ・無い・配列・長すぎるなら拒否され、状態も履歴も変わらない', function (array $input, string $error) {
    /** @var array<string, mixed> $input */
    $report = clientReport();
    actingAs(clientReportContact(clientReportCompany($report), 'P'));
    $before = clientReportState($report);

    $openedKey = clientReportOpenedKey(clientReportHtml(clientReportUrl($report)));
    $html = clientReportSend($report, 'return', ['opened_report' => $openedKey, ...$input]);
    expect(clientReportErrors($html))->toBe([$error])
        ->and(clientReportState($report))->toBe($before);
})->with([
    '空' => [['comment' => ''], ReturnWorkReport::COMMENT_REQUIRED],
    '空白だけ' => [['comment' => " \n\t　"], ReturnWorkReport::COMMENT_REQUIRED],
    '無い' => [[], ReturnWorkReport::COMMENT_REQUIRED],
    '配列' => [['comment' => ['x']], '差戻しのコメントは文字列で入力してください。'],
    '長すぎる' => [['comment' => str_repeat('あ', 16001)], '差戻しのコメントは 16000 文字以内で入力してください。'],
]);

test('[U1-2] 操作も、空白だけのコメントを拒否する', function () {
    $report = clientReport();
    $p = clientReportContact(clientReportCompany($report), 'P');
    $before = clientReportState($report);
    $key = WorkReportRules::openedKey(WorkReport::query()->withLatestEventId()->findOrFail($report->id));

    expect(fn () => app(ReturnWorkReport::class)->handle($p, $report->load('contract'), $key, " \n　", CarbonImmutable::now()))
        ->toThrow(WorkRecordRuleViolationException::class, ReturnWorkReport::COMMENT_REQUIRED)
        ->and(clientReportState($report))->toBe($before);
});

test('[U1-3] 差戻しのコメントは、同じ会社の担当者が書いたものだけが新しい順に出て、エージェント・オーナー・他社の担当者が書いたものは出ない', function (WorkReportStatus $status) {
    $report = clientReport();
    $company = clientReportCompany($report);
    $p = clientReportContact($company, 'P');
    clientReportEvent($report, WorkReportEventType::Returned, $p, 'Pのコメント');
    clientReportEvent($report, WorkReportEventType::Returned, User::factory()->agent()->createOne(), 'エージェントのコメント');
    clientReportEvent($report, WorkReportEventType::Returned, User::factory()->owner()->createOne(), 'オーナーのコメント');
    clientReportEvent($report, WorkReportEventType::Returned, clientReportContact(Client::factory()->createOne(), 'R'), '他社のコメント');
    clientReportEvent($report, WorkReportEventType::Returned, clientReportContact($company, 'Q'), 'Qのコメント');
    $report->forceFill(['status' => $status])->save();
    actingAs($p);

    $html = clientReportHtml(clientReportUrl($report));
    expect(clientReportTexts($html, '//section[h2="これまでの差戻しのコメント"]//dd'))->toBe(['Qのコメント', 'Pのコメント']);
    foreach (['エージェントのコメント', 'オーナーのコメント', '他社のコメント'] as $comment) {
        expect($html)->not->toContain($comment)
            ->and(clientReportHtml('/client'))->not->toContain($comment);
    }
})->with(WorkReportStatus::cases());

test('[U1-3] ClientContactの付いたエージェントのコメントは出ない（オーナーも同じ）', function (UserRole $role) {
    $report = clientReport();
    $company = clientReportCompany($report);
    $author = User::factory()->createOne(['role' => $role]);
    ClientContact::factory()->for($company)->for($author)->createOne();
    clientReportEvent($report, WorkReportEventType::Returned, $author, '社内の人のコメント');
    clientReportEvent($report, WorkReportEventType::Returned, clientReportContact($company, 'Q'), 'Qのコメント');
    actingAs(clientReportContact($company, 'P'));

    $html = clientReportHtml(clientReportUrl($report));
    expect(clientReportTexts($html, '//section[h2="これまでの差戻しのコメント"]//dd'))->toBe(['Qのコメント'])
        ->and($html)->not->toContain('社内の人のコメント');
})->with([UserRole::Agent, UserRole::Owner]);

test('[U1-3] ほかの報告のコメントと、見せられるコメントの無いまとまりは出ない', function () {
    $report = clientReport();
    $p = clientReportContact(clientReportCompany($report), 'P');
    $other = WorkReport::factory()->createOne(['contract_id' => $report->contract_id, 'target_month' => '2027-02-01']);
    clientReportEvent($other, WorkReportEventType::Returned, $p, 'ほかの月のコメント');
    actingAs($p);

    $html = clientReportHtml(clientReportUrl($report));
    expect($html)->not->toContain('ほかの月のコメント')
        ->and($html)->not->toContain('これまでの差戻しのコメント');
});

test('[U1-4] 他社の担当者と、ClientContact の無いクライアント担当者には、一覧に出ず、詳細・確認・差戻しは 404 で、何も変わらない', function (bool $hasContact) {
    $report = clientReport();
    $before = clientReportState($report);
    $openedKey = WorkReportRules::openedKey(WorkReport::query()->withLatestEventId()->findOrFail($report->id));
    actingAs($hasContact ? clientReportContact(Client::factory()->createOne(['name' => '会社Y']), 'R') : User::factory()->clientContact()->createOne());

    $list = clientReportHtml('/client');
    expect(clientReportTexts($list, '//tbody//td'))->toBe([])
        ->and(clientReportTexts($list, ''))->toBe(['稼働報告 稼働報告はまだありません。エンジニアが月の稼働報告を提出すると、ここに並びます。']);
    foreach ([$report, $report->id + 1000] as $target) {
        get(clientReportUrl($target))->assertNotFound();
        post(clientReportUrl($target, 'confirm'), ['opened_report' => $openedKey])->assertNotFound();
        post(clientReportUrl($target, 'return'), ['opened_report' => $openedKey, 'comment' => 'x'])->assertNotFound();
        // 欄の誤りより先に 404 にする（報告の有無を漏らさない）
        post(clientReportUrl($target, 'return'))->assertNotFound();
    }
    expect(clientReportState($report))->toBe($before);
})->with(['他社' => [true], 'ClientContact が無い' => [false]]);

test('[U1-4] 提出前の月（報告の行が無い月）は、同じ会社の担当者にも一覧に出ず、無い報告は 404', function () {
    $report = clientReport();
    $p = clientReportContact(clientReportCompany($report), 'P');
    WorkRecord::factory()->createOne(['contract_id' => $report->contract_id, 'work_date' => '2027-02-01']);
    actingAs($p);

    expect(clientReportTexts(clientReportHtml('/client'), '//tbody//a'))->toBe(['2027年1月']);
    get(clientReportUrl($report->id + 1))->assertNotFound();
    get("/client/work-reports/{$report->id}x")->assertNotFound();
});

test('[U1-4] クライアント担当者用の画面と操作は、ほかのロールには 403、未ログインなら /login へ送られ、何も変わらない。Policy は、画面を見ることはほかのロールに許さず、確認・差戻しはエージェントとオーナーにも許す', function () {
    $report = clientReport();
    $before = clientReportState($report);
    $input = ['opened_report' => WorkReportRules::openedKey(WorkReport::query()->withLatestEventId()->findOrFail($report->id)), 'comment' => 'x'];

    foreach (['/client', clientReportUrl($report)] as $url) {
        get($url)->assertRedirect('/login');
    }
    foreach (['confirm', 'return'] as $action) {
        post(clientReportUrl($report, $action), $input)->assertRedirect('/login');
    }

    $loaded = WorkReport::query()->withClientNames()->findOrFail($report->id);
    $users = [clientReportEngineer($report)->user()->sole(), User::factory()->agent()->createOne(), User::factory()->owner()->createOne()];
    // 同じ会社の ClientContact に結び付いていても、ロールが違えば許さない
    $agentWithContact = User::factory()->agent()->createOne();
    ClientContact::factory()->for(clientReportCompany($report))->for($agentWithContact)->createOne();
    foreach ([...$users, $agentWithContact] as $user) {
        actingAs($user);
        foreach (['/client', clientReportUrl($report), clientReportUrl($report->id + 1000)] as $url) {
            get($url)->assertForbidden();
        }
        foreach (['confirm', 'return'] as $action) {
            post(clientReportUrl($report, $action), $input)->assertForbidden();
        }
        // 確認・差戻しは、エージェントとオーナーにも許す（ExecPlan 017 U3）。使えるのはエージェント用の画面からだけ
        expect((new WorkReportPolicy)->viewSubmitted($user, $loaded)->status())->toBe(404)
            ->and((new WorkReportPolicy)->review($user, $loaded)->allowed())->toBe($user->role !== UserRole::Engineer);
    }
    expect(clientReportState($report))->toBe($before);
});

test('[U1-6] 途中終了で期間外になった記録があると、確認は拒否され、差戻しが要ることだけが出る。差戻しはできる', function () {
    $report = clientReport();
    $p = clientReportContact(clientReportCompany($report), 'P');
    $report->contract()->sole()->forceFill(['end_date' => '2027-01-20'])->save();
    $before = clientReportState($report);
    actingAs($p);

    // どの画面でも、1月29日と1月31日は出ない（clientReportAssertHidden）
    $html = clientReportHtml(clientReportUrl($report));
    expect(clientReportTexts($html, '//button'))->toBe(['差し戻す'])
        ->and(clientReportTexts($html, '//p[.="'.ConfirmWorkReport::OUT_OF_PERIOD.'"]'))->toHaveCount(1);

    // ボタンが無くても、直に送られたら操作が拒否する
    $openedKey = clientReportOpenedKey($html);
    $rejected = clientReportSend($report, 'confirm', ['opened_report' => $openedKey]);
    expect(clientReportErrors($rejected))->toBe([ConfirmWorkReport::OUT_OF_PERIOD])
        ->and(clientReportTexts($rejected, '//p[.="'.ConfirmWorkReport::OUT_OF_PERIOD.'"]'))->toHaveCount(1)
        ->and(clientReportState($report))->toBe($before);

    // 操作を呼ぶ側は、期間外が理由であることと、どの記録かを例外から読める（エージェントの画面で使う）
    try {
        app(ConfirmWorkReport::class)->handle($p, $report->load('contract'), $openedKey, CarbonImmutable::now());
        throw new RuntimeException('確認が拒否されなかった');
    } catch (WorkReportOutOfPeriodException $exception) {
        expect($exception->records->map(fn (WorkRecord $record): string => $record->work_date->toDateString())->all())->toBe(['2027-01-29', '2027-01-31']);
    }

    $returned = clientReportSend($report, 'return', ['opened_report' => $openedKey, 'comment' => '期間を確かめてください']);
    expect(clientReportErrors($returned))->toBe([])
        ->and($returned)->not->toContain(ConfirmWorkReport::OUT_OF_PERIOD)
        ->and(clientReportState($report)[0])->toBe('returned');
});

test('[U1-6] 期間外とみなすのは、その月の、契約の開始日より前か終了日より後の記録だけ（当日は期間内。ほかの月と、ほかの契約の記録は見ない）', function (string $start, string $end, bool $confirmed) {
    $report = clientReport();
    $report->contract()->sole()->forceFill(['start_date' => $start, 'end_date' => $end])->save();
    WorkRecord::factory()->createOne(['contract_id' => $report->contract_id, 'work_date' => '2027-06-01']);
    WorkRecord::factory()->createOne(['work_date' => '2027-01-02']);
    actingAs(clientReportContact(clientReportCompany($report), 'P'));

    clientReportSend($report, 'confirm', ['opened_report' => clientReportOpenedKey(clientReportHtml(clientReportUrl($report)))]);
    expect($report->refresh()->status)->toBe($confirmed ? WorkReportStatus::Confirmed : WorkReportStatus::Submitted);
})->with([
    '開始日と終了日の当日' => ['2027-01-29', '2027-01-31', true],
    '開始日の前の日' => ['2027-01-30', '2027-01-31', false],
    '終了日の次の日' => ['2027-01-29', '2027-01-30', false],
]);

test('[U1-7] クライアント担当者に許すのは、提出済みからの確認と差戻しだけ。ほかの状態からは拒否され、履歴は増えない', function (WorkReportStatus $status, string $action, string $error) {
    $report = clientReport();
    $report->forceFill(['status' => $status])->save();
    actingAs(clientReportContact(clientReportCompany($report), 'P'));
    $before = clientReportState($report);
    $openedKey = WorkReportRules::openedKey(WorkReport::query()->withLatestEventId()->findOrFail($report->id));

    expect(clientReportTexts(clientReportHtml(clientReportUrl($report)), '//button'))->toBe([])
        ->and(clientReportErrors(clientReportSend($report, $action, ['opened_report' => $openedKey, 'comment' => 'コメント'])))->toBe([$error])
        ->and(clientReportState($report))->toBe($before);
})->with([
    '確認済みを差し戻す' => [WorkReportStatus::Confirmed, 'return', 'この稼働報告は確認済みなので、差し戻せません。今の状態を確かめてください。'],
    '確認済みを確認する' => [WorkReportStatus::Confirmed, 'confirm', 'この稼働報告は確認済みなので、確認できません。今の状態を確かめてください。'],
    '差戻しを確認する' => [WorkReportStatus::Returned, 'confirm', 'この稼働報告は差戻しなので、確認できません。今の状態を確かめてください。'],
    '差戻しを差し戻す' => [WorkReportStatus::Returned, 'return', 'この稼働報告は差戻しなので、差し戻せません。今の状態を確かめてください。'],
]);

test('[U1-7] 2回続けて送っても1回分しか残らない', function (string $action) {
    $report = clientReport();
    actingAs(clientReportContact(clientReportCompany($report), 'P'));
    $input = ['opened_report' => clientReportOpenedKey(clientReportHtml(clientReportUrl($report))), 'comment' => 'コメント'];

    expect(clientReportErrors(clientReportSend($report, $action, $input)))->toBe([]);
    $after = clientReportState($report);
    expect(clientReportErrors(clientReportSend($report, $action, $input)))->toHaveCount(1)
        ->and(clientReportState($report))->toBe($after)
        ->and($after[1])->toHaveCount(2);
})->with(['confirm', 'return']);

test('[U1-7] 差し戻せる状態は、ロールごとに決まる（確認済みを戻せるのは、エージェントとオーナーだけ）', function () {
    $returnable = [];
    foreach (UserRole::cases() as $role) {
        $returnable[$role->value] = array_values(array_filter(WorkReportStatus::cases(), fn (WorkReportStatus $status): bool => ReturnWorkReport::isReturnable($role, $status)));
    }

    $all = [WorkReportStatus::Submitted, WorkReportStatus::Confirmed];
    expect($returnable)->toBe(['owner' => $all, 'agent' => $all, 'engineer' => [WorkReportStatus::Submitted], 'client_contact' => [WorkReportStatus::Submitted]]);
});

test('[U1-8] 画面を開いた後に差戻しと再提出があると、同じ合計・同じ提出日時でも、古い画面からの確認と差戻しは拒否される。移り先の画面からはできる', function (string $action, bool $hasHistory) {
    $report = clientReport();
    $company = clientReportCompany($report);
    $p = clientReportContact($company, 'P');
    if (! $hasHistory) {
        // 履歴の表より前に提出された報告
        DB::table('work_report_events')->delete();
    }
    actingAs($p);
    $openedKey = clientReportOpenedKey(clientReportHtml(clientReportUrl($report)));

    clientReportEvent($report, WorkReportEventType::Returned, clientReportContact($company, 'Q'), 'Qのコメント');
    clientReportEvent($report, WorkReportEventType::Submitted, clientReportEngineer($report)->user()->sole());
    $before = clientReportState($report);
    $html = clientReportSend($report, $action, ['opened_report' => $openedKey, 'comment' => 'Pの書きかけ']);

    expect(clientReportErrors($html))->toBe([WorkReportRules::STALE])
        ->and(clientReportState($report))->toBe($before)
        ->and(clientReportTexts($html, '//textarea'))->toBe([$action === 'return' ? 'Pの書きかけ' : ''])
        ->and(clientReportErrors(clientReportSend($report, $action, ['opened_report' => clientReportOpenedKey($html), 'comment' => 'x'])))->toBe([]);
})->with(['confirm', 'return'])->with(['履歴がある' => [true], '履歴が無い' => [false]]);

test('[U1-8] コメントの誤りで開き直した画面は、最初に開いた時点の値のまま送り、その間の再提出を見分ける', function () {
    $report = clientReport();
    $company = clientReportCompany($report);
    actingAs(clientReportContact($company, 'P'));
    $openedKey = clientReportOpenedKey(clientReportHtml(clientReportUrl($report)));
    clientReportEvent($report, WorkReportEventType::Returned, clientReportContact($company, 'Q'), 'Qのコメント');
    clientReportEvent($report, WorkReportEventType::Submitted, clientReportEngineer($report)->user()->sole());

    $html = clientReportSend($report, 'return', ['opened_report' => $openedKey, 'comment' => '']);
    expect(clientReportErrors($html))->toBe([ReturnWorkReport::COMMENT_REQUIRED])
        ->and(clientReportTexts($html, '//form//input[@name="opened_report"]/@value'))->toBe([$openedKey, $openedKey])
        ->and(clientReportErrors(clientReportSend($report, 'confirm', ['opened_report' => $openedKey])))->toBe([WorkReportRules::STALE]);
});

test('[U1-8] 画面を開いた時点の報告が無い・配列・空・別の報告の値なら、例外で落ちずに拒否される', function (string $action, array $input) {
    /** @var array<string, mixed> $input */
    $report = clientReport();
    actingAs(clientReportContact(clientReportCompany($report), 'P'));
    $before = clientReportState($report);

    expect(clientReportErrors(clientReportSend($report, $action, ['comment' => 'x', ...$input])))->toBe([WorkReportRules::STALE])
        ->and(clientReportState($report))->toBe($before);
})->with(['confirm', 'return'])->with(['無い' => [[]], '配列' => [['opened_report' => ['x']]], '空' => [['opened_report' => '']], '別の報告' => [['opened_report' => '0-0']]]);

test('[U1-8] 履歴の無い報告（履歴の表より前に提出されたもの）も、一覧と詳細に出て、確認できる', function () {
    $report = clientReport();
    $p = clientReportContact(clientReportCompany($report), 'P');
    DB::table('work_report_events')->delete();
    actingAs($p);

    expect(clientReportCells(clientReportHtml('/client'), '確認待ち'))->toHaveCount(6)
        ->and(clientReportErrors(clientReportSend($report, 'confirm', ['opened_report' => clientReportOpenedKey(clientReportHtml(clientReportUrl($report)))])))->toBe([])
        ->and(clientReportState($report))->toBe(['confirmed', [['confirmed', $p->id, 660, null, '2027-02-10 10:00:00']]]);
});

test('[U1-9] 確認と差戻しは、自分のトランザクションだけを始め、エンジニアの行のロック、契約・報告・記録の読み直し、報告と履歴の保存の順に行う', function (string $action) {
    $report = clientReport();
    $engineer = clientReportEngineer($report);
    actingAs(clientReportContact(clientReportCompany($report), 'P'));
    $openedKey = clientReportOpenedKey(clientReportHtml(clientReportUrl($report)));
    $begun = 0;
    $queries = [];
    Event::listen(TransactionBeginning::class, function () use (&$begun, &$queries): void {
        $begun++;
        // 見るのは、操作のトランザクションの中の問い合わせだけ（自社の報告かの判定は、その前に読む）
        $queries = [];
    });
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = [$query->sql, $query->bindings];
    });

    post(clientReportUrl($report, $action), ['opened_report' => $openedKey, 'comment' => 'x'])->assertSessionHas(Notice::SESSION_KEY);

    $sql = array_column($queries, 0);
    $expected = [
        '/^select .* from `engineers` .* for update$/',
        '/^select .* from `contracts` /',
        '/^select .* from `work_reports` /',
        ...($action === 'confirm' ? ['/^select .* from `work_records` /'] : []),
        '/^update `work_reports` /',
        '/^insert into `work_report_events` /',
    ];
    expect($begun)->toBe(1)
        ->and($sql)->toHaveCount(count($expected))
        ->and($queries[0][1] ?? null)->toBe([$engineer->id])
        ->and(array_filter($sql, fn (string $query): bool => str_contains($query, 'for update')))->toHaveCount(1);
    foreach ($expected as $index => $pattern) {
        expect($sql[$index] ?? '')->toMatch($pattern);
    }
})->with(['confirm', 'return']);

test('[U1-9] 読み込んだ後に契約のエンジニアが替わっていたら、ロックした行が違うので拒否する', function () {
    $report = clientReport();
    $p = clientReportContact(clientReportCompany($report), 'P');
    $loaded = WorkReport::query()->withLatestEventId()->with('contract:id,engineer_id')->findOrFail($report->id);
    $before = clientReportState($report);
    DB::table('contracts')->where('id', $report->contract_id)->update(['engineer_id' => Engineer::factory()->createOne()->id]);

    expect(fn () => app(ConfirmWorkReport::class)->handle($p, $loaded, WorkReportRules::openedKey($loaded), CarbonImmutable::now()))
        ->toThrow(WorkRecordRuleViolationException::class, WorkReportRules::STALE)
        ->and(fn () => app(ReturnWorkReport::class)->handle($p, $loaded, WorkReportRules::openedKey($loaded), 'x', CarbonImmutable::now()))
        ->toThrow(WorkRecordRuleViolationException::class, WorkReportRules::STALE)
        ->and(clientReportState($report))->toBe($before);
});

test('[U1-9] 履歴の列は、コメントと、現場指定のファイル（ExecPlan 022）のほかはすべて必須で、履歴のある報告と行った人は消せず、履歴の列は一括代入できない', function () {
    $event = WorkReportEvent::factory()->createOne()->refresh();
    $columns = array_column(Schema::getColumns('work_report_events'), 'nullable', 'name');

    expect(array_keys($columns, false, true))->toEqualCanonicalizing(['id', 'work_report_id', 'type', 'acted_by_user_id', 'total_minutes', 'occurred_at'])
        ->and(array_keys($columns, true, true))->toBe(['comment', 'work_report_file_id'])
        ->and(fn () => DB::table('work_reports')->where('id', $event->work_report_id)->delete())->toThrow(QueryException::class, 'work_report_events')
        ->and(fn () => DB::table('users')->where('id', $event->acted_by_user_id)->delete())->toThrow(QueryException::class, 'work_report_events');
    foreach (array_keys($event->getAttributes()) as $column) {
        expect(fn () => $event->fill([$column => 'x']))->toThrow(MassAssignmentException::class);
    }

    // 後から更新しても、行った日時は変わらない
    DB::table('work_report_events')->where('id', $event->id)->update(['comment' => 'x']);
    expect($event->refresh()->occurred_at->format('Y-m-d H:i:s'))->toBe('2027-02-01 09:00:00');
});

test('[017] 一覧と詳細は、報告・記録・コメントが増えても問い合わせの数が変わらず、全列で読まない', function (string $screen) {
    $report = clientReport();
    $client = clientReportCompany($report);
    $p = clientReportContact($client, 'P');
    $counts = [];
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    foreach ([1, 3] as $added) {
        for ($i = 0; $i < $added; $i++) {
            $contract = Contract::factory()->for(Project::factory()->for($client))->createOne();
            foreach ([WorkReportStatus::Submitted, WorkReportStatus::Returned] as $status) {
                WorkReport::factory()->for($contract)->createOne(['status' => $status, 'target_month' => $status === WorkReportStatus::Submitted ? '2027-01-01' : '2026-12-01']);
            }
            WorkRecord::factory()->createOne(['contract_id' => $report->contract_id]);
            clientReportEvent($report, WorkReportEventType::Returned, $p, 'コメント');
        }
        // 前の要求で読んだ関連を持ち越さないよう、ユーザーを読み直す
        actingAs(User::query()->findOrFail($p->id));
        $count = 0;
        NarrowSelect::assertNarrow(
            fn () => get($screen === '一覧' ? '/client' : clientReportUrl($report))->assertOk(),
            ['work_reports', 'contracts', 'projects', 'users', 'client_contacts', ...($screen === '一覧' ? [] : ['work_records', 'work_report_events'])],
        );
        $counts[] = $count;
    }
    expect($counts[1])->toBe($counts[0]);
})->with(['一覧', '詳細']);

test('[017] 詳細は、報告・期間外の記録・コメントを1つのトランザクションの中で読む（途中の差戻しや再提出で、別の時点の値を並べない）', function () {
    $report = clientReport();
    actingAs(clientReportContact(clientReportCompany($report), 'P'));
    $outside = DB::transactionLevel();
    $began = 0;
    $levels = [];
    Event::listen(function (TransactionBeginning $event) use (&$began): void {
        $began++;
    });
    DB::listen(function (QueryExecuted $query) use (&$levels): void {
        if (preg_match('/^select .* from `(contracts|work_records|work_reports|work_report_events)` (?!.*from `work_reports`)/', $query->sql, $table) === 1 && ! isset($levels[$table[1]])) {
            $levels[$table[1]] = DB::transactionLevel();
        }
    });

    get(clientReportUrl($report))->assertOk();

    expect($began)->toBe(1)
        ->and($levels)->toEqual(['contracts' => $outside + 1, 'work_records' => $outside + 1, 'work_reports' => $outside + 1, 'work_report_events' => $outside + 1]);
});
