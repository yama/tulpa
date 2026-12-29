<?php

use App\Enums\ContractPartyType;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\User;
use App\Models\WorkRecord;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\PageHeading;
use Tests\Support\ProductionBoot;
use Tests\Support\SessionClient;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\withHeaders;

// エラーの画面（ExecPlan 027 U3。ui-and-screen-design.md「5.4」）。403 は ScreenTest と LoginTest、ブラウザでの見え方と復帰は
// tests/Browser/ErrorScreenJourneyTest.php が見る

uses(RefreshDatabase::class);

beforeEach(fn () => config(['app.debug' => false]));

/** 状態の番号と見出し */
const ERROR_SCREENS = [
    404 => 'ページが見つかりません',
    413 => '送った内容が大きすぎます',
    419 => 'ページの有効期限が切れました',
    429 => 'アクセスが多すぎます',
    500 => 'サーバーのエラー',
    503 => 'ただいま利用できません',
];

/** 例外の文に入れて、画面に出ないことを見る語 */
const ERROR_SCREEN_SECRET = 'SQLSTATE の内部の文';

/** ログインしている人の氏名。どのエラーの画面にも出ない */
const ERROR_SCREEN_USER = '山田 花子';

/**
 * 日本語の見出しと最初の画面へのリンクがあり、例外の文・クラス名・ファイルのパス・氏名が無い
 *
 * @param  TestResponse<Response>  $response
 */
function assertErrorScreen(TestResponse $response, int $status): void
{
    $response->assertStatus($status)
        ->assertSee('<title>'.ERROR_SCREENS[$status].'</title>', false)
        ->assertSee('<a href="'.url('/').'" class="link">最初の画面へ戻る</a>', false);
    $html = (string) $response->getContent();
    PageHeading::assertOne($html, ERROR_SCREENS[$status]);

    foreach ([ERROR_SCREEN_SECRET, ERROR_SCREEN_USER, 'Exception', 'vendor/', base_path(), '.php'] as $hidden) {
        expect($html)->not->toContain($hidden);
    }
}

/**
 * セッションのクッキーだけでつなぐ、ログインしたエンジニア
 */
function errorScreenClient(): SessionClient
{
    User::factory()->engineer()->createOne(['name' => ERROR_SCREEN_USER, 'email' => 'yamada@example.com']);
    $client = new SessionClient;
    $client->post('/login', ['email' => 'yamada@example.com', 'password' => 'password'])->assertRedirect(route('home'));

    return $client;
}

/**
 * DB につながらない状態にして、処理を実行する
 *
 * @template T
 *
 * @param  Closure(): T  $callback
 * @return T
 */
function withoutDatabase(Closure $callback): mixed
{
    $default = config()->string('database.default');
    config([
        // 何も待ち受けていないポート
        'database.connections.unreachable' => [...config()->array("database.connections.{$default}"), 'host' => '127.0.0.1', 'port' => '1'],
        'database.default' => 'unreachable',
    ]);
    try {
        return $callback();
    } finally {
        config(['database.default' => $default]);
    }
}

test('存在しない URL は 404 の画面になる', function () {
    actingAs(User::factory()->engineer()->createOne(['name' => ERROR_SCREEN_USER]));

    assertErrorScreen(get('/engineer/xxx'), 404);
});

test('CSRF の検査に通らない送信は 419 の画面になり、直前の操作が保存されていないことがあると出る', function () {
    // CSRF の検査は、テストの環境では働かない
    $response = ProductionBoot::run(fn () => (new SessionClient)->post('/login', ['email' => 'yamada@example.com', 'password' => 'password']));

    assertErrorScreen($response, 419);
    $response->assertSee('直前の操作は、保存されていないことがあります。');
});

test('制限を超えた要求は 429 の画面になり、待つ秒数のヘッダーは残る', function () {
    Route::get('/extra', fn () => 'x')->middleware(['web', 'throttle:1,1']);
    get('/extra')->assertOk();

    $response = get('/extra');

    assertErrorScreen($response, 429);
    $response->assertHeader('Retry-After');
});

test('処理中の例外は 500 の画面になり、直前の操作が保存されていないことがあると出る', function () {
    Route::get('/extra', fn () => throw new RuntimeException(ERROR_SCREEN_SECRET))->middleware(['web', 'auth']);

    $response = errorScreenClient()->get('/extra');

    assertErrorScreen($response, 500);
    $response->assertSee('直前の操作は、保存されていないことがあります。');
});

test('メンテナンス中は 503 の画面になり、待つ秒数のヘッダーは残る', function () {
    // 動いている開発環境を止めないよう、メンテナンス中の印をファイルでなくメモリに置く
    config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'array']);
    app()->maintenanceMode()->activate(['retry' => 60]);

    $response = get('/login');

    assertErrorScreen($response, 503);
    $response->assertHeader('Retry-After', '60');
});

test('どのエラーの画面も、ログインしている人の要求でも、DB を読みに行かない', function (int $status) {
    Route::get('/extra', fn () => abort($status, ERROR_SCREEN_SECRET))->middleware('web');
    $client = errorScreenClient();
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    assertErrorScreen($client->get('/extra'), $status);

    expect($queries)->toBe([]);
})->with(array_keys(ERROR_SCREENS));

test('DB につながらず、ログインしている人を読めないときも、500 の画面が出る', function () {
    $client = errorScreenClient();

    $response = withoutDatabase(fn () => $client->get('/engineer'));

    assertErrorScreen($response, 500);
    expect($response->exception)->toBeInstanceOf(QueryException::class);
});

test('DB につながらず、DB に置いたセッションを始められないときも、500 の画面が出る', function () {
    config(['session.driver' => 'database']);
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');

    $response = withoutDatabase(fn () => get('/login'));

    assertErrorScreen($response, 500);
    expect($response->exception)->toBeInstanceOf(QueryException::class);
});

test('他人の契約と、存在しない契約は、同じ本文の 404 の画面になる', function () {
    $other = Contract::factory()->createOne(['contract_party_type' => ContractPartyType::AgentEngineer]);
    $client = errorScreenClient();

    $existing = $client->get("/engineer/contracts/{$other->id}");
    // Livewire は、同じプロセスの2つ目の画面に自分の CSS を出さない。別々の要求と同じ状態に戻す
    Livewire::flushState();
    $missing = $client->get('/engineer/contracts/'.($other->id + 1000));

    assertErrorScreen($existing, 404);
    expect($existing->getContent())->toBe($missing->getContent())
        ->and($missing->getStatusCode())->toBe(404);
});

test('ログインが切れた後に、開いたままのホームから作業開始を送ると、記録は増えず、ログインへ進める', function (?string $secFetchSite) {
    $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['email' => 'yamada@example.com']))->createOne();
    $contract = Contract::factory()->for($engineer)->createOne(['contract_party_type' => ContractPartyType::AgentEngineer]);
    $client = new SessionClient;
    $client->post('/login', ['email' => 'yamada@example.com', 'password' => 'password']);
    preg_match('/name="_token" value="([^"]+)"/', (string) $client->get('/engineer')->assertOk()->getContent(), $token);
    app('session.store')->getHandler()->destroy($client->sessionId());
    withHeaders($secFetchSite === null ? [] : ['Sec-Fetch-Site' => $secFetchSite]);

    $response = ProductionBoot::run(fn () => $client->post("/engineer/contracts/{$contract->id}/work-start", ['_token' => $token[1] ?? '']));

    if ($secFetchSite === null) {
        assertErrorScreen($response, 419);
        // 「最初の画面へ戻る」の行き先
        $client->get('/')->assertRedirect(route('login'));
    } else {
        $response->assertRedirect(route('login'));
    }
    expect(WorkRecord::query()->count())->toBe(0);
})->with([
    '同じサイトからの送信と分かるブラウザ' => ['same-origin'],
    '送信元のヘッダーを送らない環境' => [null],
]);

test('「プロフィール」に、iPhone と Android のホーム画面に追加する手順がある。ホームには出ない', function () {
    config(['app.name' => '架空エージェント']);
    actingAs(User::factory()->engineer()->createOne());

    get('/engineer/profile')->assertOk()
        ->assertSee('スマホのホーム画面に架空エージェントのアイコンを置くと')
        ->assertSee('iPhone: Safari でこの画面を開き、共有のボタンを押して「ホーム画面に追加」を選びます。')
        ->assertSee('Android: Chrome でこの画面を開き、右上のメニューから「ホーム画面に追加」を選びます。')
        ->assertSee('もう一度ログインが要ることがあります。')
        ->assertSee('href="'.route('engineer.profile.create').'"', false);
    get('/engineer')->assertOk()->assertDontSee('ホーム画面');
});
