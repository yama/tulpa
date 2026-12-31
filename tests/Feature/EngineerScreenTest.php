<?php

use App\Enums\ContractPartyType;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\Project;
use App\Models\SkillSheet;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\Support\NarrowSelect;
use Tests\Support\PageHeading;
use Tests\Support\RegistrationForm;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\travelTo;

// エンジニアと見込みエンジニアの一覧・詳細の画面（ExecPlan 011 U7。requirements.md「5.3.3」、project-contract-lifecycle.md「4.3」「7」、
// access-control-and-roles.md「3.1」「3.2」「4」「6.4」）。Policy そのものは EngineerPolicyTest。
// テストの名前の先頭の [U7-n] は、ExecPlan の受け入れ条件の [U7] の n 行目。今日は日本時間の日付で、テストで固定する

uses(RefreshDatabase::class);

/** 開けるロール。RouteAccess の表から作らず直に書く */
const ENGINEER_SCREEN_ROLES = [UserRole::Owner, UserRole::Agent];

/** 範囲外のロール */
const ENGINEER_SCREEN_OTHER_ROLES = [UserRole::Engineer, UserRole::ClientContact];

function engineerScreenViewer(UserRole $role = UserRole::Agent): User
{
    return User::factory()->createOne(['role' => $role]);
}

/**
 * 日本時間の時刻に固定する
 */
function engineerScreenTravel(string $time): void
{
    travelTo(CarbonImmutable::parse($time, 'Asia/Tokyo'));
}

/**
 * 氏名とメールアドレスを決めたエンジニア
 */
function engineerScreenEngineer(string $name, string $email): Engineer
{
    return Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['name' => $name, 'email' => $email]))->createOne();
}

/**
 * 表の行（本文の枠の中の表ごとに、行ごとのセルの文字。前後の空白を除く）
 *
 * @return list<list<list<string>>>
 */
function engineerScreenTables(string $html): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
    $xpath = new DOMXPath($document);
    $tables = [];
    foreach ($xpath->query('//main//table') ?: [] as $table) {
        if (! $table instanceof DOMElement) {
            continue;
        }
        $rows = [];
        foreach ($xpath->query('.//tbody/tr', $table) ?: [] as $row) {
            if (! $row instanceof DOMElement) {
                continue;
            }
            $cells = [];
            foreach ($xpath->query('./td', $row) ?: [] as $cell) {
                $cells[] = trim((string) $cell->nodeValue);
            }
            $rows[] = $cells;
        }
        $tables[] = $rows;
    }

    return $tables;
}

/**
 * 本文の枠の中のリンクの行き先（並び順）
 *
 * @return list<string>
 */
function engineerScreenLinks(string $html): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
    $links = [];
    foreach ((new DOMXPath($document))->query('//main//a') ?: [] as $link) {
        if ($link instanceof DOMElement) {
            $links[] = $link->getAttribute('href');
        }
    }

    return $links;
}

/**
 * ルートに渡す値（エンジニアか見込みエンジニア）
 */
function engineerScreenTarget(string $target): Engineer|EngineerLead
{
    return $target === 'engineer' ? Engineer::factory()->createOne() : EngineerLead::factory()->createOne();
}

// 足したルートと置き換えたルート（ルート名・ルートに渡すもの。null は渡さない）
dataset('engineer routes', [
    '一覧' => ['agent.engineers.index', null],
    'エンジニアの詳細' => ['agent.engineers.show', 'engineer'],
    '見込みエンジニアの詳細' => ['agent.engineers.leads.show', 'lead'],
]);

// id を結び付けるルート
dataset('engineer routes with id', [
    'エンジニアの詳細' => ['agent.engineers.show', 'engineer'],
    '見込みエンジニアの詳細' => ['agent.engineers.leads.show', 'lead'],
]);

test('[U7-3] エンジニアの画面は、オーナーとエージェントだけが開け、ほかのロールは 403', function (string $name, ?string $target, UserRole $role) {
    $url = route($name, $target === null ? [] : engineerScreenTarget($target));
    actingAs(engineerScreenViewer($role));

    get($url)->assertStatus(in_array($role, ENGINEER_SCREEN_ROLES, true) ? 200 : 403);
})->with('engineer routes')->with(UserRole::cases());

test('[U7-3] エンジニアの画面を未ログインで開くと、ログイン画面へ送られる', function (string $name, ?string $target) {
    get(route($name, $target === null ? [] : engineerScreenTarget($target)))->assertRedirect('/login');
})->with('engineer routes');

test('[U7-3] 範囲外のロールには、エンジニア・見込みエンジニアの id が有っても無くても 403（id の有無を漏らさない）', function (string $name, string $target, UserRole $role) {
    // ロールの制限が、ルートのモデルの結び付けより先にかかる（bootstrap/app.php のミドルウェアの優先順。access-control-and-roles.md「6.4」）
    $model = engineerScreenTarget($target);
    actingAs(engineerScreenViewer($role));

    get(route($name, $model))->assertForbidden();
    get(route($name, $model->id + 1000))->assertForbidden();
})->with('engineer routes with id')->with(ENGINEER_SCREEN_OTHER_ROLES);

test('[U7-3] 存在しないエンジニア・見込みエンジニアの詳細は、オーナーとエージェントには 404、未ログインはログイン画面へ', function (string $name, string $target, UserRole $role) {
    $model = engineerScreenTarget($target);
    $missing = route($name, $model->id + 1000);

    get($missing)->assertRedirect('/login');
    actingAs(engineerScreenViewer($role));
    get($missing)->assertNotFound();
})->with('engineer routes with id')->with(ENGINEER_SCREEN_ROLES);

test('[U7-3] Policy が拒否すると、オーナーとエージェントでも、どのエンジニアの画面も 403', function (string $name, ?string $target, UserRole $role) {
    // ルートのロールの制限とは別に、コントローラーが Policy を通していることを確かめる
    $url = route($name, $target === null ? [] : engineerScreenTarget($target));
    Gate::before(fn (): bool => false);
    actingAs(engineerScreenViewer($role));

    get($url)->assertForbidden();
})->with('engineer routes')->with(ENGINEER_SCREEN_ROLES);

test('[U7-3] 一覧はエンジニアと見込みエンジニアの viewAny、詳細はそれぞれの1件の view で判定する', function () {
    $engineer = Engineer::factory()->createOne();
    $otherEngineer = Engineer::factory()->createOne();
    $lead = EngineerLead::factory()->createOne();
    $otherLead = EngineerLead::factory()->createOne();
    actingAs(engineerScreenViewer());

    // その1件の view だけを拒否する: ほかの1件と一覧は開ける
    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'view'
        && ($arguments[0] ?? null) instanceof Model && (($arguments[0])->is($engineer) || ($arguments[0])->is($lead)) ? false : null);
    get(route('agent.engineers.show', $engineer))->assertForbidden();
    get(route('agent.engineers.leads.show', $lead))->assertForbidden();
    get(route('agent.engineers.show', $otherEngineer))->assertOk();
    get(route('agent.engineers.leads.show', $otherLead))->assertOk();
    get(route('agent.engineers.index'))->assertOk();
});

test('[U7-3] 一覧は、エンジニアか見込みエンジニアの viewAny を拒否すると 403', function (string $model) {
    actingAs(engineerScreenViewer());

    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'viewAny' && ($arguments[0] ?? null) === $model ? false : null);
    get(route('agent.engineers.index'))->assertForbidden();
})->with([
    // キーを付ける（キーの無い2つのクラス名の配列は、Pest が [クラス, メソッド] の callable として呼んでしまう）
    'エンジニア' => [Engineer::class],
    '見込みエンジニア' => [EngineerLead::class],
]);

// 稼働の判定（契約の組み合わせ・開始日・終了日の並び、出る表記）。今日は日本時間の4月1日に固定する
dataset('稼働の判定', [
    'agent_engineer が今日を含む' => [[['agent_engineer', '2027-03-01', '2027-06-30']], '稼働中'],
    'client_engineer_direct だけが今日を含む' => [[['client_engineer_direct', '2027-03-01', '2027-06-30']], '稼働中'],
    '開始日が今日' => [[['agent_engineer', '2027-04-01', '2027-06-30']], '稼働中'],
    '終了日が今日' => [[['agent_engineer', '2027-01-01', '2027-04-01']], '稼働中'],
    '開始日と終了日が今日' => [[['client_engineer_direct', '2027-04-01', '2027-04-01']], '稼働中'],
    'agent_client と agent_engineer の両方が今日を含む' => [[['agent_client', '2027-01-01', '2027-12-31'], ['agent_engineer', '2027-01-01', '2027-12-31']], '稼働中'],
    'agent_client だけが今日を含む' => [[['agent_client', '2027-01-01', '2027-12-31']], '未稼働'],
    '昨日に終わった契約だけ' => [[['agent_engineer', '2027-01-01', '2027-03-31']], '未稼働'],
    '明日から始まる契約だけ' => [[['client_engineer_direct', '2027-04-02', '2027-06-30']], '未稼働'],
    '今日を含む agent_client と、期間外の agent_engineer' => [[['agent_client', '2027-01-01', '2027-12-31'], ['agent_engineer', '2026-01-01', '2026-12-31']], '未稼働'],
    '契約が無い' => [[], '未稼働'],
]);

test('[U7-1] 一覧の稼働は、今日（日本時間の日付）を期間に含む agent_engineer か client_engineer_direct の契約があれば「稼働中」、無ければ「未稼働」', function (array $contracts, string $expected, string $time) {
    /** @var list<array{string, string, string}> $contracts */
    $engineer = engineerScreenEngineer('対象 太郎', 'taro@example.com');
    foreach ($contracts as [$type, $start, $end]) {
        Contract::factory()->for($engineer)->createOne(['contract_party_type' => $type, 'start_date' => $start, 'end_date' => $end]);
    }
    // ほかのエンジニアの稼働中の契約は数えない
    Contract::factory()->createOne(['start_date' => '2027-01-01', 'end_date' => '2027-12-31']);
    engineerScreenTravel($time);
    actingAs(engineerScreenViewer());

    $tables = engineerScreenTables((string) get(route('agent.engineers.index'))->assertOk()->getContent());

    expect($tables[0][0])->toBe(['対象 太郎', 'taro@example.com', $expected]);
})->with('稼働の判定')->with([
    // UTC では前の日（3月31日）。日本時間の日付で判定していなければ、開始日・終了日の境の行が食い違う
    '日本時間の0時30分' => '2027-04-01 00:30:00',
    // 時刻を含めて比べると、終了日が今日の行が食い違う
    '日本時間の23時30分' => '2027-04-01 23:30:00',
]);

test('[U7-1][U7-3] 一覧は、エンジニアを id の順に稼働とともに出し、見込みエンジニアはエンジニアに結ばれていない人だけを出す。3人の契約があっても関連の読み込みで例外にならない', function (UserRole $role) {
    // 関連と稼働を一度に読み込まないと、2件以上の一覧で遅延読み込みの例外になる（厳格な Eloquent の設定）
    $active = engineerScreenEngineer('1人目 <b>"稼働"</b>', 'first@example.com');
    $clientOnly = engineerScreenEngineer('2人目 クライアント', 'second@example.com');
    $direct = engineerScreenEngineer('3人目 直接', 'third@example.com');
    Contract::factory()->for($active)->createOne(['contract_party_type' => 'agent_engineer', 'start_date' => '2027-01-01', 'end_date' => '2027-12-31']);
    Contract::factory()->for($clientOnly)->createOne(['contract_party_type' => 'agent_client', 'start_date' => '2027-01-01', 'end_date' => '2027-12-31']);
    Contract::factory()->for($direct)->createOne(['contract_party_type' => 'client_engineer_direct', 'start_date' => '2027-01-01', 'end_date' => '2027-12-31']);
    Contract::factory()->for($direct)->createOne(['contract_party_type' => 'agent_engineer', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);

    $unlinked = EngineerLead::factory()->createOne(['name' => '見込み <b>一郎</b>', 'email' => 'lead1@example.com', 'created_at' => '2027-01-05 10:00:00']);
    $unlinked2 = EngineerLead::factory()->createOne(['name' => '見込み 二郎', 'email' => 'lead2@example.com', 'created_at' => '2027-01-06 09:05:00']);
    $linked = EngineerLead::factory()->createOne(['name' => '登録済み 三郎', 'email' => 'lead3@example.com']);
    Engineer::factory()->for($linked, 'engineerLead')->for(User::factory()->engineerRoleOnly()->state(['name' => '4人目 登録済み', 'email' => 'fourth@example.com']))->createOne();
    engineerScreenTravel('2027-06-15 12:00:00');
    actingAs(engineerScreenViewer($role));

    $response = get(route('agent.engineers.index'))->assertOk()->assertSee('<title>エンジニア</title>', false);
    $html = (string) $response->getContent();

    PageHeading::assertOne($html, 'エンジニア');
    expect(engineerScreenTables($html))->toBe([
        [
            ['1人目 <b>"稼働"</b>', 'first@example.com', '稼働中'],
            ['2人目 クライアント', 'second@example.com', '未稼働'],
            ['3人目 直接', 'third@example.com', '稼働中'],
            ['4人目 登録済み', 'fourth@example.com', '未稼働'],
        ],
        [
            ['見込み <b>一郎</b>', '未判断', '', 'lead1@example.com', '2027-01-05 10:00'],
            ['見込み 二郎', '未判断', '', 'lead2@example.com', '2027-01-06 09:05'],
        ],
    ])
        ->and($html)->not->toContain('<b>')
        ->and($html)->not->toContain('登録済み 三郎')
        ->and(engineerScreenLinks($html))->toBe([
            route('agent.engineers.invitations.create'),
            route('agent.engineers.show', $active),
            route('agent.engineers.show', $clientOnly),
            route('agent.engineers.show', $direct),
            route('agent.engineers.show', Engineer::query()->where('engineer_lead_id', $linked->id)->sole()),
            route('agent.engineers.leads.show', $unlinked),
            route('agent.engineers.leads.show', $unlinked2),
        ]);
})->with(ENGINEER_SCREEN_ROLES);

test('[U7-1] エンジニアも見込みエンジニアも0件なら、どちらも空状態の文が出て、表は無い', function () {
    actingAs(engineerScreenViewer());

    get(route('agent.engineers.index'))->assertOk()
        ->assertSee('エンジニアはまだ登録されていません。')
        ->assertSee('正式登録の前の見込みエンジニアはいません。')
        ->assertDontSee('<table', false);
});

test('[U7-1] 見込みエンジニアが全員エンジニアに結ばれていると、見込みエンジニアの表は空状態の文を出す', function () {
    $lead = EngineerLead::factory()->createOne(['name' => '登録済み 三郎']);
    Engineer::factory()->for($lead, 'engineerLead')->createOne();
    actingAs(engineerScreenViewer());

    $html = (string) get(route('agent.engineers.index'))->assertOk()->assertSee('正式登録の前の見込みエンジニアはいません。')->getContent();

    expect(substr_count($html, '<table'))->toBe(1)
        ->and($html)->not->toContain('登録済み 三郎');
});

test('[U7-2][U7-3] エンジニアの詳細に、スキルシートと、agent_client を含む全組み合わせの契約が開始日の順に出て、それぞれ契約の詳細へのリンクがある', function (UserRole $role) {
    $lead = EngineerLead::factory()->createOne();
    $engineer = Engineer::factory()->for($lead, 'engineerLead')
        ->for(User::factory()->engineerRoleOnly()->state(['name' => '山田 <b>太郎</b>', 'email' => 'yamada@example.com']))->createOne();
    SkillSheet::factory()->for($engineer)->createOne(['skills' => "PHP\nLaravel", 'ai_skills' => 'Claude <b>API</b>', 'experience' => '10年の開発']);
    $firstClient = Client::factory()->createOne(['name' => '一の会社']);
    $secondClient = Client::factory()->createOne(['name' => '二の会社']);
    $firstProject = Project::factory()->for($firstClient)->createOne(['title' => '一の案件']);
    $secondProject = Project::factory()->for($secondClient)->createOne(['title' => '二の案件']);
    // 開始日の逆の順に作る（id の順と開始日の順を逆にする）
    $direct = Contract::factory()->for($secondProject)->for($engineer)->createOne(['contract_party_type' => 'client_engineer_direct', 'start_date' => '2027-07-01', 'end_date' => '2027-09-30']);
    $agentClient = Contract::factory()->for($firstProject)->for($engineer)->createOne(['contract_party_type' => 'agent_client', 'start_date' => '2027-04-01', 'end_date' => '2027-06-30']);
    $agentEngineer = Contract::factory()->for($firstProject)->for($engineer)->createOne(['contract_party_type' => 'agent_engineer', 'start_date' => '2027-01-01', 'end_date' => '2027-03-31']);
    // ほかのエンジニアの契約は出ない
    Contract::factory()->for(Project::factory()->state(['title' => 'ほかの人の案件']))->createOne();
    actingAs(engineerScreenViewer($role));

    $response = get(route('agent.engineers.show', $engineer))->assertOk()
        ->assertSeeInOrder(['氏名', e('山田 <b>太郎</b>'), 'メールアドレス', 'yamada@example.com'], false)
        ->assertSeeInOrder(['スキルシート', 'スキル', "PHP\nLaravel", 'AIスキル', e('Claude <b>API</b>'), '経験', '10年の開発'], false)
        ->assertDontSee('ほかの人の案件');
    $html = (string) $response->getContent();

    PageHeading::assertOne($html, '山田 <b>太郎</b>');
    expect($html)->not->toContain('<b>')
        ->and(engineerScreenTables($html))->toBe([[
            ['2027年1月1日〜2027年3月31日', '一の案件', '一の会社', ContractPartyType::AgentEngineer->label()],
            ['2027年4月1日〜2027年6月30日', '一の案件', '一の会社', ContractPartyType::AgentClient->label()],
            ['2027年7月1日〜2027年9月30日', '二の案件', '二の会社', ContractPartyType::ClientEngineerDirect->label()],
        ]])
        ->and(engineerScreenLinks($html))->toBe([
            route('agent.engineers.leads.show', $lead),
            route('agent.clients.contracts.show', $agentEngineer),
            route('agent.clients.contracts.show', $agentClient),
            route('agent.clients.contracts.show', $direct),
            route('agent.engineers.index'),
        ]);
})->with(ENGINEER_SCREEN_ROLES);

test('[U7-2][U7-3] エンジニアの詳細は、users・projects・clients・contracts とスキルシートを全列で読まない（パスワード・単価レンジ・社内用メモを読まない）', function () {
    // 厳格な Eloquent の設定は取り出していない列を読むと例外にするが、全列を読むことには気づかない（ExecPlan 011 U7 の独立レビューの推奨。U8 で足した）
    $engineer = Engineer::factory()->createOne();
    SkillSheet::factory()->for($engineer)->createOne();
    foreach (ContractPartyType::cases() as $type) {
        Contract::factory()->for(Project::factory()->for(Client::factory()))->for($engineer)->createOne(['contract_party_type' => $type]);
    }
    actingAs(engineerScreenViewer());

    NarrowSelect::assertNarrow(fn () => get(route('agent.engineers.show', $engineer))->assertOk(), ['users', 'skill_sheets', 'contracts', 'projects', 'clients']);
});

test('[U7-2] スキルシートと契約の無いエンジニアの詳細は、どちらも空状態の文を出し、見込みエンジニアへのリンクは無い', function () {
    $engineer = Engineer::factory()->createOne();
    actingAs(engineerScreenViewer());

    $html = (string) get(route('agent.engineers.show', $engineer))->assertOk()
        ->assertSee('スキルシートはまだ登録されていません。')
        ->assertSee('契約はまだ登録されていません。')
        ->assertDontSee('<table', false)
        ->getContent();

    expect(engineerScreenLinks($html))->toBe([route('agent.engineers.index')]);
});

test('[U7-2] スキルシートの任意の欄が空なら「未登録」と出る', function () {
    $engineer = Engineer::factory()->createOne();
    SkillSheet::factory()->for($engineer)->createOne(['skills' => 'Go', 'ai_skills' => null, 'experience' => null]);
    actingAs(engineerScreenViewer());

    get(route('agent.engineers.show', $engineer))->assertOk()->assertSeeInOrder(['スキル', 'Go', 'AIスキル', '未登録', '経験', '未登録']);
});

test('[U7-2] 見込みエンジニアの詳細に、氏名・メールアドレス・スキル・自由記述メモが、エスケープされて出る', function (UserRole $role) {
    // 補足を書くリンクを出す入口は、会社名などの設定がそろっているときだけ出る
    RegistrationForm::config();
    $lead = EngineerLead::factory()->createOne([
        'name' => '見込み <b>"一郎"</b>',
        'email' => 'lead@example.com',
        'skills' => "TypeScript\nReact",
        'profile_text' => "1行目の紹介 & <b>強調</b>\n2行目の紹介",
    ]);
    actingAs(engineerScreenViewer($role));

    $response = get(route('agent.engineers.leads.show', $lead))->assertOk()
        ->assertSeeInOrder(['氏名', e('見込み <b>"一郎"</b>'), 'メールアドレス', 'lead@example.com', 'スキル', "TypeScript\nReact", '自由記述メモ', e("1行目の紹介 & <b>強調</b>\n2行目の紹介")], false);
    $html = (string) $response->getContent();

    PageHeading::assertOne($html, '見込み <b>"一郎"</b>');
    expect($html)->not->toContain('<b>')
        ->and($html)->toContain('<title>'.e('見込み <b>"一郎"</b>').'</title>')
        ->and(engineerScreenLinks($html))->toBe([route('agent.engineers.leads.first-contact.edit', $lead), route('agent.engineers.leads.state.edit', $lead), route('agent.engineers.leads.interview.edit', $lead), route('agent.engineers.leads.interview-reminder.mode.edit', $lead), route('agent.engineers.leads.next-action.edit', $lead), route('agent.engineers.leads.interview-notes.create', $lead), route('agent.engineers.leads.supplement-link.create', $lead), route('agent.engineers.leads.invitations.create', $lead), route('agent.engineers.leads.deletion.show', $lead), route('agent.engineers.index')]);
})->with(ENGINEER_SCREEN_ROLES);

test('[U7-2] 見込みエンジニアのスキルと自由記述メモが空なら「未登録」と出る', function () {
    $lead = EngineerLead::factory()->createOne(['skills' => null, 'profile_text' => null]);
    actingAs(engineerScreenViewer());

    get(route('agent.engineers.leads.show', $lead))->assertOk()->assertSeeInOrder(['スキル', '未登録', '自由記述メモ', '未登録']);
});

test('エンジニアに結ばれた見込みエンジニアの詳細も開ける（エンジニアの詳細のリンクの行き先）', function () {
    $lead = EngineerLead::factory()->createOne(['name' => '登録済み 三郎']);
    Engineer::factory()->for($lead, 'engineerLead')->createOne();
    actingAs(engineerScreenViewer());

    get(route('agent.engineers.leads.show', $lead))->assertOk()->assertSee('登録済み 三郎');
});
