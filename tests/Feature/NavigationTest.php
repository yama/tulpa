<?php

use App\Enums\UserRole;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\Project;
use App\Models\SkillSheet;
use App\Models\User;
use App\View\Navigation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

// ログイン後の共通レイアウトとナビゲーション（ExecPlan 008 U3）。画面の幅ごとの見え方はブラウザのテストで確かめる

// 詳細の画面のテストが、本物のクライアント・案件・エンジニアの行を作る（ExecPlan 011 U2・U3・U7）
uses(RefreshDatabase::class);

/** ナビゲーションの数（狭い画面のタブと、広い画面の列） */
const NAVIGATION_COUNT = 2;

function pageHtml(UserRole $role, string $path): string
{
    return (string) actingAs(User::factory()->makeOne(['role' => $role]))->get($path)->assertOk()->getContent();
}

/**
 * HTML の中のナビゲーションごとの項目（表示名・行き先のパス・aria-current の値。無ければ空文字）
 *
 * @return list<list<array{string, string, string}>>
 */
function navigations(string $html): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);

    $navigations = [];
    foreach ($document->getElementsByTagName('nav') as $nav) {
        $items = [];
        foreach ($nav->getElementsByTagName('a') as $link) {
            $items[] = [trim($link->textContent), (string) parse_url($link->getAttribute('href'), PHP_URL_PATH), $link->getAttribute('aria-current')];
        }
        $navigations[] = $items;
    }

    return $navigations;
}

// ロールごとの項目（表示名・パス）。Navigation から作らず、設計書（ui-and-screen-design.md「5.1」「5.2」）から直に書く
const AGENT_ITEMS = [['ダッシュボード', '/agent'], ['クライアント', '/agent/clients'], ['エンジニア', '/agent/engineers']];
const ENGINEER_ITEMS = [['ホーム', '/engineer'], ['稼働', '/engineer/work-records'], ['契約', '/engineer/contracts'], ['プロフィール', '/engineer/profile']];

// 開けるロールは、ルートの表（RouteAccess）から作らず直に書く。表とルートの制限の両方を間違えたときに気づくため
dataset('destinations', [
    'agent.clients.index' => ['/agent/clients', 'agent.clients.index', [UserRole::Owner, UserRole::Agent]],
    'agent.engineers.index' => ['/agent/engineers', 'agent.engineers.index', [UserRole::Owner, UserRole::Agent]],
    'engineer.work-records.index' => ['/engineer/work-records', 'engineer.work-records.index', [UserRole::Engineer]],
    'engineer.contracts.index' => ['/engineer/contracts', 'engineer.contracts.index', [UserRole::Engineer]],
    'engineer.profile.index' => ['/engineer/profile', 'engineer.profile.index', [UserRole::Engineer]],
]);

test('行き先の画面は、決めたロールだけが開ける', function (string $path, string $name, array $allowed, UserRole $role) {
    expect(route($name, absolute: false))->toBe($path);

    actingAs(User::factory()->makeOne(['role' => $role]))->get($path)
        ->assertStatus(in_array($role, $allowed, true) ? 200 : 403);
})->with('destinations')->with(UserRole::cases());

test('行き先の画面を未ログインで開くと、ログイン画面へ送られる', function (string $path) {
    get($path)->assertRedirect('/login');
})->with('destinations');

test('全項目を順に開くと、どの画面にも同じ項目が決めた順に並び、その画面の項目にだけ aria-current が付く', function (UserRole $role, array $items) {
    /** @var list<array{string, string}> $items */
    foreach ($items as [, $path]) {
        $expected = array_map(fn (array $item): array => [...$item, $item[1] === $path ? 'page' : ''], $items);

        expect(navigations(pageHtml($role, $path)))->toBe(array_fill(0, NAVIGATION_COUNT, $expected));
    }
})->with([
    'オーナー' => [UserRole::Owner, AGENT_ITEMS],
    'エージェント' => [UserRole::Agent, AGENT_ITEMS],
    'エンジニア' => [UserRole::Engineer, ENGINEER_ITEMS],
]);

test('クライアント担当者の画面には、ナビゲーションの要素が無い', function () {
    $html = pageHtml(UserRole::ClientContact, '/client');

    expect($html)->toContain('ログアウト')
        ->and($html)->not->toContain('<nav')
        ->and($html)->not->toContain('role="navigation"');
});

// 詳細・登録・編集の画面（ExecPlan 011 U2 で、仮のルートを本物のルートに置き換えた。U3 で案件、U4 で契約の画面、U5 で条件の変更と途中終了の画面、U6 で登録内容の修正の画面を足した）
test('詳細の画面でも、親の項目にだけ aria-current が付く', function (string $name, Closure $parameters, UserRole $role) {
    /** @var Closure(): (Model|array<never>) $parameters */
    $path = route($name, $parameters(), absolute: false);

    expect(navigations(pageHtml($role, $path)))->toBe(array_fill(0, NAVIGATION_COUNT, [
        ['ダッシュボード', '/agent', ''],
        ['クライアント', '/agent/clients', 'page'],
        ['エンジニア', '/agent/engineers', ''],
    ]));
})->with([
    'クライアントの詳細' => ['agent.clients.show', fn (): Client => Client::factory()->createOne()],
    'クライアントの登録' => ['agent.clients.create', fn (): array => []],
    'クライアントの編集' => ['agent.clients.edit', fn (): Client => Client::factory()->createOne()],
    '案件の登録' => ['agent.clients.projects.create', fn (): Client => Client::factory()->createOne()],
    '案件の詳細' => ['agent.clients.projects.show', fn (): Project => Project::factory()->createOne()],
    '案件の編集' => ['agent.clients.projects.edit', fn (): Project => Project::factory()->createOne()],
    '契約の登録' => ['agent.clients.contracts.create', fn (): Project => Project::factory()->createOne()],
    '契約の詳細' => ['agent.clients.contracts.show', fn (): Contract => Contract::factory()->createOne()],
    '契約の登録内容の修正' => ['agent.clients.contracts.edit', fn (): Contract => Contract::factory()->createOne()],
    '契約の条件の変更' => ['agent.clients.contracts.terms.edit', fn (): Contract => Contract::factory()->createOne()],
    '契約の途中終了' => ['agent.clients.contracts.early-end.edit', fn (): Contract => Contract::factory()->createOne()],
])->with([UserRole::Owner, UserRole::Agent]);

// エンジニアと見込みエンジニアの詳細（ExecPlan 011 U7）
test('エンジニアと見込みエンジニアの詳細の画面では、「エンジニア」の項目にだけ aria-current が付く', function (string $name, Closure $parameters, UserRole $role) {
    /** @var Closure(): Model $parameters */
    $path = route($name, $parameters(), absolute: false);

    expect(navigations(pageHtml($role, $path)))->toBe(array_fill(0, NAVIGATION_COUNT, [
        ['ダッシュボード', '/agent', ''],
        ['クライアント', '/agent/clients', ''],
        ['エンジニア', '/agent/engineers', 'page'],
    ]));
})->with([
    'エンジニアの詳細' => ['agent.engineers.show', fn (): Engineer => Engineer::factory()->createOne()],
    '見込みエンジニアの詳細' => ['agent.engineers.leads.show', fn (): EngineerLead => EngineerLead::factory()->createOne()],
])->with([UserRole::Owner, UserRole::Agent]);

// エンジニア本人の契約の詳細（ExecPlan 011 U8）
test('本人の契約の詳細の画面では、「契約」の項目にだけ aria-current が付く', function () {
    $engineer = Engineer::factory()->createOne();
    $contract = Contract::factory()->for($engineer)->createOne();

    $html = (string) actingAs($engineer->user()->sole())->get(route('engineer.contracts.show', $contract))->assertOk()->getContent();

    expect(navigations($html))->toBe(array_fill(0, NAVIGATION_COUNT, [
        ['ホーム', '/engineer', ''],
        ['稼働', '/engineer/work-records', ''],
        ['契約', '/engineer/contracts', 'page'],
        ['プロフィール', '/engineer/profile', ''],
    ]));
});

// スキルシートの登録と編集（ExecPlan 018 U1・U2）
test('スキルシートの登録と編集の画面では、「プロフィール」の項目にだけ aria-current が付く', function (string $name, bool $registered) {
    $engineer = Engineer::factory()->createOne();
    if ($registered) {
        SkillSheet::factory()->for($engineer)->createOne();
    }
    $html = (string) actingAs($engineer->user()->sole())->get(route($name))->assertOk()->getContent();

    expect(navigations($html))->toBe(array_fill(0, NAVIGATION_COUNT, [
        ['ホーム', '/engineer', ''],
        ['稼働', '/engineer/work-records', ''],
        ['契約', '/engineer/contracts', ''],
        ['プロフィール', '/engineer/profile', 'page'],
    ]));
})->with([
    '登録' => ['engineer.profile.create', false],
    '編集' => ['engineer.profile.edit', true],
]);

test('今の項目は、ルート名の一致か、.index を除いた接頭辞で決まる', function (string $item, ?string $current, bool $expected) {
    expect(Navigation::isCurrent($item, $current))->toBe($expected);
})->with([
    '一致' => ['engineer.profile', 'engineer.profile', true],
    '.index の項目の下' => ['agent.clients.index', 'agent.clients.show', true],
    '.index の項目と前方だけ同じ名前' => ['agent.clients.index', 'agent.clients-archive.index', false],
    '.index で終わらない項目は一致だけ' => ['engineer.profile', 'engineer.profile.edit', false],
    '名前の無いルート' => ['agent.clients.index', null, false],
]);

test('ヘッダーに、アプリ名・利用者の名前・ログアウトが、エスケープされて1回ずつ出る', function () {
    config(['app.name' => '<b>アプリ</b>']);
    $user = User::factory()->engineer()->makeOne(['name' => '<b>"名前" & 記号</b>']);

    $html = (string) actingAs($user)->get('/engineer')->assertOk()->getContent();

    expect(preg_match('#<header.*?</header>#s', $html, $matches))->toBe(1);
    $header = $matches[0] ?? '';
    expect(substr_count($header, e('<b>アプリ</b>')))->toBe(1)
        ->and(substr_count($header, e('<b>"名前" & 記号</b>')))->toBe(1)
        ->and(substr_count($html, 'ログアウト'))->toBe(1)
        ->and($header)->toContain('ログアウト')
        ->and($html)->not->toContain('<b>');
});

// Livewire 4 は、全画面のコンポーネントを既定のレイアウト layouts::app へ @component の形で入れる（title は無いことがある）
test('共通レイアウトは、Livewire が使う @component の形でも、title あり・無しのどちらでも描ける', function (array $data, string $title) {
    config(['app.name' => 'アプリ名']);
    actingAs(User::factory()->agent()->makeOne());

    $html = Blade::render("@component('layouts::app', \$data)\n<main>本文</main>\n@endcomponent", ['data' => $data]);

    expect($html)->toContain("<title>{$title}</title>")
        ->and(substr_count($html, '<main>本文</main>'))->toBe(1)
        ->and(navigations($html))->toHaveCount(NAVIGATION_COUNT);
})->with([
    'title あり' => [['title' => '画面の名前'], '画面の名前'],
    'title 無し' => [[], 'アプリ名'],
]);
