<?php

use App\Actions\ActivateClientContact;
use App\Actions\DeactivateClientContact;
use App\Actions\ResetPassword;
use App\Enums\PasswordResetEventType;
use App\Enums\UserRole;
use App\Exceptions\UnusableResetLinkException;
use App\Models\ClientContact;
use App\Models\PasswordResetEvent;
use App\Models\SkillSheet;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;
use Tests\Support\DemoQuery;
use Tests\Support\HashCheckSpy;
use Tests\Support\LivewireProbe;
use Tests\Support\NarrowSelect;
use Tests\Support\PageHeading;
use Tests\Support\ResetLink;
use Tests\Support\SessionClient;
use Tests\Support\StoredText;
use Tests\Support\TraceLog;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;

// 再設定リンクから、本人がパスワードを決め直す（ExecPlan 026 U1。access-control-and-roles.md「6.6」「6.9」、open-questions.md「2.12」）。
// リンクを出すコマンドは PasswordResetLinkCommandTest、auth.session のかけ忘れと順は RouteAccessTest

uses(RefreshDatabase::class);

const RESET_PASSWORD = 'himitsu-no-aikotoba';

const RESET_INPUT = ['email' => 'hanako@example.com', 'password' => RESET_PASSWORD, 'password_confirmation' => RESET_PASSWORD];

/** 形だけが正しい、でたらめなリンクの値 */
const RESET_UNKNOWN = '/reset-password/0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

beforeEach(fn () => travelTo(CarbonImmutable::parse('2027-02-01 10:00:00', 'Asia/Tokyo')));

/**
 * 例の人。前のパスワードは 'password'
 */
function resetHanako(): User
{
    return User::factory()->engineer()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com'])->refresh();
}

/**
 * フォームからログインした利用者（クッキーだけでつなぐ）
 */
function resetLogin(string $email, string $password = 'password'): SessionClient
{
    $client = new SessionClient;
    $client->post('/login', ['email' => $email, 'password' => $password])->assertRedirect('/');

    return $client;
}

/**
 * 変わっていないことを見る行のすべて
 */
function resetRows(): string
{
    return json_encode(array_map(fn (string $table) => DB::table($table)->get(), ['users', 'password_reset_tokens', 'password_reset_events']), JSON_THROW_ON_ERROR);
}

/**
 * 値の変わった列の名前
 *
 * @param  array<string, mixed>  $before
 * @return list<string>
 */
function resetChanged(User $user, array $before): array
{
    $after = $user->refresh()->getAttributes();

    return array_values(array_filter(array_keys($after), fn (string $column): bool => $after[$column] !== $before[$column]));
}

/**
 * 送ると、同じリンクの画面へ戻り、決め直せない理由だけが出る
 *
 * @param  array<string, string>  $input
 */
function assertResetRefused(string $path, array $input = RESET_INPUT): void
{
    $client = new SessionClient;
    $client->post($path, $input)->assertRedirect($path);
    $html = (string) $client->get($path)->assertOk()->getContent();

    expect(substr_count($html, 'role="alert"'))->toBe(1)
        ->and($html)->toContain('>'.UnusableResetLinkException::MESSAGE.'</p>');
}

test('正常系の通し: 本番のコマンドが出したリンクを未ログインで開き、決め直してログインすると、ロールの入口に着く。古いパスワードでは入れない', function (UserRole $role) {
    $user = User::factory()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com', 'role' => $role])->refresh();
    $others = User::factory()->agent()->createOne()->refresh()->getAttributes();
    $before = $user->getAttributes();
    app()->detectEnvironment(fn (): string => 'production');
    config(['app.url' => 'https://tulpa.example.com']);
    expect(Artisan::call(ResetLink::COMMAND, ['email' => 'hanako@example.com']))->toBe(0)
        ->and(preg_match('~^https://tulpa\.example\.com(/reset-password/\S+)$~m', Artisan::output(), $matches))->toBe(1);
    $path = $matches[1] ?? '';
    app()->detectEnvironment(fn (): string => 'testing');

    travelTo(CarbonImmutable::parse('2027-02-01 10:30:00', 'Asia/Tokyo'));
    $client = new SessionClient;
    PageHeading::assertOne((string) $client->get($path)->assertOk()->getContent(), 'パスワードの再設定');
    $client->post($path, RESET_INPUT)->assertRedirect('/login');
    expect($client->isAuthenticated())->toBeFalse();
    $client->get('/login')->assertOk()->assertSee('パスワードを決め直しました。');
    $client->post('/login', ['email' => 'hanako@example.com', 'password' => 'password'])->assertRedirect('/login');
    $client->post('/login', ['email' => 'hanako@example.com', 'password' => RESET_PASSWORD])->assertRedirect('/');
    $client->get('/')->assertRedirect(route($role->homeRouteName()));
    $client->get(route($role->homeRouteName()))->assertOk();

    expect(resetChanged($user, $before))->toEqualCanonicalizing(['password', 'updated_at'])
        ->and(User::query()->whereKeyNot($user->id)->sole()->getAttributes())->toBe($others)
        ->and(DB::table('password_reset_tokens')->count())->toBe(0)
        ->and(PasswordResetEvent::query()->orderBy('id')->get()->map(fn (PasswordResetEvent $event): array => [$event->type, $event->user_id, $event->issued_by_user_id, $event->occurred_at->format('H:i')])->all())
        ->toBe([[PasswordResetEventType::LinkIssued, $user->id, null, '10:00'], [PasswordResetEventType::Completed, $user->id, null, '10:30'], [PasswordResetEventType::NoticeMailSent, $user->id, null, '10:30']]);
})->with(UserRole::cases());

test('http:// の本番で出したリンクでも決め直せる', function () {
    $user = resetHanako();
    app()->detectEnvironment(fn (): string => 'production');
    config(['app.url' => 'http://tulpa.example.com']);
    $path = ResetLink::path('hanako@example.com');
    app()->detectEnvironment(fn (): string => 'testing');

    post($path, RESET_INPUT)->assertRedirect('/login');

    expect(Hash::check(RESET_PASSWORD, $user->refresh()->password))->toBeTrue();
});

test('ログイン済みの人が再設定リンクを開く・送ると、自分の入口へ送られ、何も変わらない', function (UserRole $role) {
    resetHanako();
    $path = ResetLink::path('hanako@example.com');
    actingAs(User::factory()->createOne(['role' => $role]));
    $before = resetRows();

    get($path)->assertRedirect('/');
    post($path, RESET_INPUT)->assertRedirect('/');

    expect(resetRows())->toBe($before);
})->with(UserRole::cases());

test('期限の 11:00:00 の間は決め直せて、11:00:01 にはできない', function (string $time, bool $usable) {
    $user = resetHanako();
    // 出した時刻の端数（秒より下）で、期限が縮まない
    travelTo(CarbonImmutable::parse('2027-02-01 10:00:00.700', 'Asia/Tokyo'));
    $path = ResetLink::path('hanako@example.com');

    travelTo(CarbonImmutable::parse("2027-02-01 {$time}", 'Asia/Tokyo'));
    if ($usable) {
        post($path, RESET_INPUT)->assertRedirect('/login');
    } else {
        assertResetRefused($path);
    }

    expect(Hash::check(RESET_PASSWORD, $user->refresh()->password))->toBe($usable);
})->with([
    ['11:00:00', true],
    ['11:00:00.999', true],
    ['11:00:01', false],
]);

test('使い終えたリンクと、出し直した前のリンクは使えず、出し直したリンクは使える', function () {
    $user = resetHanako();
    $first = ResetLink::path('hanako@example.com');
    $second = ResetLink::path('hanako@example.com');

    assertResetRefused($first);
    post($second, RESET_INPUT)->assertRedirect('/login');
    $password = $user->refresh()->password;
    assertResetRefused($second, [...RESET_INPUT, 'password' => 'another-aikotoba', 'password_confirmation' => 'another-aikotoba']);

    expect($user->refresh()->password)->toBe($password);
});

test('再設定の画面は、使える・期限切れ・使用済み・でたらめなリンクのどれでも 200 で、リンクの値と CSRF の値を除いて同じ。DB を読まない', function () {
    resetHanako();
    $used = ResetLink::path('hanako@example.com');
    post($used, RESET_INPUT)->assertRedirect('/login');
    // 済んだという通知を先に出しておく（残っていると、次の画面の比べに混ざる）
    get('/login')->assertOk();
    $path = ResetLink::path('hanako@example.com');
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    $screen = function (string $path): string {
        $html = (string) get($path)->assertOk()->assertDontSee('花子')->assertDontSee('hanako')->getContent();
        $value = substr($path, strlen('/reset-password/'));
        expect($html)->toContain($value);

        return (string) preg_replace(['/data-csrf="[^"]*"/', '/name="_token" value="[^"]*"/'], '', str_replace($value, '', $html));
    };

    $usable = $screen($path);
    expect($screen($used))->toBe($usable)
        ->and($screen(RESET_UNKNOWN))->toBe($usable)
        ->and($screen('/reset-password/zzz-short'))->toBe($usable)
        ->and($screen('/reset-password/'.str_repeat('a', 2000)))->toBe($usable)
        ->and($screen('/reset-password/%00'))->toBe($usable);
    travelTo(CarbonImmutable::parse('2027-02-01 11:00:01', 'Asia/Tokyo'));
    expect($screen($path))->toBe($usable)
        ->and($queries)->toBe(0);
});

test('決め直せないときは、どの理由でも同じ文が出て、誰のパスワードも変わらない。ハッシュの照合はどれもちょうど1回で、重さも BCRYPT_ROUNDS のとおり', function (Closure $arrange) {
    $spy = HashCheckSpy::install(rounds: 5);
    resetHanako();
    User::factory()->agent()->createOne(['email' => 'jiro@example.com']);
    /** @var Closure(): array{string, string} $arrange */
    [$path, $email] = $arrange();
    $before = resetRows();
    $spy->costs = [];

    assertResetRefused($path, [...RESET_INPUT, 'email' => $email]);

    expect($spy->costs)->toBe([5])
        ->and(resetRows())->toBe($before);
})->with([
    '期限切れ' => [function (): array {
        $path = ResetLink::path('hanako@example.com');
        travelTo(CarbonImmutable::parse('2027-02-01 11:00:01', 'Asia/Tokyo'));

        return [$path, 'hanako@example.com'];
    }],
    '使用済み' => [function (): array {
        $path = ResetLink::path('hanako@example.com');
        post($path, RESET_INPUT)->assertRedirect('/login');

        return [$path, 'hanako@example.com'];
    }],
    '出し直した前のリンク' => [function (): array {
        $path = ResetLink::path('hanako@example.com');
        ResetLink::path('hanako@example.com');

        return [$path, 'hanako@example.com'];
    }],
    'でたらめな値（使えるリンクのある人）' => [function (): array {
        ResetLink::path('hanako@example.com');

        return [RESET_UNKNOWN, 'hanako@example.com'];
    }],
    'でたらめな値（リンクの無い人）' => [fn (): array => [RESET_UNKNOWN, 'hanako@example.com']],
    '形の違う値' => [function (): array {
        ResetLink::path('hanako@example.com');

        return ['/reset-password/x', 'hanako@example.com'];
    }],
    '後ろに文字を足した値' => [fn (): array => [ResetLink::path('hanako@example.com').'%00x', 'hanako@example.com']],
    '登録の無いメールアドレス' => [fn (): array => [ResetLink::path('hanako@example.com'), 'nobody@example.com']],
    '別の人のメールアドレス' => [fn (): array => [ResetLink::path('hanako@example.com'), 'jiro@example.com']],
    '別の人のメールアドレス（その人にも使えるリンクがある）' => [function (): array {
        ResetLink::path('jiro@example.com');

        return [ResetLink::path('hanako@example.com'), 'jiro@example.com'];
    }],
]);

test('成功するときも、ハッシュの照合は1回。大文字の綴りのメールアドレスでも決め直せる', function () {
    $spy = HashCheckSpy::install(rounds: 5);
    resetHanako();
    $path = ResetLink::path('hanako@example.com');
    $spy->costs = [];

    post($path, [...RESET_INPUT, 'email' => 'HANAKO@example.com'])->assertRedirect('/login');

    expect($spy->costs)->toBe([5]);
});

test('ハッシュの設定が合わなければ、登録の有無によらず、どれも同じ応答で失敗し、直す設定の名前がログに出る。送った値は出ない', function (array $config, string $message) {
    resetHanako();
    $path = ResetLink::path('hanako@example.com');
    /** @var array<string, string> $config */
    config(['app.debug' => false, ...$config]);
    Hash::forgetDrivers();
    // Livewire の読み込みのタグは、同じプロセスの最初の画面にだけ出る。先に出しておき、応答の比べに混ぜない
    get(RESET_UNKNOWN)->assertOk();
    $bodies = [];

    foreach ([[$path, 'hanako@example.com'], [RESET_UNKNOWN, 'hanako@example.com'], [RESET_UNKNOWN, 'nobody@example.com']] as [$url, $email]) {
        [$response, $log] = TraceLog::capture(fn (): TestResponse => post($url, [...RESET_INPUT, 'email' => $email]));

        $bodies[] = $response->assertServerError()->getContent();
        expect($log)->toContain($message)
            ->and($log)->toContain('ResetPassword->handle(Object(SensitiveParameterValue), Object(SensitiveParameterValue), Object(SensitiveParameterValue))')
            ->and(strtolower($log))->not->toContain('hanako')
            ->and(strtolower($log))->not->toContain('nobody')
            ->and($log)->not->toContain('himitsu')
            ->and($log)->not->toContain(substr(ResetLink::token($path), 0, 12))
            ->and($log)->not->toContain('$2y$');
    }
    expect(array_unique($bodies))->toHaveCount(1);
})->with([
    'bcrypt でない' => [['hashing.driver' => 'argon2id'], '.env の HASH_DRIVER を bcrypt にする'],
    '重さが数でない' => [['hashing.bcrypt.rounds' => 'abc'], '.env の BCRYPT_ROUNDS を数にする'],
]);

test('パスワードが条件に合わなければ、理由を日本語で出し、メールアドレスだけを残し、同じリンクで続けて決め直せる', function (string $password, string $confirmation, string $message) {
    $user = resetHanako();
    $path = ResetLink::path('hanako@example.com');
    $before = resetRows();
    $client = new SessionClient;

    $client->post($path, [...RESET_INPUT, 'password' => $password, 'password_confirmation' => $confirmation])->assertRedirect($path);
    // セッションは JSON で保存され、NUL などが \uXXXX の形になるので、元の文字に戻して探す
    expect($client->storedSession())->toContain('hanako@example.com')
        ->and(StoredText::plain($client->storedSession()))->not->toContain($password)
        ->and(StoredText::plain($client->storedSession()))->not->toContain($confirmation);
    $html = (string) $client->get($path)->assertOk()->getContent();

    expect($html)->toMatch('/<p id="error-password" role="alert"[^>]*>'.preg_quote($message, '/').'/')
        ->and(substr_count($html, 'role="alert"'))->toBe(1)
        ->and($html)->toMatch('/<input[^>]*name="email"[^>]*value="hanako@example\.com"/')
        ->and($html)->not->toMatch('/<input[^>]*type="password"[^>]*value=/')
        ->and(resetRows())->toBe($before);
    $client->post($path, RESET_INPUT)->assertRedirect('/login');
    expect(Hash::check(RESET_PASSWORD, $user->refresh()->password))->toBeTrue();
})->with([
    '11文字' => ['elevenchars', 'elevenchars', '新しいパスワードは 12 文字以上で入力してください。'],
    '73バイト' => [str_repeat('p', 73), str_repeat('p', 73), '新しいパスワードは 72 バイト以内で入力してください'],
    '確認と不一致' => [RESET_PASSWORD, RESET_PASSWORD.'x', '新しいパスワードが確認の入力と一致しません。'],
    'NUL を含む' => ["himitsu-no\0aikotoba", "himitsu-no\0aikotoba", '新しいパスワードに、使えない制御文字（NUL）が入っています。入力し直してください。'],
]);

test('入力の誤りの文は、リンクとメールアドレスの登録の有無で変わらない。直前の入力に、リンクの値は入らない', function () {
    resetHanako();
    $path = ResetLink::path('hanako@example.com');
    $input = [...RESET_INPUT, 'password' => 'short', 'password_confirmation' => 'short'];
    $errors = function (string $path, string $email) use ($input): mixed {
        post($path, [...$input, 'email' => $email])->assertRedirect($path);
        expect(json_encode(session('_old_input'), JSON_THROW_ON_ERROR))->not->toContain(ResetLink::token($path));

        return session('errors');
    };

    expect($errors($path, 'hanako@example.com'))->toBe($errors(RESET_UNKNOWN, 'nobody@example.com'));
});

test('要求にロール・氏名・ユーザーの id を足しても、変わるのは本人のパスワードだけ', function () {
    $user = resetHanako();
    $other = User::factory()->agent()->createOne()->refresh();
    $before = $user->getAttributes();
    $others = $other->getAttributes();
    $path = ResetLink::path('hanako@example.com');

    post($path.'?email=query@example.com&role=owner', [...RESET_INPUT, 'role' => 'owner', 'name' => '別の 名前', 'user_id' => (string) $other->id, 'id' => (string) $other->id, 'token' => 'x'])
        ->assertRedirect('/login');

    // 同じ時刻に作ったので、更新の日時は変わらない
    expect(resetChanged($user, $before))->toBe(['password'])
        ->and($other->refresh()->getAttributes())->toBe($others)
        ->and(PasswordResetEvent::query()->where('user_id', $other->id)->count())->toBe(0);
});

test('照合した後、ロックの前に、同じリンクの別の要求が済んでいたら、2つ目は使えないリンクの理由になり、パスワードを書かない', function () {
    resetHanako();
    $path = ResetLink::path('hanako@example.com');
    $interrupted = false;
    $sql = [];
    DB::listen(function (QueryExecuted $query) use (&$sql): void {
        $sql[] = $query->sql;
    });
    Event::listen(TransactionBeginning::class, function () use (&$interrupted, &$sql, $path): void {
        if (! $interrupted) {
            $interrupted = true;
            app(ResetPassword::class)->handle(ResetLink::token($path), 'hanako@example.com', 'saki-no-aikotoba');
            expect(preg_grep('/^update `users`/', $sql))->toHaveCount(1);
            $sql = [];
        }
    });

    post($path, RESET_INPUT)->assertRedirect($path)->assertSessionHasErrors(['link' => UnusableResetLinkException::MESSAGE]);

    // 割り込みは2つ目のトランザクションの中で起きて一緒に巻き戻るので、結果でなく、書こうとしなかったことを見る
    expect($interrupted)->toBeTrue()
        ->and($sql[0] ?? '')->toContain('from `users`')->toContain('for update')
        ->and(preg_grep('/^(insert|update|delete) /', $sql))->toBe([]);
});

test('照合した後、ロックの前にリンクが出し直されたら、前のリンクは使えない', function () {
    resetHanako();
    $path = ResetLink::path('hanako@example.com');
    $done = false;
    $updates = 0;
    DB::listen(function (QueryExecuted $query) use (&$updates): void {
        $updates += str_starts_with($query->sql, 'update `users`') ? 1 : 0;
    });
    Event::listen(TransactionBeginning::class, function () use (&$done): void {
        if (! $done) {
            $done = true;
            ResetLink::path('hanako@example.com');
        }
    });

    post($path, RESET_INPUT)->assertSessionHasErrors('link');

    expect($updates)->toBe(0);
});

test('照合はロックの前に済ませ、本人の行を主キーでロックしてから、パスワード・リンクと通知の登録の消し込み・記録の順に書く', function () {
    $spy = HashCheckSpy::install(rounds: 4);
    $user = resetHanako();
    $path = ResetLink::path('hanako@example.com');
    $steps = [];
    $spy->onCheck = function () use (&$steps): void {
        $steps[] = '照合';
    };
    DB::listen(function (QueryExecuted $query) use (&$steps, $user): void {
        // 応答の後に、知らせのメールを送る所が、デモ中かを見る（ExecPlan 040 U2）。書き込みの順には関わらないので除く
        if (DemoQuery::matches($query->sql)) {
            return;
        }
        if (str_contains($query->sql, 'for update')) {
            expect($query->bindings)->toBe([$user->id]);
        }
        $steps[] = str_contains($query->sql, 'for update') ? 'ロック' : implode(' ', array_slice(explode(' ', str_replace('into ', '', $query->sql)), 0, 2));
    });
    Event::listen(TransactionBeginning::class, function () use (&$steps): void {
        $steps[] = '開始';
    });

    post($path, RESET_INPUT)->assertRedirect('/login');

    expect(array_slice($steps, (int) array_search('照合', $steps, true)))
        ->toBe(['照合', '開始', 'ロック', 'select `token`', 'update `users`', 'delete from', 'delete from', 'insert `password_reset_events`', 'insert `password_reset_events`']); // 最後は、応答の後に書く、知らせの記録
});

test('決め直せない要求は、ロックもトランザクションも始めない（同時に送ったときの待ち時間から、登録の有無が分からない）', function () {
    resetHanako();
    ResetLink::path('hanako@example.com');
    $begun = 0;
    Event::listen(TransactionBeginning::class, function () use (&$begun): void {
        $begun++;
    });

    post(RESET_UNKNOWN, RESET_INPUT)->assertSessionHasErrors('link');

    expect($begun)->toBe(0);
});

test('パスワードを保存した後で記録に失敗したら、パスワードもリンクも元のまま残り、同じリンクで決め直せる', function () {
    $user = resetHanako();
    $path = ResetLink::path('hanako@example.com');
    $before = resetRows();
    $saved = null;
    Event::listen($event = 'eloquent.creating: '.PasswordResetEvent::class, function () use (&$saved, $user): never {
        $saved = [Hash::check(RESET_PASSWORD, User::query()->findOrFail($user->id)->password), DB::table('password_reset_tokens')->count()];
        throw new RuntimeException('記録の失敗（テスト）');
    });

    post($path, RESET_INPUT)->assertServerError();
    expect($saved)->toBe([true, 0])
        ->and(resetRows())->toBe($before);

    Event::forget($event);
    post($path, RESET_INPUT)->assertRedirect('/login');
    expect(Hash::check(RESET_PASSWORD, $user->refresh()->password))->toBeTrue();
});

test('処理の途中で例外が起きても、ログとトレースに、リンクの元の値・パスワード・メールアドレス・ハッシュが無く、どの段で落ちたかは分かる', function (Closure $break, string $step) {
    resetHanako();
    $path = ResetLink::path('hanako@example.com');
    // 有効だと、開発のためのエラーの画面が、送った入力を出す（導入ガイドのとおり、本番では切る）
    config(['app.debug' => false]);
    $break();

    [$response, $log] = TraceLog::capture(fn (): TestResponse => post($path, RESET_INPUT));

    $response->assertServerError()->assertDontSee('hanako');
    // 引数が残る設定で動いたことと、値が伏せられたこと。トレースは文字列の先頭だけを残すので、先頭で探す
    expect($log)->toContain('ResetPassword->handle(Object(SensitiveParameterValue), Object(SensitiveParameterValue), Object(SensitiveParameterValue))')
        ->and($log)->toContain('PasswordResetController->store(')
        ->and($log)->toContain('段: '.$step.'、')
        ->and(strtolower($log))->not->toContain('hanako')
        ->and($log)->not->toContain('himitsu')
        ->and($log)->not->toContain(substr(ResetLink::token($path), 0, 12))
        ->and($log)->not->toContain('$2y$');
})->with([
    '人を探せない' => [fn () => DB::beforeExecuting(function (string $sql, array $bindings): void {
        str_contains($sql, 'from `users`') && throw new RuntimeException($sql.json_encode($bindings));
    }), '人を探す'],
    'リンクの表を読めない' => [fn () => config(['auth.passwords.users.table' => 'no_such_table']), 'リンクを読んで照合する'],
    'パスワードを保存できない' => [fn () => DB::beforeExecuting(function (string $sql, array $bindings): void {
        str_starts_with($sql, 'update `users`') && throw new RuntimeException($sql.json_encode($bindings));
    }), 'パスワードを保存する'],
    'リンクを消せない' => [fn () => DB::beforeExecuting(function (string $sql, array $bindings): void {
        str_starts_with($sql, 'delete from `password_reset_tokens`') && throw new RuntimeException($sql.json_encode($bindings));
    }), 'リンクを消す'],
    '記録できない' => [fn () => Event::listen('eloquent.creating: '.PasswordResetEvent::class, fn () => throw new RuntimeException('記録の失敗（テスト）')), '記録する'],
]);

test('決め直せないときと入力の誤りは、ログに何も書かない', function (array $input) {
    /** @var array<string, string> $input */
    [$response, $log] = TraceLog::capture(fn (): TestResponse => post(RESET_UNKNOWN, [...RESET_INPUT, ...$input]));

    $response->assertRedirect(RESET_UNKNOWN);
    expect(trim($log))->toBe('');
})->with(['決め直せない' => [[]], '入力の誤り' => [['password' => 'short']]]);

test('再設定の画面は no-store と Referrer-Policy: same-origin を持ち、外部へのリンクも読み込みも無い', function () {
    $response = get(RESET_UNKNOWN)->assertOk()->assertHeader('Referrer-Policy', 'same-origin');
    preg_match_all('#(?:https?:)?\\\\?/\\\\?/[^\s"\'<>)]+#i', (string) $response->getContent(), $urls);

    expect($response->headers->all('Cache-Control'))->toBe(['no-store, private'])
        ->and($urls[0])->not->toBe([])
        ->and(array_filter($urls[0], fn (string $url): bool => parse_url(stripslashes($url), PHP_URL_HOST) !== 'localhost'))->toBe([]);
});

test('画面と送信は、users とリンクの表を全列で読まない', function () {
    resetHanako();
    $path = ResetLink::path('hanako@example.com');

    NarrowSelect::assertNarrow(fn () => post($path, RESET_INPUT)->assertRedirect('/login'), ['users', 'password_reset_tokens']);
});

// ---- other logins

test('決め直すと、本人の2つのブラウザのログインはどちらも切れ、送信は何も変えず、Livewire の更新の通信も通らない。ほかの人のログインは切れない', function () {
    $hanako = resetHanako();
    User::factory()->engineer()->createOne(['email' => 'jiro@example.com']);
    $payload = LivewireProbe::incrementPayload(LivewireProbe::snapshotOnRouteLike('engineer.dashboard', $hanako));
    $update = fn (SessionClient $client): TestResponse => $client->postJson(EndpointResolver::updatePath(), $payload, ['X-Livewire' => 'true']);
    [$opening, $sending, $updating, $other] = [resetLogin('hanako@example.com'), resetLogin('hanako@example.com'), resetLogin('hanako@example.com'), resetLogin('jiro@example.com')];
    foreach ([$opening, $sending, $other] as $client) {
        $client->get('/engineer')->assertOk();
    }
    $update($updating)->assertOk();
    // 同じルートの続きの更新では、かけ直しを省く覚えが残る。本番では要求ごとに消える
    Livewire::flushState();

    (new SessionClient)->post(ResetLink::path('hanako@example.com'), RESET_INPUT)->assertRedirect('/login');

    $opening->get('/engineer')->assertRedirect('/login');
    $opening->get('/login')->assertOk();
    $sending->post('/engineer/profile/skill-sheet', ['experience' => '10年', 'skills' => 'PHP'])->assertRedirect('/login');
    $update($updating)->assertUnauthorized();
    foreach ([$opening, $sending, $updating] as $client) {
        expect($client->isAuthenticated())->toBeFalse()
            ->and($client->storedSession())->not->toContain('login_web');
    }
    expect(SkillSheet::query()->count())->toBe(0);
    $other->get('/engineer')->assertOk();
    // 切れた後も、新しいパスワードで入り直せる
    $opening->post('/login', ['email' => 'hanako@example.com', 'password' => RESET_PASSWORD])->assertRedirect('/');
    $opening->get('/engineer')->assertOk();
});

test('切れた人がログイン画面を開いても、転送は繰り返されず、2回でログイン画面に着く', function () {
    resetHanako();
    $client = resetLogin('hanako@example.com');
    (new SessionClient)->post(ResetLink::path('hanako@example.com'), RESET_INPUT)->assertRedirect('/login');

    $client->get('/login')->assertRedirect('/');
    $client->get('/')->assertRedirect('/login');
    $client->get('/login')->assertOk();
});

test('リンクを出しただけ・決め直せなかっただけでは、ログインは切れない', function () {
    resetHanako();
    $client = resetLogin('hanako@example.com');
    ResetLink::path('hanako@example.com');
    assertResetRefused(RESET_UNKNOWN);

    foreach ([1, 2] as $ignored) {
        $client->get('/engineer')->assertOk();
    }
    $client->get('/engineer/profile')->assertOk();
});

test('この確認を足す前からログインしていて、確認の値がセッションに無い人も、そのまま使える', function () {
    actingAs(resetHanako());
    session()->forget('password_hash_web');

    get('/engineer')->assertOk();
    get('/engineer')->assertOk();
});

// ---- deactivated contacts

test('無効の担当者も決め直せるが、ログインはできない。ログイン中だった画面はログイン画面へ移り、有効に戻すと新しいパスワードで入れる', function () {
    $sato = User::factory()->clientContact()->createOne(['name' => '佐藤 次郎', 'email' => 'sato@example.com']);
    $contact = ClientContact::factory()->for($sato)->createOne()->refresh();
    $loggedIn = resetLogin('sato@example.com');
    $loggedIn->get('/client')->assertOk();
    app(DeactivateClientContact::class)->handle($contact);

    $client = new SessionClient;
    $client->post(ResetLink::path('sato@example.com'), [...RESET_INPUT, 'email' => 'sato@example.com'])->assertRedirect('/login');
    expect($client->isAuthenticated())->toBeFalse();
    $client->get('/login')->assertOk()->assertDontSee('無効');
    $client->post('/login', ['email' => 'sato@example.com', 'password' => RESET_PASSWORD])->assertRedirect('/login');
    expect($client->isAuthenticated())->toBeFalse();

    $loggedIn->get('/client')->assertRedirect('/login');
    $loggedIn->get('/login')->assertOk();

    app(ActivateClientContact::class)->handle($contact);
    $client->post('/login', ['email' => 'sato@example.com', 'password' => 'password'])->assertRedirect('/login');
    $client->post('/login', ['email' => 'sato@example.com', 'password' => RESET_PASSWORD])->assertRedirect('/');
    $client->get('/')->assertRedirect('/client');
    $client->get('/client')->assertOk();
});
