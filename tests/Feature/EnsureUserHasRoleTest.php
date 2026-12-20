<?php

use App\Enums\UserRole;
use App\Http\Middleware\EnsureUserHasRole;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\LivewireProbe;
use Tests\Support\RouteAccess;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;
use function Pest\Laravel\withoutExceptionHandling;

// ロールの制限と3つの入口（ExecPlan 007 U2）。入口ごとの期待は tests/Support/RouteAccess.php の表から作る

uses(RefreshDatabase::class);

dataset('roles', [
    'オーナー' => [UserRole::Owner, fn (UserFactory $factory): UserFactory => $factory->owner()],
    'エージェント' => [UserRole::Agent, fn (UserFactory $factory): UserFactory => $factory->agent()],
    'エンジニア' => [UserRole::Engineer, fn (UserFactory $factory): UserFactory => $factory->engineer()],
    'クライアント担当者' => [UserRole::ClientContact, fn (UserFactory $factory): UserFactory => $factory->clientContact()],
]);

// 入口はロールごとの homeRouteName() の重複を除いたもの（オーナーとエージェントは同じ入口）
dataset('entries', array_values(array_unique(array_map(fn (UserRole $role): string => $role->homeRouteName(), UserRole::cases()))));

test('入口が3つで、表ではエージェントとオーナー・エンジニア・クライアント担当者だけが開ける', function () {
    $entries = array_values(array_unique(array_map(fn (UserRole $role): string => $role->homeRouteName(), UserRole::cases())));

    expect($entries)->toBe(['agent.dashboard', 'engineer.dashboard', 'client.dashboard'])
        ->and(RouteAccess::forRouteName('agent.dashboard')->roles)->toBe([UserRole::Agent, UserRole::Owner])
        ->and(RouteAccess::forRouteName('engineer.dashboard')->roles)->toBe([UserRole::Engineer])
        ->and(RouteAccess::forRouteName('client.dashboard')->roles)->toBe([UserRole::ClientContact]);
});

test('どのロールも、自分の入口を表で開ける', function (UserRole $role) {
    expect(RouteAccess::forRouteName($role->homeRouteName())->allows($role))->toBeTrue();
})->with(UserRole::cases());

test('入口を開くと、表で開けるロールは 200、ほかは 403', function (UserRole $role, Closure $state, string $entry) {
    /** @var Closure(UserFactory): UserFactory $state */
    $user = $state(User::factory())->createOne();
    expect($user->role)->toBe($role);

    $expected = RouteAccess::forRouteName($entry)->allows($role) ? Response::HTTP_OK : Response::HTTP_FORBIDDEN;

    actingAs($user)->get(route($entry))->assertStatus($expected);
})->with('roles')->with('entries');

test('入口に、そのロールの見出しが出る', function (string $entry, Closure $state, string $heading) {
    /** @var Closure(UserFactory): UserFactory $state */
    $user = $state(User::factory())->createOne();

    actingAs($user)->get(route($entry))->assertOk()->assertSee("<h1 class=\"text-2xl font-semibold\">{$heading}</h1>", false);
})->with([
    'エージェント用' => ['agent.dashboard', fn (UserFactory $factory): UserFactory => $factory->agent(), 'エージェント用ダッシュボード'],
    'エンジニア用' => ['engineer.dashboard', fn (UserFactory $factory): UserFactory => $factory->engineer(), 'エンジニア用ダッシュボード'],
    'クライアント担当者用' => ['client.dashboard', fn (UserFactory $factory): UserFactory => $factory->clientContact(), 'クライアント担当者用ダッシュボード'],
]);

test('範囲外の入口では、開けないことと / へのリンクを日本語で出す', function () {
    $engineer = User::factory()->engineer()->createOne();

    actingAs($engineer)->get(route('agent.dashboard'))
        ->assertForbidden()
        ->assertSee('このページは開けません')
        ->assertSee('このページを開く権限がありません。')
        ->assertSee('<a href="'.url('/').'"', false)
        ->assertDontSee('エージェント用ダッシュボード');
});

test('未ログインなら、ロールの制限は認証の例外になり、画面を返さない', function () {
    $request = Request::create('/agent');
    $request->setUserResolver(fn () => null);
    $reached = false;

    expect(fn () => (new EnsureUserHasRole)->handle($request, function () use (&$reached) {
        $reached = true;

        return response('画面');
    }, UserRole::Agent->value))->toThrow(AuthenticationException::class)
        ->and($reached)->toBeFalse();
});

test('auth の無いルートでも、未ログインならロールの制限が認証の例外にする', function () {
    Route::get('/role-without-auth', fn () => '画面')->middleware(['web', EnsureUserHasRole::any(UserRole::Agent)]);
    withoutExceptionHandling();

    expect(fn () => get('/role-without-auth'))->toThrow(AuthenticationException::class);
});

test('ロールの指定が無ければ、ログインしていても例外になり、画面を返さない', function () {
    $agent = User::factory()->agent()->createOne();
    $request = Request::create('/agent');
    $request->setUserResolver(fn () => $agent);
    $reached = false;

    expect(fn () => (new EnsureUserHasRole)->handle($request, function () use (&$reached) {
        $reached = true;

        return response('画面');
    }))->toThrow(LogicException::class)
        ->and($reached)->toBeFalse();
});

test('ルートにロールの指定の無い制限を書くと、ログインしていても例外になる', function () {
    Route::get('/role-without-roles', fn () => '画面')->middleware(['web', 'auth', EnsureUserHasRole::class]);
    $agent = User::factory()->agent()->createOne();
    withoutExceptionHandling();

    expect(fn () => actingAs($agent)->get('/role-without-roles'))->toThrow(LogicException::class);
});

test('知らないロールの値を指定すると、ログインしていても例外になる', function () {
    Route::get('/role-unknown', fn () => '画面')->middleware(['web', 'auth', EnsureUserHasRole::class.':admin']);
    $agent = User::factory()->agent()->createOne();
    withoutExceptionHandling();

    expect(fn () => actingAs($agent)->get('/role-unknown'))->toThrow(ValueError::class);
});

test('ロールを並べずに指定を作ると例外になる', function () {
    expect(fn () => EnsureUserHasRole::any())->toThrow(LogicException::class);
});

test('指定は、クラス名と並べたロールの値になる', function () {
    expect(EnsureUserHasRole::any(UserRole::Agent, UserRole::Owner))->toBe(EnsureUserHasRole::class.':agent,owner');
});

test('エージェント用のルートの Livewire の更新は、エンジニアのセッションからなら 403、エージェントからなら 200', function () {
    $agent = User::factory()->agent()->createOne();
    $engineer = User::factory()->engineer()->createOne();
    $payload = LivewireProbe::incrementPayload(LivewireProbe::snapshotOnRouteLike('agent.dashboard', $agent));

    actingAs($engineer);
    postJson(EndpointResolver::updatePath(), $payload, ['X-Livewire' => 'true'])->assertForbidden();

    actingAs($agent);
    $response = postJson(EndpointResolver::updatePath(), $payload, ['X-Livewire' => 'true'])->assertOk();
    $snapshot = $response->json('components.0.snapshot');
    expect($snapshot)->toBeString()
        ->and(data_get(json_decode(is_string($snapshot) ? $snapshot : '', true, flags: JSON_THROW_ON_ERROR), 'data.count'))->toBe(1);
});

test('ロールの制限を Livewire に登録しないと、エンジニアの更新が通る（上のテストが登録を確かめている対照）', function () {
    $agent = User::factory()->agent()->createOne();
    $engineer = User::factory()->engineer()->createOne();
    $payload = LivewireProbe::incrementPayload(LivewireProbe::snapshotOnRouteLike('agent.dashboard', $agent));

    $original = Livewire::getPersistentMiddleware();
    Livewire::setPersistentMiddleware(array_values(array_filter($original, fn (mixed $middleware): bool => $middleware !== EnsureUserHasRole::class)));
    try {
        actingAs($engineer);
        postJson(EndpointResolver::updatePath(), $payload, ['X-Livewire' => 'true'])->assertOk();
    } finally {
        Livewire::setPersistentMiddleware($original);
    }
});
