<?php

use App\Actions\ChangeContractTerms;
use App\Actions\ContractTerms;
use App\Actions\EndContractEarly;
use App\Actions\EndWork;
use App\Actions\StartWork;
use App\Enums\ContractPartyType;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkRecord;
use App\View\Notice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Tests\Support\NarrowSelect;
use Tests\Support\OpenedRows;
use Tests\Support\PageHeading;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\followingRedirects;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;

// エンジニアのホームと、作業開始・作業終了の送信と契約を選ぶ画面（ExecPlan 013 U3・U4。work-record-and-report-design.md「3.1」「3.2」「3.5」、
// access-control-and-roles.md「3.3」「6.4」、open-questions.md「7.15」）。操作の規則そのものは WorkRecordActionsTest。
// テストの名前の先頭の [U3-n]・[U4-n] は、ExecPlan の受け入れ条件の [U3]・[U4] の n 行目。時刻は travelTo() で日本時間に固定する

uses(RefreshDatabase::class);

/** 作業開始・作業終了のルート */
const ENGINEER_HOME_RECORD_ROUTES = ['engineer.work-records.start.store', 'engineer.work-records.end.store'];

/** 契約を選ぶ画面のルート */
const ENGINEER_HOME_CHOOSE_ROUTES = ['engineer.work-records.start.create', 'engineer.work-records.end.create'];

/** 出してはいけない催促・警告の語 */
const ENGINEER_HOME_FORBIDDEN_WORDS = ['遅刻', '早退', '残業', '未記録', '未入力', '押し忘れ'];

const ENGINEER_HOME_EMPTY = '稼働中の契約がありません';

function engineerHomeTravel(string $time): void
{
    travelTo(CarbonImmutable::parse($time, 'Asia/Tokyo'));
}

/**
 * エンジニア（User と Engineer）を作ってログインする
 */
function engineerHomeLogin(): Engineer
{
    $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly())->createOne();
    actingAs($engineer->user()->sole());

    return $engineer;
}

/**
 * $engineer の契約を作る（既定は agent_engineer の1月1日〜3月31日）
 *
 * @param  array<string, mixed>  $attributes
 */
function engineerHomeContract(Engineer $engineer, string $title = '案件A', array $attributes = []): Contract
{
    return Contract::factory()
        ->for(Project::factory()->for(Client::factory()->state(['name' => $title.'の会社']))->state(['title' => $title]))
        ->for($engineer)
        ->createOne([
            'contract_party_type' => ContractPartyType::AgentEngineer,
            'start_date' => '2027-01-01',
            'end_date' => '2027-03-31',
            ...$attributes,
        ]);
}

/**
 * ホームを開いた HTML
 */
function engineerHomeHtml(): string
{
    return (string) get(route('engineer.dashboard'))->assertOk()->getContent();
}

/**
 * 契約を選ぶ画面を開いた HTML
 */
function engineerHomeChooseHtml(string $route): string
{
    return (string) get(route($route))->assertOk()->getContent();
}

/**
 * 本文の枠の中のリンクの文字と行き先（並び順）
 *
 * @return list<array{string|null, string|null}>
 */
function engineerHomeLinks(string $html): array
{
    return array_map(null, engineerHomeTexts($html, '//a'), engineerHomeTexts($html, '//a/@href'));
}

/**
 * 今日の稼働記録のカードに出る「稼働」へのリンク（ExecPlan 015 U1）
 *
 * @return array{string, string}
 */
function engineerHomeWorkRecordsLink(): array
{
    return ['「稼働」で過去の日の記録を入れる', route('engineer.work-records.index')];
}

/**
 * 今日の稼働記録の案件名に付く、契約の詳細へのリンク（ExecPlan 039 U3）
 *
 * @return array{string, string}
 */
function engineerHomeContractLink(Contract $contract, string $title = '案件A'): array
{
    return [$title, route('engineer.contracts.show', $contract)];
}

/**
 * 作業開始か作業終了を送り、移り先（ホーム）の HTML を返す
 */
function engineerHomeSend(string $route, Contract $contract): string
{
    return (string) followingRedirects()->post(route($route, $contract))->assertOk()->assertSee('<title>ホーム</title>', false)->getContent();
}

/**
 * 本文の枠の中で、XPath に当たる要素の文字（空白の並びは1つにまとめる）
 *
 * @return list<string>
 */
function engineerHomeTexts(string $html, string $xpath): array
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
 * 項目の並びの名前と値（並び順。数が合わなければ片方が null になる）
 *
 * @return list<array{string|null, string|null}>
 */
function engineerHomeItems(string $html): array
{
    return array_map(null, engineerHomeTexts($html, '//dt'), engineerHomeTexts($html, '//dd'));
}

/**
 * ボタンの文字と、それを囲むフォームの送り先（並び順。数が合わなければ片方が null になる）
 *
 * @return list<array{string|null, string|null}>
 */
function engineerHomeButtons(string $html): array
{
    return array_map(null, engineerHomeTexts($html, '//form[@method="POST"]//button'), engineerHomeTexts($html, '//form[@method="POST"][.//button]/@action'));
}

/**
 * 通知表示の文
 *
 * @return list<string>
 */
function engineerHomeNotices(string $html): array
{
    return engineerHomeTexts($html, '//*[@role="'.Notice::ROLE.'"]');
}

/**
 * 誤りの文
 *
 * @return list<string>
 */
function engineerHomeErrors(string $html): array
{
    return engineerHomeTexts($html, '//*[@role="alert"]');
}

/**
 * DB に保存された区間（契約・日付・開始・終了。id の順）
 *
 * @return list<array{int, string, string, string|null}>
 */
function engineerHomeSegments(): array
{
    return array_values(DB::table('work_records')->orderBy('id')->get(['contract_id', 'work_date', 'start_time', 'end_time'])
        ->map(function (object $row): array {
            /** @var object{contract_id: int|string, work_date: string, start_time: string, end_time: string|null} $row */
            return [(int) $row->contract_id, $row->work_date, $row->start_time, $row->end_time];
        })
        ->all());
}

test('[U3-1] ホームに出す契約が1件なら、案件名・クライアント名・「まだ記録がありません」と作業開始のボタンが出て、作業開始と作業終了を繰り返すと区間と合計が出る', function () {
    $contract = engineerHomeContract(engineerHomeLogin(), '案件 <b>"開発"</b>');
    $names = [['案件', '案件 <b>"開発"</b>'], ['クライアント', '案件 <b>"開発"</b>の会社']];
    $startButton = [['作業開始', route('engineer.work-records.start.store', $contract)]];
    $endButton = [['作業終了', route('engineer.work-records.end.store', $contract)]];

    engineerHomeTravel('2027-01-15 09:00:00');
    $html = engineerHomeHtml();
    expect($html)->not->toContain('<b>')
        ->and(engineerHomeItems($html))->toBe([...$names, ['作業開始〜作業終了', 'まだ記録がありません']])
        ->and(engineerHomeButtons($html))->toBe($startButton)
        ->and(engineerHomeNotices($html))->toBe([]);

    $html = engineerHomeSend('engineer.work-records.start.store', $contract);
    expect(engineerHomeNotices($html))->toBe(['作業開始を記録しました（9:00）'])
        ->and(engineerHomeErrors($html))->toBe([])
        ->and(engineerHomeItems($html))->toBe([...$names, ['作業開始〜作業終了', '9:00〜作業中'], ['合計', '0時間0分（作業中の区間は含みません）']])
        ->and(engineerHomeButtons($html))->toBe($endButton);

    engineerHomeTravel('2027-01-15 12:00:00');
    $html = engineerHomeSend('engineer.work-records.end.store', $contract);
    expect(engineerHomeNotices($html))->toBe(['作業終了を記録しました（12:00）'])
        ->and(engineerHomeErrors($html))->toBe([])
        ->and(engineerHomeItems($html))->toBe([...$names, ['作業開始〜作業終了', '9:00〜12:00'], ['合計', '3時間0分']])
        ->and(engineerHomeButtons($html))->toBe($startButton);

    engineerHomeTravel('2027-01-15 13:00:00');
    $html = engineerHomeSend('engineer.work-records.start.store', $contract);
    expect(engineerHomeItems($html))->toBe([...$names, ['作業開始〜作業終了', '9:00〜12:00 13:00〜作業中'], ['合計', '3時間0分（作業中の区間は含みません）']]);

    engineerHomeTravel('2027-01-15 18:00:00');
    $html = engineerHomeSend('engineer.work-records.end.store', $contract);
    expect(engineerHomeItems($html))->toBe([...$names, ['作業開始〜作業終了', '9:00〜12:00 13:00〜18:00'], ['合計', '8時間0分']])
        ->and(engineerHomeButtons($html))->toBe($startButton)
        ->and(engineerHomeSegments())->toBe([
            [$contract->id, '2027-01-15', '09:00:00', '12:00:00'],
            [$contract->id, '2027-01-15', '13:00:00', '18:00:00'],
        ]);
});

test('[U3-1] 合計は、終わった区間の分を足して時間と分で出す（0分の区間も数える）', function () {
    $contract = engineerHomeContract(engineerHomeLogin());
    engineerHomeTravel('2027-01-15 20:00:00');
    foreach ([['00:05:00', '00:50:00'], ['09:10:00', '10:05:00'], ['11:00:00', '11:00:00']] as [$start, $end]) {
        WorkRecord::factory()->for($contract)->createOne(['work_date' => '2027-01-15', 'start_time' => $start, 'end_time' => $end]);
    }

    expect(array_slice(engineerHomeItems(engineerHomeHtml()), 2))->toBe([
        ['作業開始〜作業終了', '0:05〜0:50 9:10〜10:05 11:00〜11:00'],
        ['合計', '1時間40分'],
    ]);
});

test('[U3-2] カードに、時刻は精算の明細で作業する時間帯の指定でないこと、後からまとめて入れてもよいことと、「稼働」へのリンクが出る（ExecPlan 015 の [U1-7]）。前日の作業中の区間も催促の語も出ない', function () {
    $contract = engineerHomeContract(engineerHomeLogin());
    WorkRecord::factory()->for($contract)->inProgress()->createOne(['work_date' => '2027-01-14', 'start_time' => '21:34:00']);
    engineerHomeTravel('2027-01-15 09:00:00');

    $before = engineerHomeHtml();
    expect(array_slice(engineerHomeItems($before), 2))->toBe([['作業開始〜作業終了', 'まだ記録がありません']])
        ->and(array_column(engineerHomeButtons($before), 0))->toBe(['作業開始']);

    // 記録の前・作業中・作業終了の後のどの表示でも確かめる
    $during = engineerHomeSend('engineer.work-records.start.store', $contract);
    engineerHomeTravel('2027-01-15 23:00:00');
    $after = engineerHomeSend('engineer.work-records.end.store', $contract);

    foreach ([$before, $during, $after] as $html) {
        expect($html)->not->toContain('21:34')
            ->and(engineerHomeTexts($html, '//section[h2="今日の稼働記録"]//p'))
            ->toContain('時刻は精算の明細です。作業する時間帯を指定するものではありません。')
            ->toContain('記録は後からまとめて入れてもかまいません。')
            ->and($html)->not->toContain('まだ入れられません')
            ->and(engineerHomeLinks($html))->toBe([engineerHomeContractLink($contract), engineerHomeWorkRecordsLink()]);
        foreach (ENGINEER_HOME_FORBIDDEN_WORDS as $word) {
            expect($html)->not->toContain($word);
        }
    }
});

test('[U3-3] 作業中の作業開始と、作業中でないときの作業終了は、ホームへ戻って誤りの文が出て、通知表示は出ず、区間は変わらない', function () {
    $contract = engineerHomeContract(engineerHomeLogin());
    engineerHomeTravel('2027-01-15 09:00:00');
    post(route('engineer.work-records.start.store', $contract))->assertRedirect(route('engineer.dashboard'));
    // 1つ目の通知を読み終えてから2つ目を送る
    engineerHomeHtml();

    $html = engineerHomeSend('engineer.work-records.start.store', $contract);
    expect(engineerHomeErrors($html))->toBe([StartWork::IN_PROGRESS])
        ->and(engineerHomeNotices($html))->toBe([])
        ->and(engineerHomeSegments())->toBe([[$contract->id, '2027-01-15', '09:00:00', null]]);

    engineerHomeTravel('2027-01-15 12:00:00');
    engineerHomeSend('engineer.work-records.end.store', $contract);
    engineerHomeTravel('2027-01-15 12:01:00');
    $html = engineerHomeSend('engineer.work-records.end.store', $contract);
    expect(engineerHomeErrors($html))->toBe([EndWork::NOT_STARTED])
        ->and(engineerHomeNotices($html))->toBe([])
        ->and(engineerHomeSegments())->toBe([[$contract->id, '2027-01-15', '09:00:00', '12:00:00']]);
});

test('[U3-3] 間を置かない2回押しの2つ目の画面には、1つ目の通知は出ず、記録済みの時刻を確かめられる文と、その区間が出る', function () {
    $contract = engineerHomeContract(engineerHomeLogin());
    engineerHomeTravel('2027-01-15 09:00:00');

    // 1つ目の移り先を開かないまま2つ目を送る
    post(route('engineer.work-records.start.store', $contract))->assertRedirect(route('engineer.dashboard'));
    $html = engineerHomeSend('engineer.work-records.start.store', $contract);

    expect(engineerHomeErrors($html))->toBe([StartWork::IN_PROGRESS])
        ->and(StartWork::IN_PROGRESS)->toContain('今日の稼働記録')
        ->and(engineerHomeNotices($html))->toBe([])
        ->and(engineerHomeTexts($html, '//h2'))->toBe(['今日の稼働記録', '2027年1月の稼働状況'])
        ->and(engineerHomeItems($html)[2])->toBe(['作業開始〜作業終了', '9:00〜作業中']);
});

test('[U3-3] 本人の agent_client・ほかのエンジニアの契約・存在しない id への作業開始と作業終了は 404 で、区間は変わらない', function (string $route) {
    $engineer = engineerHomeLogin();
    $other = Engineer::factory()->createOne();
    $agentClient = engineerHomeContract($engineer, attributes: ['contract_party_type' => ContractPartyType::AgentClient]);
    $others = array_map(fn (ContractPartyType $type): Contract => engineerHomeContract($other, attributes: ['contract_party_type' => $type]), ContractPartyType::cases());
    engineerHomeTravel('2027-01-15 09:00:00');
    // 作業終了は、閉じる対象の作業中の区間があっても 404
    foreach ([$agentClient, ...$others] as $contract) {
        WorkRecord::factory()->for($contract)->inProgress()->createOne(['work_date' => '2027-01-15', 'start_time' => '08:00:00']);
    }
    $before = engineerHomeSegments();

    foreach ([$agentClient, ...$others] as $contract) {
        post(route($route, $contract))->assertNotFound();
    }
    post(route($route, Contract::query()->orderByDesc('id')->firstOrFail()->id + 1000))->assertNotFound();

    expect(engineerHomeSegments())->toBe($before);
})->with(ENGINEER_HOME_RECORD_ROUTES);

test('[U3-3] Engineer の無いエンジニアのロールのユーザーの作業開始と作業終了は 404', function (string $route) {
    $contract = engineerHomeContract(Engineer::factory()->createOne());
    actingAs(User::factory()->engineerRoleOnly()->createOne());
    engineerHomeTravel('2027-01-15 09:00:00');

    post(route($route, $contract))->assertNotFound();
    expect(engineerHomeSegments())->toBe([]);
})->with(ENGINEER_HOME_RECORD_ROUTES);

test('[U3-3] 作業開始と作業終了は、その契約の view の判定を操作より先に通す（Policy が拒否すると記録しない）', function (string $route) {
    $contract = engineerHomeContract(engineerHomeLogin());
    engineerHomeTravel('2027-01-15 09:00:00');
    if ($route === 'engineer.work-records.end.store') {
        WorkRecord::factory()->for($contract)->inProgress()->createOne(['work_date' => '2027-01-15', 'start_time' => '08:00:00']);
    }
    $before = engineerHomeSegments();
    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'view'
        && ($arguments[0] ?? null) instanceof Model && ($arguments[0])->is($contract) ? false : null);

    post(route($route, $contract))->assertForbidden();
    expect(engineerHomeSegments())->toBe($before);
})->with(ENGINEER_HOME_RECORD_ROUTES);

test('[U3-3] 作業開始と作業終了の送信は、操作のトランザクションだけを始める（外側のトランザクションで包まない）', function (string $route) {
    $contract = engineerHomeContract(engineerHomeLogin());
    engineerHomeTravel('2027-01-15 09:00:00');
    if ($route === 'engineer.work-records.end.store') {
        WorkRecord::factory()->for($contract)->inProgress()->createOne(['work_date' => '2027-01-15', 'start_time' => '08:00:00']);
    }
    $begun = 0;
    Event::listen(TransactionBeginning::class, function () use (&$begun): void {
        $begun++;
    });

    post(route($route, $contract))->assertRedirect(route('engineer.dashboard'))->assertSessionHas(Notice::SESSION_KEY);

    expect($begun)->toBe(1);
})->with(ENGINEER_HOME_RECORD_ROUTES);

test('[U3-3] 本人の期間外の契約は、作業開始は期間外の文、作業終了は「作業開始の記録がありません」の文が出て、記録は増えない', function (string $now) {
    $contract = engineerHomeContract(engineerHomeLogin());
    engineerHomeTravel($now);

    foreach (['engineer.work-records.start.store' => StartWork::OUT_OF_PERIOD, 'engineer.work-records.end.store' => EndWork::NOT_STARTED] as $route => $message) {
        $html = engineerHomeSend($route, $contract);
        expect(engineerHomeErrors($html))->toBe([$message])
            ->and(engineerHomeNotices($html))->toBe([])
            ->and($html)->toContain(ENGINEER_HOME_EMPTY);
    }
    expect(engineerHomeSegments())->toBe([]);
})->with([
    '開始日の前日' => '2026-12-31 12:00:00',
    '終了日の翌日' => '2027-04-01 12:00:00',
]);

test('[U3-3] A で作業中のまま途中終了で A の終了日を前日にしても、ホームに A の区間と作業終了のボタンが出る。押すと終了時刻が入り、通知に時刻が出て、A はホームから消えて空状態になる', function () {
    $contract = engineerHomeContract(engineerHomeLogin());
    engineerHomeTravel('2027-01-15 09:00:00');
    engineerHomeSend('engineer.work-records.start.store', $contract);
    app(EndContractEarly::class)->handle($contract, OpenedRows::key($contract), CarbonImmutable::parse('2027-01-14'));

    $html = engineerHomeHtml();
    expect(engineerHomeItems($html)[0])->toBe(['案件', '案件A'])
        ->and(engineerHomeItems($html)[2])->toBe(['作業開始〜作業終了', '9:00〜作業中'])
        ->and(engineerHomeButtons($html))->toBe([['作業終了', route('engineer.work-records.end.store', $contract)]]);

    engineerHomeTravel('2027-01-15 11:30:00');
    $html = engineerHomeSend('engineer.work-records.end.store', $contract);
    expect(engineerHomeSegments())->toBe([[$contract->id, '2027-01-15', '09:00:00', '11:30:00']])
        ->and(engineerHomeNotices($html))->toBe(['作業終了を記録しました（11:30）'])
        ->and(engineerHomeErrors($html))->toBe([])
        ->and($html)->toContain(ENGINEER_HOME_EMPTY)
        ->and($html)->not->toContain('案件A')
        ->and(engineerHomeButtons($html))->toBe([]);
});

test('[U3-3] 期間外になった契約だけのエンジニアが作業終了を2回押すと、2つ目は空状態のホームに、画面に無い記録へ案内しない文が出て、終了時刻は1つ目のまま', function () {
    $contract = engineerHomeContract(engineerHomeLogin());
    engineerHomeTravel('2027-01-15 09:00:00');
    engineerHomeSend('engineer.work-records.start.store', $contract);
    app(EndContractEarly::class)->handle($contract, OpenedRows::key($contract), CarbonImmutable::parse('2027-01-14'));
    engineerHomeTravel('2027-01-15 11:30:00');
    // 1つ目の移り先を開かないまま2つ目を送る
    post(route('engineer.work-records.end.store', $contract))->assertRedirect(route('engineer.dashboard'));
    engineerHomeTravel('2027-01-15 11:31:00');

    $html = engineerHomeSend('engineer.work-records.end.store', $contract);

    expect(engineerHomeErrors($html))->toBe([EndWork::NOT_STARTED])
        ->and($html)->toContain(ENGINEER_HOME_EMPTY)
        ->and($html)->not->toContain('今日の稼働記録')
        ->and(engineerHomeSegments())->toBe([[$contract->id, '2027-01-15', '09:00:00', '11:30:00']]);
});

test('[U3-4] ホームに出す契約が0件のエンジニアと、Engineer の無いユーザーには、空状態の文が出て、ボタンもリンクも無い', function (bool $hasEngineer) {
    engineerHomeTravel('2027-01-15 09:00:00');
    engineerHomeContract(Engineer::factory()->createOne(), 'ほかの人の案件');
    if ($hasEngineer) {
        $engineer = engineerHomeLogin();
        engineerHomeContract($engineer, '当事者でない案件', ['contract_party_type' => ContractPartyType::AgentClient]);
        engineerHomeContract($engineer, '終わった案件', ['start_date' => '2026-10-01', 'end_date' => '2027-01-14']);
        engineerHomeContract($engineer, 'これからの案件', ['start_date' => '2027-01-16', 'end_date' => '2027-03-31']);
    } else {
        actingAs(User::factory()->engineerRoleOnly()->createOne());
    }

    $html = engineerHomeHtml();
    expect($html)->toContain(ENGINEER_HOME_EMPTY)
        ->and($html)->not->toContain('案件')
        ->and(engineerHomeTexts($html, '//button'))->toBe([])
        ->and(engineerHomeTexts($html, '//a'))->toBe([]);
})->with(['契約が0件のエンジニア' => [true], 'Engineer の無いユーザー' => [false]]);

test('[U3-4] ホームに、単価・精算幅・支払いサイトの値が出ない', function () {
    $contract = engineerHomeContract(engineerHomeLogin(), attributes: ['rate' => 7654321, 'settlement_min' => 143, 'settlement_max' => 187, 'payment_terms_days' => 47]);
    engineerHomeTravel('2027-01-15 09:00:00');
    engineerHomeSend('engineer.work-records.start.store', $contract);

    $text = implode(' ', engineerHomeTexts(engineerHomeHtml(), ''));
    expect($text)->toContain('案件A');
    foreach (['7,654,321', '7654321', '143', '187', '47', '単価', '精算幅', '支払いサイト'] as $value) {
        expect($text)->not->toContain($value);
    }
});

test('[U3-5][U4-4] ホームと作業開始・作業終了（送信と選ぶ画面）は、エンジニアのほかのロールには、契約の id が有っても無くても 403', function (UserRole $role) {
    $contract = engineerHomeContract(Engineer::factory()->createOne());
    engineerHomeTravel('2027-01-15 09:00:00');
    actingAs(User::factory()->createOne(['role' => $role]));

    foreach (['engineer.dashboard', ...ENGINEER_HOME_CHOOSE_ROUTES] as $route) {
        get(route($route))->assertForbidden();
    }
    foreach (ENGINEER_HOME_RECORD_ROUTES as $route) {
        post(route($route, $contract))->assertForbidden();
        post(route($route, $contract->id + 1000))->assertForbidden();
    }
    expect(engineerHomeSegments())->toBe([]);
})->with([UserRole::Owner, UserRole::Agent, UserRole::ClientContact]);

test('[U3-5][U4-4] ホームと作業開始・作業終了（送信と選ぶ画面）は、未ログインならログイン画面へ送られ、記録しない', function () {
    $contract = engineerHomeContract(Engineer::factory()->createOne());
    engineerHomeTravel('2027-01-15 09:00:00');

    foreach (['engineer.dashboard', ...ENGINEER_HOME_CHOOSE_ROUTES] as $route) {
        get(route($route))->assertRedirect('/login');
    }
    foreach (ENGINEER_HOME_RECORD_ROUTES as $route) {
        post(route($route, $contract))->assertRedirect('/login');
        post(route($route, $contract->id + 1000))->assertRedirect('/login');
    }
    expect(engineerHomeSegments())->toBe([]);
});

test('[U3-5] ホームは、契約が何件でも見出しと <title> が「ホーム」で、「準備中」は出ない', function (int $count) {
    $engineer = engineerHomeLogin();
    engineerHomeTravel('2027-01-15 09:00:00');
    for ($i = 0; $i < $count; $i++) {
        engineerHomeContract($engineer);
    }

    $html = (string) get('/engineer')->assertOk()->getContent();

    PageHeading::assertOne($html, 'ホーム');
    expect($html)->toContain('<title>ホーム</title>')
        ->and($html)->not->toContain('準備中');
})->with([0, 1, 2]);

test('[U3-5] ホームは、契約と区間が複数あっても、関連の読み込みと取り出していない列で例外にならず、contracts・projects・clients を全列で読まない', function (int $count) {
    $engineer = engineerHomeLogin();
    engineerHomeTravel('2027-01-15 20:00:00');
    for ($i = 0; $i < $count; $i++) {
        $contract = engineerHomeContract($engineer);
        WorkRecord::factory()->for($contract)->count(2)->create(['work_date' => '2027-01-15']);
    }

    NarrowSelect::assertNarrow(fn () => get(route('engineer.dashboard'))->assertOk()->assertSee('6時間0分'), ['contracts', 'projects', 'clients', 'work_records']);
})->with([1, 3]);

test('[U3-6][U4-2] 稼働中の契約が2件で片方が作業中なら、契約ごとの今日の区間と合計と作業終了のリンクが出て、ボタンは無い', function () {
    $engineer = engineerHomeLogin();
    // 開始日の順に出る（作る順と逆にする）
    $b = engineerHomeContract($engineer, '案件B', ['contract_party_type' => ContractPartyType::ClientEngineerDirect, 'start_date' => '2027-01-02']);
    $a = engineerHomeContract($engineer, '案件A');
    WorkRecord::factory()->for($a)->createOne(['work_date' => '2027-01-15', 'start_time' => '09:00:00', 'end_time' => '12:00:00']);
    WorkRecord::factory()->for($b)->createOne(['work_date' => '2027-01-15', 'start_time' => '13:00:00', 'end_time' => '14:30:00']);
    WorkRecord::factory()->for($b)->inProgress()->createOne(['work_date' => '2027-01-15', 'start_time' => '15:00:00']);
    engineerHomeTravel('2027-01-15 16:00:00');

    $html = engineerHomeHtml();
    expect(engineerHomeItems($html))->toBe([
        ['案件', '案件A'],
        ['クライアント', '案件Aの会社'],
        ['作業開始〜作業終了', '9:00〜12:00'],
        ['合計', '3時間0分'],
        ['案件', '案件B'],
        ['クライアント', '案件Bの会社'],
        ['作業開始〜作業終了', '13:00〜14:30 15:00〜作業中'],
        ['合計', '1時間30分（作業中の区間は含みません）'],
    ])
        ->and(engineerHomeTexts($html, '//button'))->toBe([])
        ->and(engineerHomeLinks($html))->toBe([['作業終了', route('engineer.work-records.end.create')], engineerHomeContractLink($a), engineerHomeContractLink($b, '案件B'), engineerHomeWorkRecordsLink()]);
});

test('[U4-1] 稼働中の契約が2件なら、ホームに作業開始のリンクが出てボタンは無い。選ぶ画面で片方を押すとホームへ戻り、その契約の区間だけができる', function () {
    $engineer = engineerHomeLogin();
    $a = engineerHomeContract($engineer, '案件A');
    $b = engineerHomeContract($engineer, '案件B', ['contract_party_type' => ContractPartyType::ClientEngineerDirect]);
    WorkRecord::factory()->for($a)->createOne(['work_date' => '2027-01-15', 'start_time' => '09:00:00', 'end_time' => '12:00:00']);
    engineerHomeTravel('2027-01-15 13:00:00');
    $items = [
        ['案件', '案件A'],
        ['クライアント', '案件Aの会社'],
        ['作業開始〜作業終了', '9:00〜12:00'],
        ['合計', '3時間0分'],
        ['案件', '案件B'],
        ['クライアント', '案件Bの会社'],
        ['作業開始〜作業終了', 'まだ記録がありません'],
    ];

    $home = engineerHomeHtml();
    expect(engineerHomeItems($home))->toBe($items)
        ->and(engineerHomeTexts($home, '//button'))->toBe([])
        ->and(engineerHomeLinks($home))->toBe([['作業開始', route('engineer.work-records.start.create')], engineerHomeContractLink($a), engineerHomeContractLink($b, '案件B'), engineerHomeWorkRecordsLink()]);

    $choose = engineerHomeChooseHtml('engineer.work-records.start.create');
    PageHeading::assertOne($choose, '作業開始');
    expect($choose)->toContain('<title>作業開始</title>')
        ->and(engineerHomeItems($choose))->toBe($items)
        ->and(engineerHomeButtons($choose))->toBe([
            ['作業開始', route('engineer.work-records.start.store', $a)],
            ['作業開始', route('engineer.work-records.start.store', $b)],
        ])
        ->and(engineerHomeLinks($choose))->toBe([engineerHomeWorkRecordsLink(), ['ホームへ戻る', route('engineer.dashboard')]]);

    $html = engineerHomeSend('engineer.work-records.start.store', $b);
    expect(engineerHomeNotices($html))->toBe(['作業開始を記録しました（13:00）'])
        ->and(engineerHomeSegments())->toBe([
            [$a->id, '2027-01-15', '09:00:00', '12:00:00'],
            [$b->id, '2027-01-15', '13:00:00', null],
        ]);
});

test('[U4-2] 作業終了の選ぶ画面には作業中の契約だけが出て、押すと終了時刻が入る。作業中に作業開始の選ぶ画面からもう片方を押すと、ホームへ戻り誤りの文が出る', function () {
    $engineer = engineerHomeLogin();
    $a = engineerHomeContract($engineer, '案件A');
    $b = engineerHomeContract($engineer, '案件B');
    engineerHomeTravel('2027-01-15 09:00:00');
    engineerHomeSend('engineer.work-records.start.store', $a);

    // 作業開始の選ぶ画面では、作業中の契約に押せるのは作業終了
    $start = engineerHomeChooseHtml('engineer.work-records.start.create');
    expect(engineerHomeButtons($start))->toBe([
        ['作業終了', route('engineer.work-records.end.store', $a)],
        ['作業開始', route('engineer.work-records.start.store', $b)],
    ]);
    $html = engineerHomeSend('engineer.work-records.start.store', $b);
    expect(engineerHomeErrors($html))->toBe([StartWork::OTHER_IN_PROGRESS])
        ->and(StartWork::OTHER_IN_PROGRESS)->toContain('先に作業終了を記録してください')
        ->and(engineerHomeNotices($html))->toBe([])
        ->and(engineerHomeSegments())->toBe([[$a->id, '2027-01-15', '09:00:00', null]]);

    $end = engineerHomeChooseHtml('engineer.work-records.end.create');
    PageHeading::assertOne($end, '作業終了');
    expect($end)->toContain('<title>作業終了</title>')
        ->and($end)->not->toContain('案件B')
        ->and(engineerHomeItems($end)[2])->toBe(['作業開始〜作業終了', '9:00〜作業中'])
        ->and(engineerHomeButtons($end))->toBe([['作業終了', route('engineer.work-records.end.store', $a)]]);

    engineerHomeTravel('2027-01-15 12:00:00');
    $html = engineerHomeSend('engineer.work-records.end.store', $a);
    expect(engineerHomeNotices($html))->toBe(['作業終了を記録しました（12:00）'])
        ->and(engineerHomeSegments())->toBe([[$a->id, '2027-01-15', '09:00:00', '12:00:00']])
        ->and(engineerHomeLinks($html))->toBe([['作業開始', route('engineer.work-records.start.create')], engineerHomeContractLink($a), engineerHomeContractLink($b, '案件B'), engineerHomeWorkRecordsLink()]);
});

test('[U4-2] 作業中の契約が無いときに作業終了の選ぶ画面を開くと、空状態の文が出てボタンが無い', function () {
    $engineer = engineerHomeLogin();
    engineerHomeContract($engineer, '案件A');
    engineerHomeContract($engineer, '案件B');
    engineerHomeTravel('2027-01-15 09:00:00');

    $html = engineerHomeChooseHtml('engineer.work-records.end.create');
    expect($html)->toContain('作業中の契約がありません。')
        ->and(engineerHomeTexts($html, '//button'))->toBe([])
        ->and(engineerHomeLinks($html))->toBe([['ホームへ戻る', route('engineer.dashboard')]]);
});

test('[U4-3] A で作業中のまま A が期間外になっても、作業終了の選ぶ画面で A を閉じられ、その後もう1件の作業開始ができる。作業開始の選ぶ画面に A は出ない', function (string $change) {
    $engineer = engineerHomeLogin();
    // 単価は、条件の変更の新しい単価（65万円）と違う値に固定する（ファクトリーの既定は乱数で、同じになると「変更なし」で拒否される）
    $a = engineerHomeContract($engineer, '案件A', ['rate' => 600000]);
    engineerHomeTravel('2027-02-10 09:00:00');
    if ($change === '途中終了') {
        $next = engineerHomeContract($engineer, '案件B');
        engineerHomeSend('engineer.work-records.start.store', $a);
        app(EndContractEarly::class)->handle($a, OpenedRows::key($a), CarbonImmutable::parse('2027-02-09'));
    } else {
        engineerHomeSend('engineer.work-records.start.store', $a);
        $next = app(ChangeContractTerms::class)->handle($a, OpenedRows::key($a), CarbonImmutable::parse('2027-02-01'), CarbonImmutable::parse('2027-03-31'), new ContractTerms(650000, 140, 180, 30));
    }
    $nextTitle = $change === '途中終了' ? '案件B' : '案件A';

    $home = engineerHomeHtml();
    expect(engineerHomeItems($home))->toBe([
        ['案件', '案件A'],
        ['クライアント', '案件Aの会社'],
        ['作業開始〜作業終了', '9:00〜作業中'],
        ['合計', '0時間0分（作業中の区間は含みません）'],
        ['案件', $nextTitle],
        ['クライアント', $nextTitle.'の会社'],
        ['作業開始〜作業終了', 'まだ記録がありません'],
    ])
        ->and(engineerHomeLinks($home))->toBe([['作業終了', route('engineer.work-records.end.create')], engineerHomeContractLink($a), engineerHomeContractLink($next, $nextTitle), engineerHomeWorkRecordsLink()])
        ->and(engineerHomeButtons(engineerHomeChooseHtml('engineer.work-records.end.create')))->toBe([['作業終了', route('engineer.work-records.end.store', $a)]])
        ->and(engineerHomeButtons(engineerHomeChooseHtml('engineer.work-records.start.create')))->toBe([['作業開始', route('engineer.work-records.start.store', $next)]]);

    engineerHomeTravel('2027-02-10 11:00:00');
    $html = engineerHomeSend('engineer.work-records.end.store', $a);
    // A はホームから消え、残る1件はボタンで記録できる
    expect(engineerHomeNotices($html))->toBe(['作業終了を記録しました（11:00）'])
        ->and(engineerHomeButtons($html))->toBe([['作業開始', route('engineer.work-records.start.store', $next)]]);

    engineerHomeTravel('2027-02-10 11:30:00');
    engineerHomeSend('engineer.work-records.start.store', $next);
    expect(engineerHomeSegments())->toBe([
        [$a->id, '2027-02-10', '09:00:00', '11:00:00'],
        [$next->id, '2027-02-10', '11:30:00', null],
    ]);
})->with(['途中終了', '条件の変更']);

test('[U4-4] ホームに出す契約が1件以下なら、選ぶ画面を開くとホームへ送られる', function (string $route, ?int $count) {
    engineerHomeTravel('2027-01-15 09:00:00');
    if ($count === null) {
        actingAs(User::factory()->engineerRoleOnly()->createOne());
    } else {
        $engineer = engineerHomeLogin();
        // ホームに出ない契約は数えない
        engineerHomeContract($engineer, attributes: ['contract_party_type' => ContractPartyType::AgentClient]);
        engineerHomeContract($engineer, attributes: ['start_date' => '2027-01-16']);
        for ($i = 0; $i < $count; $i++) {
            engineerHomeContract($engineer);
        }
    }

    get(route($route))->assertRedirect(route('engineer.dashboard'));
})->with(ENGINEER_HOME_CHOOSE_ROUTES)->with(['0件' => [0], '1件' => [1], 'Engineer の無いユーザー' => [null]]);

test('[U4-1][U4-4] 選ぶ画面は、関連の読み込みと取り出していない列で例外にならず、contracts・projects・clients を全列で読まない。契約の条件と催促の語も出ない', function (string $route) {
    $engineer = engineerHomeLogin();
    engineerHomeTravel('2027-01-15 20:00:00');
    for ($i = 0; $i < 3; $i++) {
        $contract = engineerHomeContract($engineer, attributes: ['rate' => 7654321, 'settlement_min' => 143, 'settlement_max' => 187, 'payment_terms_days' => 47]);
        WorkRecord::factory()->for($contract)->createOne(['work_date' => '2027-01-15']);
        // 作業終了の画面にも複数の契約を出すため、操作を通さずに3件とも作業中にする
        WorkRecord::factory()->for($contract)->inProgress()->createOne(['work_date' => '2027-01-15', 'start_time' => '13:00:00']);
    }

    $response = NarrowSelect::assertNarrow(fn () => get(route($route))->assertOk(), ['contracts', 'projects', 'clients', 'work_records']);

    $text = implode(' ', engineerHomeTexts((string) $response->getContent(), ''));
    expect(substr_count($text, '案件Aの会社'))->toBe(3);
    foreach ([...ENGINEER_HOME_FORBIDDEN_WORDS, '7,654,321', '7654321', '143', '187', '47', '単価', '精算幅', '支払いサイト'] as $value) {
        expect($text)->not->toContain($value);
    }
})->with(ENGINEER_HOME_CHOOSE_ROUTES);
