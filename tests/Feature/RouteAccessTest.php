<?php

use App\Enums\UserRole;
use App\Http\Middleware\EnsureContactIsActive;
use App\Http\Middleware\EnsureUserHasRole;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\RouteCollection;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\Support\RouteAccess;

// 全ルートと「誰が開けるか」の表の照合（ExecPlan 007 U2）。表は tests/Support/RouteAccess.php

/** 無効の人を止める判定がかかっていないときの違反の文（ExecPlan 024 U3、032 U1） */
const ROUTE_ACCESS_NOT_STOPPED = 'ログインの要るルートだが、無効の人を止める判定（EnsureContactIsActive）がかかっていない（routes/web.php の auth のグループの中に置く）';

/** パスワードが変わった人のほかのログインを切る確認がかかっていないときの違反の文（ExecPlan 026 U1） */
const ROUTE_ACCESS_SESSION_KEPT = 'ログインが要るが、パスワードが変わった人のほかのログインを切る確認（auth.session）がかかっていない（routes/web.php の auth のグループの中に置く）';

test('実際の全ルートが、ルートの表と一致する', function () {
    expect(RouteAccess::violations())->toBe([]);
});

test('ルートの表に、使わない storage/{path} のルートが無い（local ディスクの serve を切った）', function () {
    $storage = array_filter(array_keys(RouteAccess::table()), fn (string $key): bool => str_contains($key, '/storage/'));

    expect($storage)->toBe([])
        ->and(config('filesystems.disks.local.serve'))->toBeFalse();
});

test('APP_DEBUG が無効なら、表の Livewire のスクリプトは livewire.min.js で、livewire.js は無い', function () {
    config(['app.debug' => false]);
    $keys = array_keys(RouteAccess::table());

    expect($keys)->toContain('GET|HEAD '.RouteAccess::LIVEWIRE_PREFIX.'/livewire.min.js')
        ->and($keys)->not->toContain('GET|HEAD '.RouteAccess::LIVEWIRE_PREFIX.'/livewire.js');
});

test('Livewire の内部のルートは、接頭辞を揃えた URI で表と照合する', function () {
    $update = Route::getRoutes()->getByName('default-livewire.update') ?? throw new RuntimeException('Livewire の更新のルートが無い');

    expect($update->uri())->toStartWith('livewire-')
        ->and($update->uri())->not->toStartWith('livewire-*')
        ->and(RouteAccess::key($update))->toBe('POST '.RouteAccess::LIVEWIRE_PREFIX.'/update');
});

test('ルートを足すと、表と違うところが違反として報告される', function (Closure $arrange, array $rows, array $expected) {
    /** @var array<string, RouteAccess> $rows */
    $arrange();

    expect(RouteAccess::violations(table: [...RouteAccess::table(), ...$rows]))->toBe($expected);
})->with([
    '表に無い GET' => [
        fn () => Route::get('/extra', fn () => 'x')->middleware(['web', 'auth', 'auth.session', EnsureUserHasRole::any(UserRole::Agent)]),
        [],
        ['GET|HEAD /extra: 表に無い（tests/Support/RouteAccess.php に誰が開けるかの行を足す）'],
    ],
    '表に無い、名前もミドルウェアも無い PUT' => [
        fn () => Route::put('/extra', fn () => 'x'),
        [],
        ['PUT /extra: 表に無い（tests/Support/RouteAccess.php に誰が開けるかの行を足す）'],
    ],
    '表にあって実物に無い' => [
        fn () => null,
        ['GET|HEAD /missing' => RouteAccess::roles(UserRole::Agent)],
        ['GET|HEAD /missing: 表にあるが、ルートが無い'],
    ],
    'auth が無い' => [
        fn () => Route::get('/extra', fn () => 'x')->middleware(['web', EnsureUserHasRole::any(UserRole::Agent)]),
        ['GET|HEAD /extra' => RouteAccess::roles(UserRole::Agent)],
        ['GET|HEAD /extra: auth がかかっていない'],
    ],
    'ロールの制限が無い' => [
        fn () => Route::get('/extra', fn () => 'x')->middleware(['web', 'auth', 'auth.session', EnsureContactIsActive::class]),
        ['GET|HEAD /extra' => RouteAccess::roles(UserRole::Agent)],
        ['GET|HEAD /extra: ロールの制限（EnsureUserHasRole）がかかっていない'],
    ],
    'ロールが表と違う' => [
        fn () => Route::get('/extra', fn () => 'x')->middleware(['web', 'auth', 'auth.session', EnsureContactIsActive::class, EnsureUserHasRole::any(UserRole::Engineer)]),
        ['GET|HEAD /extra' => RouteAccess::roles(UserRole::Agent)],
        ['GET|HEAD /extra: ロールが表と違う（表: agent、ルート: engineer）'],
    ],
    'ロールが表より1つ少ない' => [
        fn () => Route::get('/extra', fn () => 'x')->middleware(['web', 'auth', 'auth.session', EnsureContactIsActive::class, EnsureUserHasRole::any(UserRole::Agent)]),
        ['GET|HEAD /extra' => RouteAccess::roles(UserRole::Agent, UserRole::Owner)],
        ['GET|HEAD /extra: ロールが表と違う（表: agent,owner、ルート: agent）'],
    ],
    'ロールの制限が2つ' => [
        fn () => Route::middleware(['web', 'auth', 'auth.session', EnsureContactIsActive::class, EnsureUserHasRole::any(UserRole::Agent)])->group(function () {
            Route::get('/extra', fn () => 'x')->middleware(EnsureUserHasRole::any(UserRole::Engineer));
        }),
        ['GET|HEAD /extra' => RouteAccess::roles(UserRole::Agent)],
        ['GET|HEAD /extra: ロールの制限が2つ以上かかっている（1つにまとめる）'],
    ],
    'withoutMiddleware でロールの制限を外した' => [
        fn () => Route::middleware(['web', 'auth', 'auth.session', EnsureContactIsActive::class, EnsureUserHasRole::any(UserRole::Agent)])->group(function () {
            Route::get('/extra', fn () => 'x')->withoutMiddleware(EnsureUserHasRole::any(UserRole::Agent));
        }),
        ['GET|HEAD /extra' => RouteAccess::roles(UserRole::Agent)],
        ['GET|HEAD /extra: ロールの制限（EnsureUserHasRole）がかかっていない'],
    ],
    'withoutMiddleware で auth を外した' => [
        fn () => Route::middleware(['web', 'auth', 'auth.session', EnsureContactIsActive::class, EnsureUserHasRole::any(UserRole::Agent)])->group(function () {
            Route::get('/extra', fn () => 'x')->withoutMiddleware('auth');
        }),
        ['GET|HEAD /extra' => RouteAccess::roles(UserRole::Agent)],
        ['GET|HEAD /extra: auth がかかっていない'],
    ],
    '公開の行なのに auth がある' => [
        fn () => Route::get('/extra', fn () => 'x')->middleware(['web', 'auth', 'auth.session']),
        ['GET|HEAD /extra' => RouteAccess::public('テストの行')],
        ['GET|HEAD /extra: 表では公開だが、auth・guest・ロールの制限のどれかがかかっている'],
    ],
    'ログインだけの行なのに auth が無い' => [
        fn () => Route::get('/extra', fn () => 'x')->middleware('web'),
        ['GET|HEAD /extra' => RouteAccess::authenticated()],
        ['GET|HEAD /extra: auth がかかっていない'],
    ],
    'クライアント担当者のロールの行なのに、無効の人を止める判定が無い' => [
        fn () => Route::get('/extra', fn () => 'x')->middleware(['web', 'auth', 'auth.session', EnsureUserHasRole::any(UserRole::ClientContact)]),
        ['GET|HEAD /extra' => RouteAccess::roles(UserRole::ClientContact)],
        ['GET|HEAD /extra: '.ROUTE_ACCESS_NOT_STOPPED],
    ],
    'クライアント担当者とほかのロールの行なのに、無効の人を止める判定が無い' => [
        fn () => Route::post('/extra', fn () => 'x')->middleware(['web', 'auth', 'auth.session', EnsureUserHasRole::any(UserRole::Agent, UserRole::ClientContact)]),
        ['POST /extra' => RouteAccess::roles(UserRole::Agent, UserRole::ClientContact)],
        ['POST /extra: '.ROUTE_ACCESS_NOT_STOPPED],
    ],
    'エージェントとオーナーの行なのに、無効の人を止める判定が無い' => [
        fn () => Route::get('/extra', fn () => 'x')->middleware(['web', 'auth', 'auth.session', EnsureUserHasRole::any(UserRole::Agent, UserRole::Owner)]),
        ['GET|HEAD /extra' => RouteAccess::roles(UserRole::Agent, UserRole::Owner)],
        ['GET|HEAD /extra: '.ROUTE_ACCESS_NOT_STOPPED],
    ],
    'エージェントだけの行なのに、無効の人を止める判定が無い' => [
        fn () => Route::get('/extra', fn () => 'x')->middleware(['web', 'auth', 'auth.session', EnsureUserHasRole::any(UserRole::Agent)]),
        ['GET|HEAD /extra' => RouteAccess::roles(UserRole::Agent)],
        ['GET|HEAD /extra: '.ROUTE_ACCESS_NOT_STOPPED],
    ],
    'オーナーだけの行なのに、無効の人を止める判定が無い' => [
        fn () => Route::delete('/extra', fn () => 'x')->middleware(['web', 'auth', 'auth.session', EnsureUserHasRole::any(UserRole::Owner)]),
        ['DELETE /extra' => RouteAccess::roles(UserRole::Owner)],
        ['DELETE /extra: '.ROUTE_ACCESS_NOT_STOPPED],
    ],
    'エンジニアの行なのに、無効の人を止める判定が無い' => [
        fn () => Route::get('/extra', fn () => 'x')->middleware(['web', 'auth', 'auth.session', EnsureUserHasRole::any(UserRole::Engineer)]),
        ['GET|HEAD /extra' => RouteAccess::roles(UserRole::Engineer)],
        ['GET|HEAD /extra: '.ROUTE_ACCESS_NOT_STOPPED],
    ],
    'ログインだけの行なのに、無効の人を止める判定が無い' => [
        fn () => Route::get('/extra', fn () => 'x')->middleware(['web', 'auth', 'auth.session']),
        ['GET|HEAD /extra' => RouteAccess::authenticated()],
        ['GET|HEAD /extra: '.ROUTE_ACCESS_NOT_STOPPED],
    ],
    'withoutMiddleware で、無効の人を止める判定を外した' => [
        fn () => Route::middleware(['web', 'auth', 'auth.session', EnsureContactIsActive::class])->group(function () {
            Route::get('/extra', fn () => 'x')->withoutMiddleware(EnsureContactIsActive::class);
        }),
        ['GET|HEAD /extra' => RouteAccess::authenticated()],
        ['GET|HEAD /extra: '.ROUTE_ACCESS_NOT_STOPPED],
    ],
    'ロールの行なのに、ほかのログインを切る確認が無い' => [
        fn () => Route::get('/extra', fn () => 'x')->middleware(['web', 'auth', EnsureContactIsActive::class, EnsureUserHasRole::any(UserRole::Agent)]),
        ['GET|HEAD /extra' => RouteAccess::roles(UserRole::Agent)],
        ['GET|HEAD /extra: '.ROUTE_ACCESS_SESSION_KEPT],
    ],
    'ログインだけの行なのに、ほかのログインを切る確認が無い POST' => [
        fn () => Route::post('/extra', fn () => 'x')->middleware(['web', 'auth', EnsureContactIsActive::class]),
        ['POST /extra' => RouteAccess::authenticated()],
        ['POST /extra: '.ROUTE_ACCESS_SESSION_KEPT],
    ],
    'withoutMiddleware で、ほかのログインを切る確認を外した' => [
        fn () => Route::middleware(['web', 'auth', 'auth.session', EnsureContactIsActive::class, EnsureUserHasRole::any(UserRole::Owner)])->group(function () {
            Route::get('/extra', fn () => 'x')->withoutMiddleware('auth.session');
        }),
        ['GET|HEAD /extra' => RouteAccess::roles(UserRole::Owner)],
        ['GET|HEAD /extra: '.ROUTE_ACCESS_SESSION_KEPT],
    ],
    '未ログインだけの行なのに guest が無い' => [
        fn () => Route::get('/extra', fn () => 'x')->middleware('web'),
        ['GET|HEAD /extra' => RouteAccess::guestOnly()],
        ['GET|HEAD /extra: 表では未ログインだけだが、guest がかかっていない'],
    ],
    'withoutMiddleware で CSRF の検査を外したアプリの POST' => [
        fn () => Route::post('/extra', fn () => 'x')
            ->middleware(['web', 'auth', 'auth.session', EnsureContactIsActive::class, EnsureUserHasRole::any(UserRole::Agent)])
            ->withoutMiddleware(PreventRequestForgery::class),
        ['POST /extra' => RouteAccess::roles(UserRole::Agent)],
        ['POST /extra: 読み取り以外のメソッドに CSRF の検査（PreventRequestForgery）がかかっていない'],
    ],
    'web の無い公開の POST' => [
        fn () => Route::post('/extra', fn () => 'x'),
        ['POST /extra' => RouteAccess::public('テストの行')],
        ['POST /extra: 読み取り以外のメソッドに CSRF の検査（PreventRequestForgery）がかかっていない'],
    ],
    'GET と POST を受けるルートの CSRF の無い POST' => [
        fn () => Route::match(['GET', 'POST'], '/extra', fn () => 'x'),
        ['GET|POST|HEAD /extra' => RouteAccess::public('テストの行')],
        ['GET|POST|HEAD /extra: 読み取り以外のメソッドに CSRF の検査（PreventRequestForgery）がかかっていない'],
    ],
]);

test('表どおりのルートを足しても、違反にならない（上の違反の対照）', function () {
    Route::middleware(['web', 'auth', 'auth.session', EnsureContactIsActive::class, EnsureUserHasRole::any(UserRole::Owner, UserRole::Agent)])->group(function () {
        Route::get('/extra', fn () => 'x');
        Route::post('/extra', fn () => 'x');
    });
    Route::get('/extra-auth', fn () => 'x')->middleware(['web', 'auth', 'auth.session', EnsureContactIsActive::class]);
    Route::get('/extra-contact', fn () => 'x')->middleware(['web', 'auth', 'auth.session', EnsureContactIsActive::class, EnsureUserHasRole::any(UserRole::ClientContact)]);
    Route::get('/extra-guest', fn () => 'x')->middleware(['web', 'guest']);

    expect(RouteAccess::violations(table: [
        ...RouteAccess::table(),
        'GET|HEAD /extra' => RouteAccess::roles(UserRole::Agent, UserRole::Owner),
        'POST /extra' => RouteAccess::roles(UserRole::Agent, UserRole::Owner),
        'GET|HEAD /extra-auth' => RouteAccess::authenticated(),
        'GET|HEAD /extra-contact' => RouteAccess::roles(UserRole::ClientContact),
        'GET|HEAD /extra-guest' => RouteAccess::guestOnly(),
    ]))->toBe([]);
});

test('ルーターから実物の入口を除くと、表にあって実物に無いものとして報告される', function () {
    $router = app('router');
    $routes = new RouteCollection;
    foreach ($router->getRoutes()->getRoutes() as $route) {
        if ($route->getName() !== 'agent.dashboard') {
            $routes->add($route);
        }
    }
    $router->setRoutes($routes);

    expect(RouteAccess::violations($router))->toBe(['GET|HEAD /agent: 表にあるが、ルートが無い']);
});

test('CSRF の検査の除外の一覧に1件でも足すと違反になる（既定は空）', function () {
    expect(app(PreventRequestForgery::class)->getExcludedPaths())->toBe([]);

    PreventRequestForgery::except(['webhook/*']);

    expect(RouteAccess::violations())->toBe(['CSRF の検査の除外の一覧が空でない: ["webhook/*"]']);
});

test('ロールの制限・無効の人を止める判定・ほかのログインを切る確認のどれかを Livewire の persistent middleware から外すと違反になる', function (string $class) {
    $original = Livewire::getPersistentMiddleware();
    Livewire::setPersistentMiddleware(array_values(array_filter($original, fn (mixed $middleware): bool => $middleware !== $class)));
    try {
        $violations = RouteAccess::violations();
    } finally {
        Livewire::setPersistentMiddleware($original);
    }

    expect($violations)->toBe(['Livewire の persistent middleware に '.$class.' が無い（Livewire の更新の通信で素通りする）']);
})->with([EnsureUserHasRole::class, EnsureContactIsActive::class, AuthenticateSession::class]);

test('公開の行には理由が要り、ロールの行にはロールが要る', function () {
    expect(fn () => RouteAccess::public(' '))->toThrow(LogicException::class)
        ->and(fn () => RouteAccess::roles())->toThrow(LogicException::class);
});

test('ほかのログインを切る確認と無効の人を止める判定は、この順に、auth より後、ロールの制限とルートのモデルの結び付けより先にかかる。ルートに書いた順によらない', function () {
    $router = app('router');
    Route::get('/extra', fn () => 'x')->name('extra')->middleware([SubstituteBindings::class, EnsureUserHasRole::any(UserRole::ClientContact), EnsureContactIsActive::class, 'auth.session', 'auth']);
    $routes = [...$router->getRoutes()->getRoutes()];
    $checked = 0;
    foreach ($routes as $route) {
        $order = array_values(array_intersect(
            array_map(fn (string $name): string => explode(':', $name, 2)[0], array_filter($router->gatherRouteMiddleware($route), 'is_string')),
            $expected = [Authenticate::class, AuthenticateSession::class, EnsureContactIsActive::class, EnsureUserHasRole::class, SubstituteBindings::class],
        ));
        if (in_array(EnsureContactIsActive::class, $order, true)) {
            $checked++;
            // 認証と2つの判定は、欠けずにそろう。ロールの制限とモデルの結び付けは、あるルートだけ
            expect($order)->toBe(array_values(array_intersect($expected, $order)), RouteAccess::key($route))
                ->and(array_slice($order, 0, 3))->toBe(array_slice($expected, 0, 3), RouteAccess::key($route));
        }
    }

    expect($checked)->toBeGreaterThan(50);
});

test('ロールの制限のあるルートでは、ロールの制限がルートのモデルの結び付けより先にかかる', function () {
    // 後だと、範囲外のロールに存在しない id は 404、存在する id は 403 を返し、id の有無が漏れる（access-control-and-roles.md「6.4」。
    // bootstrap/app.php のミドルウェアの優先順。ExecPlan 011 U2）
    $router = app('router');
    $checked = 0;
    $misordered = [];
    foreach ($router->getRoutes()->getRoutes() as $route) {
        $middleware = array_values(array_map(
            fn (string $name): string => explode(':', $name, 2)[0],
            array_filter($router->gatherRouteMiddleware($route), 'is_string'),
        ));
        $role = array_search(EnsureUserHasRole::class, $middleware, true);
        $bindings = array_search(SubstituteBindings::class, $middleware, true);
        if ($role === false || $bindings === false) {
            continue;
        }
        $checked++;
        if ($role > $bindings) {
            $misordered[] = RouteAccess::key($route);
        }
    }

    expect($checked)->toBeGreaterThan(0)
        ->and($misordered)->toBe([]);
});
