<?php

use App\Enums\UserRole;
use App\Http\Middleware\EnsureUserHasRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\RouteAccess;
use Tests\Support\SessionClient;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

// 画面をブラウザに残させない指定（Cache-Control: no-store。ExecPlan 027 U2。ui-and-screen-design.md「5.4」）。
// ログアウトの後の「戻る」は tests/Browser/SharedDeviceJourneyTest.php が見る

uses(RefreshDatabase::class);

/** 画面の応答の Cache-Control */
const NO_STORE = 'no-store, private';

test('ログイン画面・再設定リンクの画面と、4ロールそれぞれの入口は、ブラウザに残させない', function (?UserRole $role, string $path) {
    if ($role !== null) {
        actingAs(User::factory()->createOne(['role' => $role]));
    }

    get($path)->assertOk()->assertHeader('Cache-Control', NO_STORE);
})->with([
    'ログイン画面' => [null, '/login'],
    '最初のオーナーを作る画面' => [null, '/first-owner'],
    '再設定リンクを頼む画面' => [null, '/forgot-password'],
    '再設定リンクの画面' => [null, '/reset-password/x'],
    'オーナーの入口' => [UserRole::Owner, '/agent'],
    'エージェントの入口' => [UserRole::Agent, '/agent'],
    'エンジニアの入口' => [UserRole::Engineer, '/engineer'],
    'クライアント担当者の入口' => [UserRole::ClientContact, '/client'],
]);

test('ルートの表で、未ログイン用・ログイン用・ロール用の GET のルートすべてに、残させない指定がかかっている', function () {
    expect(RouteAccess::storableViolations())->toBe([]);
});

test('残させない指定の無いルートを足すと、違反として報告される', function (Closure $arrange, RouteAccess $row, bool $violates) {
    $arrange();

    $violations = RouteAccess::storableViolations(table: [...RouteAccess::table(), 'GET|HEAD /extra' => $row]);

    expect($violations)->toBe($violates
        ? ['GET|HEAD /extra: ブラウザに残させない指定（cache.headers の no_store と private）がかかっていない（routes/web.php の guest か auth のグループの中に置く）']
        : []);
})->with([
    '未ログイン用' => [fn () => Route::get('/extra', fn () => 'x')->middleware(['web', 'guest']), RouteAccess::guestOnly(), true],
    'ログイン用' => [fn () => Route::get('/extra', fn () => 'x')->middleware(['web', 'auth']), RouteAccess::authenticated(), true],
    'ロール用' => [
        fn () => Route::get('/extra', fn () => 'x')->middleware(['web', 'auth', EnsureUserHasRole::any(UserRole::Agent)]),
        RouteAccess::roles(UserRole::Agent),
        true,
    ],
    '別の指定だけ' => [fn () => Route::get('/extra', fn () => 'x')->middleware(['web', 'auth', 'cache.headers:private;max_age=60']), RouteAccess::authenticated(), true],
    'private が無い' => [fn () => Route::get('/extra', fn () => 'x')->middleware(['web', 'auth', 'cache.headers:no_store']), RouteAccess::authenticated(), true],
    'グループの指定を外した' => [
        fn () => Route::middleware(['web', 'auth', 'cache.headers:no_store;private'])->group(function () {
            Route::get('/extra', fn () => 'x')->withoutMiddleware('cache.headers:no_store;private');
        }),
        RouteAccess::authenticated(),
        true,
    ],
    '指定がある（対照）' => [fn () => Route::get('/extra', fn () => 'x')->middleware(['web', 'auth', 'cache.headers:no_store;private']), RouteAccess::authenticated(), false],
    '公開（対象外）' => [fn () => Route::get('/extra', fn () => 'x'), RouteAccess::public('テストの行'), false],
]);

// 画面のグループと同じミドルウェアの中で、応答が自分で付けた Cache-Control がどうなるか。download() は、渡したヘッダーに private があっても
// public に変えてしまう（BinaryFileResponse の既定）
test('ファイルの取り出しの応答も private と no-store になり、中身とファイル名は変わらない', function (Closure $respond) {
    $middleware = Route::getRoutes()->getByName('home')?->gatherMiddleware() ?? throw new RuntimeException('home のルートが無い');
    Route::get('/extra-file', $respond)->middleware(array_values(array_filter($middleware, 'is_string')));
    actingAs(User::factory()->owner()->createOne());

    $response = get('/extra-file')->assertOk()->assertDownload('artisan.txt')->assertHeader('Cache-Control', NO_STORE);

    expect($response->streamedContent())->toBe(file_get_contents(base_path('artisan')));
})->with([
    'download()' => [fn (): Response => response()->download(base_path('artisan'), 'artisan.txt')],
    'download() に private と no-store を渡す' => [fn (): Response => response()->download(base_path('artisan'), 'artisan.txt', ['Cache-Control' => 'private, no-store'])],
    'streamDownload()' => [fn (): Response => response()->streamDownload(function (): void {
        readfile(base_path('artisan'));
    }, 'artisan.txt')],
    'streamDownload() に private と no-store を渡す' => [fn (): Response => response()->streamDownload(function (): void {
        readfile(base_path('artisan'));
    }, 'artisan.txt', ['Cache-Control' => 'private, no-store'])],
]);

test('ログインの失敗で戻されたログイン画面は、残させない指定が付いても、メールアドレスの残りと誤りの文が出る', function () {
    $client = new SessionClient;
    $client->post('/login', ['email' => 'yamada@example.com', 'password' => 'wrong-password'])->assertRedirect(route('login'));

    $client->get('/login')->assertOk()
        ->assertHeader('Cache-Control', NO_STORE)
        ->assertSee('value="yamada@example.com"', false)
        ->assertSee('メールアドレスかパスワードが正しくありません。');
});

test('入力の誤りで戻された画面は、残させない指定が付いても、入力の残りと誤りの文が出る', function () {
    User::factory()->agent()->createOne(['email' => 'agent@example.com']);
    $client = new SessionClient;
    $client->post('/login', ['email' => 'agent@example.com', 'password' => 'password'])->assertRedirect(route('home'));
    $client->get('/agent/clients/create')->assertOk();

    $name = str_repeat('架', 256);
    $client->post('/agent/clients', ['name' => $name])->assertRedirect('/agent/clients/create');

    $client->get('/agent/clients/create')->assertOk()
        ->assertHeader('Cache-Control', NO_STORE)
        ->assertSee("value=\"{$name}\"", false)
        ->assertSee('role="alert"', false);
});
