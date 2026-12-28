<?php

use App\Actions\ConfirmWorkReport;
use App\Actions\ReturnWorkReport;
use App\Actions\SubmitWorkReport;
use App\Actions\WorkReportRules;
use App\Enums\ContractPartyType;
use App\Enums\UserRole;
use App\Enums\WorkReportEventType;
use App\Enums\WorkReportStatus;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use App\Models\WorkReportEvent;
use App\Policies\WorkRecordPolicy;
use App\Policies\WorkReportPolicy;
use App\View\Notice;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Tests\Support\NarrowSelect;
use Tests\Support\PageHeading;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\followingRedirects;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;
use function Pest\Laravel\travelTo;

// エージェントとオーナーが、契約の月ごとの稼働記録と稼働報告を見て、確認・差戻し・確認済みからの差戻しをする画面と、ダッシュボードの
// 確認待ち（ExecPlan 017 U3。work-record-and-report-design.md「5.3」「5.5」、access-control-and-roles.md「4」の補足、requirements.md「5.3.1」）。
// テストの名前の先頭の [U3-n] は、ExecPlan の受け入れ条件の [U3] の n 行目。
// 「今」は2027年2月10日（水）10時0分（日本時間）。会社 X の案件に、エンジニア E の agent_engineer の契約 A（1月1日〜4月30日）があり、
// 1月の報告（合計 11時間0分）は提出済み

uses(RefreshDatabase::class);

/** エージェント用の画面を開けるロール。RouteAccess の表から作らず直に書く */
const AGENT_REPORT_ROLES = [UserRole::Agent, UserRole::Owner];

beforeEach(fn () => travelTo(CarbonImmutable::parse('2027-02-10 10:00:00', 'Asia/Tokyo')));

function agentReportLogin(UserRole $role = UserRole::Agent): User
{
    $user = User::factory()->createOne(['role' => $role, 'name' => '操作した人の氏名']);
    actingAs($user);

    return $user;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function agentReportContract(string $title = '案件A', array $attributes = []): Contract
{
    return Contract::factory()
        ->for(Project::factory()->for(Client::factory()->state(['name' => '会社X']))->state(['title' => $title]))
        ->for(Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['name' => 'エンジニアEの氏名'])))
        ->createOne(['contract_party_type' => ContractPartyType::AgentEngineer, 'start_date' => '2027-01-01', 'end_date' => '2027-04-30', ...$attributes]);
}

function agentReportEngineer(Contract $contract): User
{
    return $contract->engineer()->sole()->user()->sole();
}

/**
 * 契約の1月の報告（1月29日に9時間と1月31日に2時間）を、提出の履歴と一緒に置く
 */
function agentReport(Contract $contract, WorkReportStatus $status = WorkReportStatus::Submitted): WorkReport
{
    WorkRecord::factory()->for($contract)->createOne(['work_date' => '2027-01-29', 'start_time' => '09:00:00', 'end_time' => '18:00:00']);
    WorkRecord::factory()->for($contract)->createOne(['work_date' => '2027-01-31', 'start_time' => '10:00:00', 'end_time' => '12:00:00']);
    $report = WorkReport::factory()->for($contract)->createOne(['status' => $status, 'total_minutes' => 660, 'submitted_at' => '2027-02-01 09:30:00']);
    WorkReportEvent::factory()->for($report)->createOne(['acted_by_user_id' => agentReportEngineer($contract)->id, 'total_minutes' => 660, 'occurred_at' => '2027-02-01 09:30:00']);

    return $report;
}

/**
 * 契約の会社のクライアント担当者のユーザー
 */
function agentReportContact(Contract $contract): User
{
    $user = User::factory()->clientContact()->createOne(['name' => '担当者Pの氏名']);
    ClientContact::factory()->for($contract->project()->sole()->client()->sole())->for($user)->createOne();

    return $user;
}

function agentReportUrl(Contract|int $contract, string $month = '2027-01'): string
{
    return route('agent.clients.contracts.work-reports.show', [$contract, $month]);
}

function agentReportActionUrl(WorkReport|int $report, string $action): string
{
    return route("agent.clients.work-reports.{$action}", $report);
}

function agentReportHtml(string $url): string
{
    return (string) get($url)->assertOk()->getContent();
}

/**
 * 本文の枠の中で、XPath に当たる要素の文字（空白の並びは1つにまとめる）
 *
 * @return list<string>
 */
function agentReportTexts(string $html, string $xpath): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query('//main'.$xpath) ?: [] as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $node->nodeValue));
    }

    return $texts;
}

function agentReportItem(string $html, string $term): ?string
{
    return agentReportTexts($html, "//dt[.=\"{$term}\"]/following-sibling::dd[1]")[0] ?? null;
}

/**
 * 履歴のまとまりの値（新しい順。1件は 操作・日時・行った人・合計・（あれば）コメント）
 *
 * @return list<string>
 */
function agentReportHistory(string $html): array
{
    return agentReportTexts($html, '//section[h2="履歴"]//dd');
}

/**
 * @return list<string>
 */
function agentReportErrors(string $html): array
{
    return agentReportTexts($html, '//*[@role="alert"]');
}

function agentReportOpenedKey(string $html): string
{
    return agentReportTexts($html, '//form//input[@name="opened_report"]/@value')[0] ?? '';
}

function agentReportCurrentKey(WorkReport $report): string
{
    return WorkReportRules::openedKey(WorkReport::query()->withLatestEventId()->findOrFail($report->id));
}

/**
 * 操作を送り、移り先の HTML を返す
 *
 * @param  array<string, mixed>  $input
 */
function agentReportSend(WorkReport $report, string $action, array $input): string
{
    return (string) followingRedirects()->from(agentReportUrl($report->contract_id))->post(agentReportActionUrl($report, $action), $input)->assertOk()->getContent();
}

/**
 * 報告の今の状態と、履歴（種類・行った人・合計・コメント・日時。id の順）
 *
 * @return array{string, list<list<mixed>>}
 */
function agentReportState(WorkReport $report): array
{
    return [
        $report->refresh()->status->value,
        array_values(DB::table('work_report_events')->where('work_report_id', $report->id)->orderBy('id')
            ->get(['type', 'acted_by_user_id', 'total_minutes', 'comment', 'occurred_at'])
            ->map(fn (object $row): array => array_values((array) $row))->all()),
    ];
}

test('[U3-1] 契約の詳細から月を開くと記録・合計・状態・履歴が出て、確認し、確認済みからコメント付きで差し戻すと、エンジニアが記録を直せるようになる', function (UserRole $role) {
    $a = agentReportContract('案件 <b>A</b>');
    $report = agentReport($a);
    $e = agentReportEngineer($a);
    $user = agentReportLogin($role);
    $submitted = agentReportState($report)[1];

    $detail = agentReportHtml(route('agent.clients.contracts.show', $a));
    expect(agentReportTexts($detail, '//section[h2="稼働報告"]//tbody//td'))->toBe(['2027年1月', '提出済み', '11時間0分'])
        ->and(agentReportTexts($detail, '//section[h2="稼働報告"]//tbody//a/@href'))->toBe([agentReportUrl($a)]);

    $html = agentReportHtml(agentReportUrl($a));
    PageHeading::assertOne($html, '2027年1月の稼働報告');
    expect($html)->toContain('<title>2027年1月の稼働報告</title>')
        ->and($html)->not->toContain('<b>')
        ->and(agentReportItem($html, '案件'))->toBe('案件 <b>A</b>')
        ->and(agentReportItem($html, 'クライアント'))->toBe('会社X')
        ->and(agentReportItem($html, 'エンジニア'))->toBe('エンジニアEの氏名')
        ->and(agentReportItem($html, '状態'))->toBe('提出済み')
        ->and(agentReportItem($html, '月の合計'))->toBe('11時間0分')
        ->and(agentReportItem($html, '提出日時'))->toBe('2027年2月1日（月） 9:30')
        ->and(agentReportItem($html, '1月29日（金）'))->toBe('9:00〜18:00 合計 9時間0分')
        ->and(agentReportItem($html, '1月31日（日）'))->toBe('10:00〜12:00 合計 2時間0分')
        ->and(agentReportTexts($html, '//section[h2="稼働記録"]//p[starts-with(., "1月25日")]'))->toBe(['1月25日〜1月31日の週の合計 11時間0分'])
        ->and(agentReportHistory($html))->toBe(['提出', '2027年2月1日（月） 9:30', 'エンジニアEの氏名', '11時間0分'])
        ->and($html)->not->toContain('契約の期間外')
        ->and(agentReportTexts($html, '//button'))->toBe(['確認する', '差し戻す']);

    $confirmed = agentReportSend($report, 'confirm', ['opened_report' => agentReportOpenedKey($html)]);
    expect(agentReportErrors($confirmed))->toBe([])
        ->and(agentReportTexts($confirmed, '//*[@role="'.Notice::ROLE.'"]'))->toBe(['2027年1月の稼働報告を確認しました'])
        ->and(agentReportItem($confirmed, '状態'))->toBe('確認済み')
        ->and(agentReportTexts($confirmed, '//button'))->toBe(['差し戻す'])
        ->and(agentReportHistory($confirmed))->toBe([
            '確認', '2027年2月10日（水） 10:00', '操作した人の氏名', '11時間0分',
            '提出', '2027年2月1日（月） 9:30', 'エンジニアEの氏名', '11時間0分',
        ])
        ->and(agentReportState($report))->toBe(['confirmed', [...$submitted, ['confirmed', $user->id, 660, null, '2027-02-10 10:00:00']]]);

    $returned = agentReportSend($report, 'return', ['opened_report' => agentReportOpenedKey($confirmed), 'comment' => "1月29日の記録を\n<b>確かめて</b>ください"]);
    expect(agentReportErrors($returned))->toBe([])
        ->and(agentReportTexts($returned, '//*[@role="'.Notice::ROLE.'"]'))->toBe(['2027年1月の稼働報告を差し戻しました'])
        ->and($returned)->not->toContain('<b>')
        ->and(agentReportItem($returned, '状態'))->toBe('差戻し')
        ->and(agentReportTexts($returned, '//button'))->toBe([])
        ->and(array_slice(agentReportHistory($returned), 0, 5))->toBe(['差戻し', '2027年2月10日（水） 10:00', '操作した人の氏名', '11時間0分', '1月29日の記録を <b>確かめて</b>ください'])
        ->and(agentReportState($report))->toBe(['returned', [
            ...$submitted,
            ['confirmed', $user->id, 660, null, '2027-02-10 10:00:00'],
            ['returned', $user->id, 660, "1月29日の記録を\n<b>確かめて</b>ください", '2027-02-10 10:00:00'],
        ]]);

    // エンジニアは、その月の記録を直せるようになる
    actingAs($e);
    $record = WorkRecord::query()->where('work_date', '2027-01-29')->sole();
    $edit = agentReportHtml(route('engineer.work-records.edit', $record));
    put(route('engineer.work-records.update', $record), [
        'opened_values' => agentReportTexts($edit, '//input[@name="opened_values"]/@value')[0] ?? '',
        'contract_id' => (string) $a->id, 'work_date' => '2027-01-29', 'start_time' => '09:00', 'end_time' => '19:00', 'reason' => '入力の誤り',
    ])->assertSessionHas(Notice::SESSION_KEY);
    expect($record->refresh()->end_time)->toBe('19:00:00');
})->with(AGENT_REPORT_ROLES);

test('[U3-1] 履歴には、クライアント担当者が行った分も、行った人の氏名とコメントが新しい順に出る。ほかの報告の履歴は出ない', function () {
    $a = agentReportContract();
    $report = agentReport($a, WorkReportStatus::Returned);
    WorkReportEvent::factory()->for($report)->createOne([
        'type' => WorkReportEventType::Returned, 'acted_by_user_id' => agentReportContact($a)->id, 'total_minutes' => 660, 'comment' => 'Pのコメント', 'occurred_at' => '2027-02-03 11:00:00',
    ]);
    $other = WorkReport::factory()->for($a)->createOne(['target_month' => '2027-02-01']);
    WorkReportEvent::factory()->for($other)->createOne(['type' => WorkReportEventType::Returned, 'comment' => 'ほかの月のコメント']);
    // 差し戻された後に、エンジニアが記録を足している
    WorkRecord::factory()->for($a)->createOne(['work_date' => '2027-01-30', 'start_time' => '09:00:00', 'end_time' => '10:00:00']);
    agentReportLogin();

    $html = agentReportHtml(agentReportUrl($a));
    expect(agentReportHistory($html))->toBe([
        '差戻し', '2027年2月3日（水） 11:00', '担当者Pの氏名', '11時間0分', 'Pのコメント',
        '提出', '2027年2月1日（月） 9:30', 'エンジニアEの氏名', '11時間0分',
    ])
        ->and($html)->not->toContain('ほかの月のコメント')
        // 今の合計は、今の記録の和
        ->and(agentReportItem($html, '月の合計'))->toBe('12時間0分');
});

test('[U3-1] 確認・差戻しの誤りは、クライアント担当者の画面と同じ文で拒否され、何も変わらない', function (WorkReportStatus $status, string $action, array $input, string $error) {
    /** @var array<string, mixed> $input */
    $report = agentReport(agentReportContract(), $status);
    agentReportLogin();
    $before = agentReportState($report);

    expect(agentReportErrors(agentReportSend($report, $action, ['opened_report' => agentReportCurrentKey($report), 'comment' => 'x', ...$input])))->toBe([$error])
        ->and(agentReportState($report))->toBe($before);
})->with([
    'コメントが空' => [WorkReportStatus::Confirmed, 'return', ['comment' => ''], ReturnWorkReport::COMMENT_REQUIRED],
    'コメントが空白だけ' => [WorkReportStatus::Submitted, 'return', ['comment' => " \n　"], ReturnWorkReport::COMMENT_REQUIRED],
    '古い画面からの確認' => [WorkReportStatus::Submitted, 'confirm', ['opened_report' => '0-0'], WorkReportRules::STALE],
    '古い画面からの差戻し' => [WorkReportStatus::Confirmed, 'return', ['opened_report' => '0-0'], WorkReportRules::STALE],
    '確認済みを確認する' => [WorkReportStatus::Confirmed, 'confirm', [], 'この稼働報告は確認済みなので、確認できません。今の状態を確かめてください。'],
    '差戻しを確認する' => [WorkReportStatus::Returned, 'confirm', [], 'この稼働報告は差戻しなので、確認できません。今の状態を確かめてください。'],
    '差戻しを差し戻す' => [WorkReportStatus::Returned, 'return', [], 'この稼働報告は差戻しなので、差し戻せません。今の状態を確かめてください。'],
]);

test('[U3-1] コメントの誤りで開き直した画面は、最初に開いた時点の値のまま送る。古い画面と分かったときは、書いたコメントを残して今の値に替える', function () {
    $report = agentReport(agentReportContract());
    agentReportLogin();
    $openedKey = agentReportCurrentKey($report);
    WorkReportEvent::factory()->for($report)->createOne(['type' => WorkReportEventType::Returned, 'comment' => '間の差戻し']);
    WorkReportEvent::factory()->for($report)->createOne();

    $html = agentReportSend($report, 'return', ['opened_report' => $openedKey, 'comment' => '']);
    expect(agentReportOpenedKey($html))->toBe($openedKey);
    $html = agentReportSend($report, 'return', ['opened_report' => $openedKey, 'comment' => '書きかけ']);
    expect(agentReportErrors($html))->toBe([WorkReportRules::STALE])
        ->and(agentReportTexts($html, '//textarea'))->toBe(['書きかけ'])
        ->and(agentReportOpenedKey($html))->toBe(agentReportCurrentKey($report));
});

test('[U3-1] 確認済みからの差戻しは、クライアント担当者には、自分の画面の URL からも、エージェント用の URL からもできない', function () {
    $a = agentReportContract();
    $report = agentReport($a, WorkReportStatus::Confirmed);
    $before = agentReportState($report);
    $input = ['opened_report' => agentReportCurrentKey($report), 'comment' => '確認を取り消したい'];
    actingAs(agentReportContact($a));

    post(agentReportActionUrl($report, 'return'), $input)->assertForbidden();
    post(route('client.work-reports.return', $report), $input)
        ->assertSessionHasErrors(['work_record' => 'この稼働報告は確認済みなので、差し戻せません。今の状態を確かめてください。']);
    expect(agentReportTexts(agentReportHtml(route('client.work-reports.show', $report)), '//button'))->toBe([])
        ->and(agentReportState($report))->toBe($before);
});

test('[U3-1] エージェントが書いた差戻しのコメントと氏名は、クライアント担当者に出ず、エンジニアには氏名だけが出ない', function () {
    $a = agentReportContract();
    $report = agentReport($a, WorkReportStatus::Confirmed);
    agentReportLogin();
    agentReportSend($report, 'return', ['opened_report' => agentReportCurrentKey($report), 'comment' => '社内の事情']);

    actingAs(agentReportContact($a));
    foreach (['/client', route('client.work-reports.show', $report)] as $url) {
        $html = agentReportHtml($url);
        expect($html)->not->toContain('社内の事情')
            ->and($html)->not->toContain('操作した人の氏名');
    }
    actingAs(agentReportEngineer($a));
    $html = agentReportHtml(route('engineer.contracts.work-reports.show', [$a, '2027-01']));
    expect($html)->toContain('社内の事情')
        ->and($html)->not->toContain('操作した人の氏名');
});

test('[U3-2] 提出前の月の記録も見られる。確認も差戻しも出ず、記録を変える画面と、エンジニア用の画面へのリンクも出ない', function (UserRole $role) {
    $a = agentReportContract();
    WorkRecord::factory()->for($a)->createOne(['work_date' => '2027-02-01', 'start_time' => '09:00:00', 'end_time' => '12:00:00']);
    WorkRecord::factory()->for($a)->createOne(['work_date' => '2027-02-02', 'start_time' => '13:00:00', 'end_time' => null]);
    agentReportLogin($role);

    $detail = agentReportHtml(route('agent.clients.contracts.show', $a));
    expect(agentReportTexts($detail, '//section[h2="稼働報告"]//tbody//td'))->toBe(['2027年2月', '下書き', '3時間0分（作業終了の無い区間は含みません）']);

    $html = agentReportHtml(agentReportUrl($a, '2027-02'));
    expect(agentReportItem($html, '状態'))->toBe('下書き')
        ->and(agentReportItem($html, '提出日時'))->toBeNull()
        ->and(agentReportItem($html, '2月1日（月）'))->toBe('9:00〜12:00 合計 3時間0分')
        ->and(agentReportItem($html, '2月2日（火）'))->toBe('13:00〜（作業終了なし） 合計 0時間0分（作業終了の無い区間は含みません）')
        ->and(agentReportHistory($html))->toBe([])
        ->and(agentReportTexts($html, '//form'))->toBe([])
        ->and(agentReportTexts($html, '//a/@href'))->toBe([route('agent.clients.contracts.show', $a)]);
    foreach (['未記録', '未入力', '押し忘れ', '遅刻', '早退', '残業', '入れてください'] as $word) {
        expect($html)->not->toContain($word);
    }

    // 記録も報告も無い月
    $empty = agentReportHtml(agentReportUrl($a, '2027-03'));
    expect($empty)->toContain('この月の稼働記録はありません。')
        ->and(agentReportTexts($empty, '//form'))->toBe([]);
})->with(AGENT_REPORT_ROLES);

test('[U3-2] 稼働記録を足す・閉じる・直す操作と提出は、エージェントとオーナーには 403 のままで、何も変わらない', function (UserRole $role) {
    $a = agentReportContract();
    $record = WorkRecord::factory()->for($a)->createOne(['work_date' => '2027-01-29', 'start_time' => '09:00:00', 'end_time' => '12:00:00']);
    $open = WorkRecord::factory()->for($a)->createOne(['work_date' => '2027-01-30', 'start_time' => '09:00:00', 'end_time' => null]);
    $records = DB::table('work_records')->orderBy('id')->get()->all();
    $values = ['contract_id' => (string) $a->id, 'work_date' => '2027-01-28', 'start_time' => '09:00', 'end_time' => '10:00'];
    agentReportLogin($role);

    post(route('engineer.work-records.store'), $values)->assertForbidden();
    put(route('engineer.work-records.close.update', $open), ['end_time' => '10:00'])->assertForbidden();
    put(route('engineer.work-records.update', $record), [...$values, 'reason' => '入力の誤り', 'opened_values' => 'x'])->assertForbidden();
    post(route('engineer.work-records.start.store', $a))->assertForbidden();
    post(route('engineer.work-records.end.store', $a))->assertForbidden();
    $month = CarbonImmutable::parse('2027-01-01');
    post(route('engineer.contracts.work-reports.store', [$a, '2027-01']), ['opened_records' => SubmitWorkReport::openedKey(SubmitWorkReport::records($a->id, $month))])->assertForbidden();

    expect(DB::table('work_records')->orderBy('id')->get()->all())->toEqual($records)
        ->and(DB::table('work_reports')->count())->toBe(0);
})->with(AGENT_REPORT_ROLES);

test('[U3-2] Policy が許す範囲は、ロール・操作・契約の種類の組み合わせごとに決まる', function (ContractPartyType $type) {
    $a = agentReportContract(attributes: ['contract_party_type' => $type]);
    $report = agentReport($a);
    $loaded = WorkReport::query()->withClientNames()->findOrFail($report->id);
    $record = WorkRecord::query()->withContractNames()->firstOrFail();
    // オーナーとエージェントが会社の ClientContact に結び付いていても、範囲を決めるのはロール
    $agencyUser = function (UserRole $role) use ($a): User {
        $user = User::factory()->createOne(['role' => $role]);
        ClientContact::factory()->for($a->project()->sole()->client()->sole())->for($user)->createOne();

        return $user;
    };
    $byRole = [
        'owner' => $agencyUser(UserRole::Owner),
        'agent' => $agencyUser(UserRole::Agent),
        'engineer' => agentReportEngineer($a),
        'client_contact' => agentReportContact($a),
        'ほかのエンジニア' => User::factory()->engineer()->createOne(),
        '他社の担当者' => agentReportContact(agentReportContract('案件Y')),
    ];

    $actual = [];
    foreach ($byRole as $name => $user) {
        $actual[$name] = array_map(fn (Response|bool $response): bool => $response instanceof Response ? $response->allowed() : $response, [
            'viewAny' => (new WorkReportPolicy)->viewAny($user),
            'view' => (new WorkReportPolicy)->view($user, $a),
            'submit' => (new WorkReportPolicy)->submit($user, $a),
            'viewSubmitted' => (new WorkReportPolicy)->viewSubmitted($user, $loaded),
            'review' => (new WorkReportPolicy)->review($user, $loaded),
            '記録の view' => (new WorkRecordPolicy)->view($user, $record),
            '記録の update' => (new WorkRecordPolicy)->update($user, $record),
        ]);
    }

    $none = ['viewAny' => false, 'view' => false, 'submit' => false, 'viewSubmitted' => false, 'review' => false, '記録の view' => false, '記録の update' => false];
    $isParty = $type !== ContractPartyType::AgentClient;
    $agency = [...$none, 'viewAny' => true, 'view' => $isParty, 'review' => $isParty];
    expect($actual)->toBe([
        'owner' => $agency,
        'agent' => $agency,
        'engineer' => [...$none, 'view' => $isParty, 'submit' => $isParty, '記録の view' => $isParty, '記録の update' => $isParty],
        'client_contact' => [...$none, 'viewSubmitted' => true, 'review' => true],
        'ほかのエンジニア' => $none,
        '他社の担当者' => $none,
    ]);
})->with(ContractPartyType::cases());

test('[U3-2] client_engineer_direct の契約も、詳細に月が並び、確認できる', function () {
    $a = agentReportContract(attributes: ['contract_party_type' => ContractPartyType::ClientEngineerDirect]);
    $report = agentReport($a);
    agentReportLogin();

    expect(agentReportTexts(agentReportHtml(route('agent.clients.contracts.show', $a)), '//section[h2="稼働報告"]//tbody//a'))->toBe(['2027年1月']);
    agentReportSend($report, 'confirm', ['opened_report' => agentReportOpenedKey(agentReportHtml(agentReportUrl($a)))]);
    expect($report->refresh()->status)->toBe(WorkReportStatus::Confirmed);
});

test('[U3-2] agent_client の契約の詳細には月の一覧が出ず、月の URL と、直に置いた報告への操作は 404', function (UserRole $role) {
    $a = agentReportContract(attributes: ['contract_party_type' => ContractPartyType::AgentClient]);
    // 操作では付かない記録と報告を直に置いても、見せない
    $report = agentReport($a);
    $before = agentReportState($report);
    agentReportLogin($role);

    $detail = agentReportHtml(route('agent.clients.contracts.show', $a));
    expect(agentReportTexts($detail, '//h2'))->toBe([])
        ->and($detail)->not->toContain('稼働記録')
        ->and($detail)->not->toContain('稼働報告');
    get(agentReportUrl($a))->assertNotFound();
    foreach (['confirm', 'return'] as $action) {
        post(agentReportActionUrl($report, $action), ['opened_report' => agentReportCurrentKey($report), 'comment' => 'x'])->assertNotFound();
    }
    expect(agentReportState($report))->toBe($before)
        ->and(agentReportHtml('/agent'))->toContain('今日は対応不要です');
})->with(AGENT_REPORT_ROLES);

test('[U3-2] 無い契約・無い報告・年月の形でない月は 404', function (string $month) {
    $a = agentReportContract();
    $report = agentReport($a);
    agentReportLogin();

    get("/agent/contracts/{$a->id}/work-reports/{$month}")->assertNotFound();
    get(agentReportUrl($a->id + 1000))->assertNotFound();
    foreach (['confirm', 'return'] as $action) {
        // 欄の誤りより先に 404 にする
        post(agentReportActionUrl($report->id + 1000, $action))->assertNotFound();
    }
})->with(['2027', '2027-13', '2027-1', '2027-01-01', 'abc']);

test('[U3-3] 期間外の記録がある提出済みの報告は、確認が拒否され、どの記録がどの契約の期間外かが出る。差戻しはできる', function (UserRole $role) {
    $a = agentReportContract();
    $report = agentReport($a);
    WorkRecord::factory()->for($a)->createOne(['work_date' => '2027-01-20', 'start_time' => '09:00:00', 'end_time' => '10:00:00']);
    agentReportLogin($role);
    // 確認できる画面を開いた後に、契約が途中で終わる
    $openedKey = agentReportOpenedKey(agentReportHtml(agentReportUrl($a)));
    $a->forceFill(['end_date' => '2027-01-20'])->save();
    $before = agentReportState($report);

    $html = agentReportSend($report, 'confirm', ['opened_report' => $openedKey]);
    expect(agentReportErrors($html))->toBe([ConfirmWorkReport::OUT_OF_PERIOD.'「案件A」の契約の期間外の記録: 1月29日（金） 9:00〜18:00、1月31日（日） 10:00〜12:00'])
        ->and(agentReportTexts($html, '//section[h2="契約の期間外の稼働記録"]/p'))->toBe([
            'この契約の期間は 2027年1月1日〜2027年1月20日 です。次の記録は期間外です。期間外の記録が含まれている稼働報告は、確認できません。',
            '1月29日（金） 9:00〜18:00',
            '1月31日（日） 10:00〜12:00',
        ])
        ->and(agentReportTexts($html, '//button'))->toBe(['差し戻す'])
        ->and(agentReportState($report))->toBe($before);

    // 初めから期間外と分かる画面でも、どの記録かが出る
    expect(agentReportTexts(agentReportHtml(agentReportUrl($a)), '//section[h2="契約の期間外の稼働記録"]/p'))->toHaveCount(3);

    agentReportSend($report, 'return', ['opened_report' => $openedKey, 'comment' => '期間を確かめてください']);
    expect(agentReportState($report)[0])->toBe('returned');
})->with(AGENT_REPORT_ROLES);

test('[U3-4] ダッシュボードに、確認待ちの報告が提出の古い順に出て、開ける。確認待ちでない報告は出ない', function (UserRole $role) {
    $make = function (string $title, WorkReportStatus $status, string $submittedAt): WorkReport {
        return WorkReport::factory()->for(agentReportContract($title))->createOne(['status' => $status, 'total_minutes' => 660, 'submitted_at' => $submittedAt]);
    };
    $newer = $make('新しい案件', WorkReportStatus::Submitted, '2027-02-03 09:00:00');
    $older = $make('古い <b>案件</b>', WorkReportStatus::Submitted, '2027-02-01 09:30:00');
    // 終わった契約の報告も出る
    $older->contract()->sole()->forceFill(['end_date' => '2027-01-31'])->save();
    foreach ([WorkReportStatus::Draft, WorkReportStatus::Returned, WorkReportStatus::Confirmed] as $status) {
        $make('確認待ちでない案件', $status, '2027-01-31 09:00:00');
    }
    agentReportLogin($role);

    $html = agentReportHtml('/agent');
    PageHeading::assertOne($html, 'ダッシュボード');
    expect($html)->toContain('<title>ダッシュボード</title>')
        ->and(agentReportTexts($html, '//h2'))->toBe(['確認待ちの稼働報告'])
        ->and(agentReportTexts($html, '//tbody//td'))->toBe([
            '2027年1月', '古い <b>案件</b>', '会社X', 'エンジニアEの氏名', '11時間0分', '2027年2月1日（月） 9:30',
            '2027年1月', '新しい案件', '会社X', 'エンジニアEの氏名', '11時間0分', '2027年2月3日（水） 9:00',
        ])
        ->and(agentReportTexts($html, '//tbody//a/@href'))->toBe([agentReportUrl($older->contract_id), agentReportUrl($newer->contract_id)]);
    foreach (['今日は対応不要です', '準備中', '<b>', '確認待ちでない案件'] as $value) {
        expect($html)->not->toContain($value);
    }
    get(agentReportUrl($older->contract_id))->assertOk();
})->with(AGENT_REPORT_ROLES);

test('[U3-4] 確認待ちが1件も無ければ「今日は対応不要です」だけが出る', function (UserRole $role) {
    agentReport(agentReportContract(), WorkReportStatus::Confirmed);
    agentReportLogin($role);

    $html = agentReportHtml('/agent');
    PageHeading::assertOne($html, 'ダッシュボード');
    expect(agentReportTexts($html, '/*'))->toBe(['ダッシュボード', '今日は対応不要です']);
})->with(AGENT_REPORT_ROLES);

test('[U3-4] エージェント用の画面と操作は、エンジニアとクライアント担当者には、id の有無によらず 403、未ログインなら /login へ送られ、何も変わらない', function () {
    $a = agentReportContract();
    $report = agentReport($a);
    $before = agentReportState($report);
    $input = ['opened_report' => agentReportCurrentKey($report), 'comment' => 'x'];
    $urls = ['/agent', route('agent.clients.contracts.show', $a), agentReportUrl($a), agentReportUrl($a->id + 1000)];

    foreach ($urls as $url) {
        get($url)->assertRedirect('/login');
    }
    foreach (['confirm', 'return'] as $action) {
        post(agentReportActionUrl($report, $action), $input)->assertRedirect('/login');
    }
    foreach ([agentReportEngineer($a), agentReportContact($a)] as $user) {
        actingAs($user);
        foreach ($urls as $url) {
            get($url)->assertForbidden();
        }
        foreach (['confirm', 'return'] as $action) {
            post(agentReportActionUrl($report, $action), $input)->assertForbidden();
            post(agentReportActionUrl($report->id + 1000, $action), $input)->assertForbidden();
        }
    }
    expect(agentReportState($report))->toBe($before);
});

test('[U3-4] Policy が拒否すると、エージェントでも、ダッシュボード・月の画面・操作は開けない', function () {
    // ルートのロールの制限とは別に、どの画面と操作も Policy を通していることを確かめる
    $a = agentReportContract();
    $report = agentReport($a);
    $before = agentReportState($report);
    agentReportLogin();
    Gate::before(fn (): bool => false);

    get('/agent')->assertForbidden();
    get(agentReportUrl($a))->assertForbidden();
    foreach (['confirm', 'return'] as $action) {
        post(agentReportActionUrl($report, $action), ['opened_report' => agentReportCurrentKey($report), 'comment' => 'x'])->assertForbidden();
    }
    expect(agentReportState($report))->toBe($before);
});

test('[U3-5] ダッシュボード・契約の詳細・月の画面は、契約・報告・記録・履歴が増えても問い合わせの数が変わらず、全列で読まない', function (string $screen, array $tables) {
    /** @var list<string> $tables */
    $a = agentReportContract();
    $report = agentReport($a);
    $user = agentReportLogin();
    $counts = [];
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    foreach ([1, 3] as $added) {
        for ($i = 0; $i < $added; $i++) {
            agentReport(agentReportContract());
            WorkReport::factory()->for($a)->createOne(['target_month' => CarbonImmutable::parse('2026-01-01')->addMonths($added + $i)]);
            WorkRecord::factory()->for($a)->createOne(['work_date' => '2027-01-15']);
            WorkRecord::factory()->for($a)->createOne(['work_date' => '2027-02-0'.($added + $i)]);
            WorkReportEvent::factory()->for($report)->createOne(['type' => WorkReportEventType::Returned, 'comment' => 'コメント']);
        }
        // 前の要求で読んだ関連を持ち越さないよう、ユーザーを読み直す
        actingAs(User::query()->findOrFail($user->id));
        $count = 0;
        NarrowSelect::assertNarrow(fn () => get(match ($screen) {
            'ダッシュボード' => '/agent',
            '契約の詳細' => route('agent.clients.contracts.show', $a),
            default => agentReportUrl($a),
        })->assertOk(), ['contracts', 'projects', 'clients', 'users', 'work_reports', ...$tables]);
        $counts[] = $count;
    }
    expect($counts[1])->toBe($counts[0]);
})->with([
    'ダッシュボード' => ['ダッシュボード', ['engineers']],
    // engineers は見ない。ContractPolicy::view が、ログイン中の人の engineers の行を全列で読むため（この計画の前からの動きで、
    // Policy の変更が要るので、この計画では直さない。ExecPlan 017 の Surprises & Discoveries）
    '契約の詳細' => ['契約の詳細', ['work_records']],
    '月の画面' => ['月の画面', ['engineers', 'work_records', 'work_report_events']],
]);

test('[U3-5] 契約の詳細と月の画面は、契約・記録・報告・履歴を1つのトランザクションの中で読む（途中の差戻しや再提出で、別の時点の値を並べない）', function (bool $isMonth, array $tables) {
    /** @var list<string> $tables */
    $a = agentReportContract();
    agentReport($a);
    agentReportLogin();
    $outside = DB::transactionLevel();
    $began = 0;
    $levels = [];
    Event::listen(function (TransactionBeginning $event) use (&$began): void {
        $began++;
    });
    DB::listen(function (QueryExecuted $query) use (&$levels): void {
        // 報告の問い合わせが列に持つ、最後の履歴の id の副問い合わせは除いて、読む表を見る
        $sql = (string) preg_replace('/\(select .*?\) as /', '', $query->sql);
        if (preg_match('/^select .*? from `(contracts|work_records|work_reports|work_report_events)` /', $sql, $table) === 1 && ! isset($levels[$table[1]])) {
            $levels[$table[1]] = DB::transactionLevel();
        }
    });

    get($isMonth ? agentReportUrl($a) : route('agent.clients.contracts.show', $a))->assertOk();

    expect($began)->toBe(1)
        ->and($levels)->toEqual(array_fill_keys($tables, $outside + 1));
})->with([
    '契約の詳細' => [false, ['contracts', 'work_records', 'work_reports']],
    '月の画面' => [true, ['contracts', 'work_records', 'work_reports', 'work_report_events']],
]);
