<?php

use App\Enums\UserRole;
use App\Http\Requests\LoginRequest;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Auth\Events\Attempting;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Sleep;
use Tests\Support\SessionClient;

use function Pest\Laravel\travel;

// ログインとログアウト（ExecPlan 007 U3。access-control-and-roles.md「6.4」「6.6」）。
// リクエストは tests/Support/SessionClient.php で、ブラウザのようにセッションのクッキーだけでつなぐ
// （Laravel のテストがメモリに持ち越すログイン状態を使わない）

uses(RefreshDatabase::class);

// 正しいパスワードは UserFactory の 'password'。失敗の文は「メールアドレスかパスワードが正しくありません。」、
// 待たせる文は「ログインの失敗が続いたため、しばらくログインできません。」（lang/ja/auth.php）

dataset('login roles', [
    'オーナー' => [UserRole::Owner, fn (UserFactory $factory): UserFactory => $factory->owner()],
    'エージェント' => [UserRole::Agent, fn (UserFactory $factory): UserFactory => $factory->agent()],
    'エンジニア' => [UserRole::Engineer, fn (UserFactory $factory): UserFactory => $factory->engineer()],
    'クライアント担当者' => [UserRole::ClientContact, fn (UserFactory $factory): UserFactory => $factory->clientContact()],
]);

// 入口はロールごとの homeRouteName() の重複を除いたもの
dataset('login entries', array_values(array_unique(array_map(fn (UserRole $role): string => $role->homeRouteName(), UserRole::cases()))));

test('どのロールも、正しいメールアドレスとパスワードでログインすると / を経て自分の入口に着き、セッション ID が変わる', function (UserRole $role, Closure $state) {
    /** @var Closure(UserFactory): UserFactory $state */
    $state(User::factory())->createOne(['email' => 'user@example.com']);
    $client = new SessionClient;

    $client->get('/login')->assertOk();
    $before = $client->sessionId();

    $client->post('/login', ['email' => 'user@example.com', 'password' => 'password'])->assertRedirect(route('home'));

    expect($before)->not->toBe('')
        ->and($client->sessionId())->not->toBe($before)
        ->and($client->isAuthenticated())->toBeTrue();
    $client->get('/')->assertRedirect(route($role->homeRouteName()));
    $client->get(route($role->homeRouteName()))->assertOk();
})->with('login roles');

test('ログインに失敗しても、セッション ID は変わらない（上のテストの、ID が変わることの対照）', function () {
    User::factory()->owner()->createOne(['email' => 'owner@example.com']);
    $client = new SessionClient;
    $client->get('/login');
    $before = $client->sessionId();

    $client->post('/login', ['email' => 'owner@example.com', 'password' => 'wrong-password'])->assertRedirect(route('login'));

    expect($client->sessionId())->toBe($before);
});

test('パスワードの誤りと登録の無いメールアドレスで、同じ日本語の文が出て、未ログインのまま', function (string $email, string $password) {
    User::factory()->owner()->createOne(['email' => 'owner@example.com']);
    $client = new SessionClient;

    $client->post('/login', ['email' => $email, 'password' => $password])->assertRedirect(route('login'));

    $client->get('/login')->assertOk()
        ->assertSee('メールアドレスかパスワードが正しくありません。')
        ->assertDontSee('ログインの失敗が続いたため、しばらくログインできません。');
    expect($client->isAuthenticated())->toBeFalse();
    $client->get('/')->assertRedirect(route('login'));
})->with([
    'パスワードの誤り' => ['owner@example.com', 'wrong-password'],
    '登録の無いメールアドレス' => ['nobody@example.com', 'password'],
]);

test('失敗したパスワードは、画面・セッション・ログに残らない。メールアドレスは入力し直さなくてよいよう戻る', function () {
    User::factory()->owner()->createOne(['email' => 'owner@example.com']);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = $event->message.json_encode($event->context);
    });
    $client = new SessionClient;
    $secret = 'secret-password-0123';

    $client->post('/login', ['email' => 'owner@example.com', 'password' => $secret]);
    // 次の画面へ渡す old input とエラーは、保存したセッションにある。パスワードは入らない
    $stored = $client->storedSession();
    $page = $client->get('/login')->assertOk()->assertSee('メールアドレスかパスワードが正しくありません。');

    expect($stored)->toContain('owner@example.com')
        ->and($stored)->not->toContain($secret)
        ->and(implode("\n", $logged))->not->toContain($secret);
    $page->assertDontSee($secret)
        ->assertSee('value="owner@example.com"', false);
});

test('5回失敗すると、正しいパスワードでも待つように日本語で出てログインできず、1分進めるとログインできる', function () {
    User::factory()->owner()->createOne(['email' => 'owner@example.com']);
    $client = new SessionClient;

    for ($i = 0; $i < LoginRequest::MAX_ATTEMPTS; $i++) {
        $client->post('/login', ['email' => 'owner@example.com', 'password' => 'wrong-password']);
        $client->get('/login')->assertSee('メールアドレスかパスワードが正しくありません。');
    }

    $client->post('/login', ['email' => 'owner@example.com', 'password' => 'password'])->assertRedirect(route('login'));
    $client->get('/login')->assertSee('ログインの失敗が続いたため、しばらくログインできません。')->assertSee('秒待ってから、もう一度お試しください。')->assertDontSee('メールアドレスかパスワードが正しくありません。');
    expect($client->isAuthenticated())->toBeFalse();

    travel(1)->minute();

    $client->post('/login', ['email' => 'owner@example.com', 'password' => 'password'])->assertRedirect(route('home'));
    expect($client->isAuthenticated())->toBeTrue();
});

test('待ちは5回目の失敗の時点から1分。最初の失敗からの1分ではない', function () {
    User::factory()->owner()->createOne(['email' => 'owner@example.com']);
    $client = new SessionClient;
    for ($i = 0; $i < LoginRequest::MAX_ATTEMPTS - 1; $i++) {
        $client->post('/login', ['email' => 'owner@example.com', 'password' => 'wrong-password']);
    }

    travel(50)->seconds();
    $client->post('/login', ['email' => 'owner@example.com', 'password' => 'wrong-password']);
    travel(59)->seconds();

    $client->post('/login', ['email' => 'owner@example.com', 'password' => 'password'])->assertRedirect(route('login'));
    $client->get('/login')->assertSee('ログインの失敗が続いたため、しばらくログインできません。');
    expect($client->isAuthenticated())->toBeFalse();

    travel(1)->seconds();

    $client->post('/login', ['email' => 'owner@example.com', 'password' => 'password'])->assertRedirect(route('home'));
    expect($client->isAuthenticated())->toBeTrue();
});

test('待ちの確認から回数の加算までを、同じメールアドレスと IP の組では1件ずつ行う', function () {
    User::factory()->owner()->createOne(['email' => 'owner@example.com']);
    $mutexIsHeld = function (): bool {
        $mutex = Cache::lock(LoginRequest::throttleKey('owner@example.com', '127.0.0.1').'|mutex', 30);

        return ! ($mutex->get() && $mutex->release());
    };
    $held = [];
    Event::listen(Attempting::class, function () use (&$held, $mutexIsHeld) {
        $held['照合'] = $mutexIsHeld();
    });
    Event::listen(RetrievingKey::class, function (RetrievingKey $event) use (&$held, $mutexIsHeld) {
        if (str_starts_with($event->key, 'login|')) {
            $held[$event->key] = ($held[$event->key] ?? true) && $mutexIsHeld();
        }
    });

    (new SessionClient)->post('/login', ['email' => 'owner@example.com', 'password' => 'wrong-password']);

    $key = LoginRequest::throttleKey('owner@example.com', '127.0.0.1');
    expect($held)->toHaveKeys(['照合', $key, $key.'|lock'])
        ->and($held)->not->toContain(false)
        ->and($mutexIsHeld())->toBeFalse();
});

test('同じ組の別の照合が終わらなければ、正しいパスワードでも照合せずに待つよう日本語で出す', function () {
    User::factory()->owner()->createOne(['email' => 'owner@example.com']);
    Sleep::fake(syncWithCarbon: true);
    $attempts = 0;
    Event::listen(Attempting::class, function () use (&$attempts) {
        $attempts++;
    });
    $client = new SessionClient;
    $mutex = Cache::lock(LoginRequest::throttleKey('owner@example.com', '127.0.0.1').'|mutex', 30);
    expect($mutex->get())->toBeTrue();

    $client->post('/login', ['email' => 'owner@example.com', 'password' => 'password'])->assertRedirect(route('login'));
    $client->get('/login')->assertSee('ログインの処理が混み合っています。しばらく待ってから、もう一度お試しください。');
    expect($attempts)->toBe(0)->and($client->isAuthenticated())->toBeFalse();

    $mutex->release();
    $client->post('/login', ['email' => 'owner@example.com', 'password' => 'password'])->assertRedirect(route('home'));
    expect($client->isAuthenticated())->toBeTrue();
});

test('失敗の回数は最初の失敗から1分で消え、61秒後にまた4回失敗しても、正しいパスワードでログインできる', function () {
    User::factory()->owner()->createOne(['email' => 'owner@example.com']);
    $client = new SessionClient;
    for ($i = 0; $i < LoginRequest::MAX_ATTEMPTS - 1; $i++) {
        $client->post('/login', ['email' => 'owner@example.com', 'password' => 'wrong-password']);
    }

    travel(61)->seconds();
    for ($i = 0; $i < LoginRequest::MAX_ATTEMPTS - 1; $i++) {
        $client->post('/login', ['email' => 'owner@example.com', 'password' => 'wrong-password']);
        $client->get('/login')->assertSee('メールアドレスかパスワードが正しくありません。');
    }

    $client->post('/login', ['email' => 'owner@example.com', 'password' => 'password'])->assertRedirect(route('home'));
    expect($client->isAuthenticated())->toBeTrue();
});

test('成功すると失敗の回数が消え、ログアウトの後にまた4回失敗しても、正しいパスワードでログインできる', function () {
    User::factory()->owner()->createOne(['email' => 'owner@example.com']);
    $client = new SessionClient;

    foreach ([1, 2] as $round) {
        for ($i = 0; $i < LoginRequest::MAX_ATTEMPTS - 1; $i++) {
            $client->post('/login', ['email' => 'owner@example.com', 'password' => 'wrong-password']);
        }
        $client->post('/login', ['email' => 'owner@example.com', 'password' => 'password'])->assertRedirect(route('home'));
        expect($client->isAuthenticated())->toBeTrue("{$round} 回目のログイン");
        $client->post('/logout')->assertRedirect(route('login'));
    }
});

test('メールアドレスとパスワードを空で送ると、どちらの文も日本語で出る', function () {
    $client = new SessionClient;

    $client->post('/login', ['email' => '', 'password' => ''])->assertRedirect(route('login'));

    $client->get('/login')->assertSee('メールアドレスを入力してください。')->assertSee('パスワードを入力してください。');
    expect($client->isAuthenticated())->toBeFalse();
});

test('メールアドレスを配列で送っても、ログイン画面は日本語の文とともに開き直せる', function () {
    $client = new SessionClient;

    $client->post('/login', ['email' => ['owner@example.com'], 'password' => 'x'])->assertRedirect(route('login'));

    $client->get('/login')->assertOk()->assertSee('メールアドレスは文字列で入力してください。')->assertDontSee('owner@example.com');
    expect($client->isAuthenticated())->toBeFalse();
});

test('4回の失敗までなら、正しいパスワードでログインできる（回数の境目）', function () {
    User::factory()->owner()->createOne(['email' => 'owner@example.com']);
    $client = new SessionClient;

    for ($i = 0; $i < LoginRequest::MAX_ATTEMPTS - 1; $i++) {
        $client->post('/login', ['email' => 'owner@example.com', 'password' => 'wrong-password']);
    }

    $client->post('/login', ['email' => 'owner@example.com', 'password' => 'password'])->assertRedirect(route('home'));
    expect($client->isAuthenticated())->toBeTrue();
});

test('待たせているあいだも、別のメールアドレスと別の IP は巻き込まれない', function () {
    User::factory()->owner()->createOne(['email' => 'owner@example.com']);
    User::factory()->agent()->createOne(['email' => 'agent@example.com']);
    $client = new SessionClient('192.0.2.1');
    for ($i = 0; $i < LoginRequest::MAX_ATTEMPTS; $i++) {
        $client->post('/login', ['email' => 'owner@example.com', 'password' => 'wrong-password']);
    }

    $sameIp = new SessionClient('192.0.2.1');
    $sameIp->post('/login', ['email' => 'agent@example.com', 'password' => 'password'])->assertRedirect(route('home'));
    $otherIp = new SessionClient('192.0.2.2');
    $otherIp->post('/login', ['email' => 'owner@example.com', 'password' => 'password'])->assertRedirect(route('home'));

    expect($sameIp->isAuthenticated())->toBeTrue()
        ->and($otherIp->isAuthenticated())->toBeTrue();
});

test('RateLimiter が同じキーに縮める記号入りの別のメールアドレスも、巻き込まれない', function () {
    User::factory()->owner()->createOne(['email' => 'aab@example.com']);
    $client = new SessionClient;
    for ($i = 0; $i < LoginRequest::MAX_ATTEMPTS; $i++) {
        $client->post('/login', ['email' => 'a&b@example.com', 'password' => 'wrong-password']);
    }

    $client->post('/login', ['email' => 'aab@example.com', 'password' => 'password'])->assertRedirect(route('home'));
    expect($client->isAuthenticated())->toBeTrue();
});

test('大文字の綴りの失敗は、同じメールアドレスの回数に数える', function () {
    User::factory()->owner()->createOne(['email' => 'owner@example.com']);
    $client = new SessionClient;

    foreach (['owner@example.com', 'OWNER@example.com', 'Owner@Example.Com', 'owner@EXAMPLE.COM', 'oWnEr@example.com'] as $email) {
        $client->post('/login', ['email' => $email, 'password' => 'wrong-password']);
        $client->get('/login')->assertSee('メールアドレスかパスワードが正しくありません。');
    }

    foreach (['owner@example.com', 'OWNER@EXAMPLE.COM'] as $email) {
        $client->post('/login', ['email' => $email, 'password' => 'password'])->assertRedirect(route('login'));
        $client->get('/login')->assertSee('ログインの失敗が続いたため、しばらくログインできません。');
    }
    expect($client->isAuthenticated())->toBeFalse();
});

test('登録の無いアドレスも、登録のあるアドレスと同じ回数と文言で止まる', function (string $email) {
    User::factory()->owner()->createOne(['email' => 'owner@example.com']);
    $client = new SessionClient;
    $seen = [];

    for ($i = 0; $i < LoginRequest::MAX_ATTEMPTS + 1; $i++) {
        $client->post('/login', ['email' => $email, 'password' => 'wrong-password']);
        $page = (string) $client->get('/login')->getContent();
        $seen[] = match (true) {
            str_contains($page, 'ログインの失敗が続いたため、しばらくログインできません。') => 'throttled',
            str_contains($page, 'メールアドレスかパスワードが正しくありません。') => 'failed',
            default => 'none',
        };
    }

    expect($seen)->toBe(['failed', 'failed', 'failed', 'failed', 'failed', 'throttled']);
})->with([
    '登録のあるアドレス' => ['owner@example.com'],
    '登録の無いアドレス' => ['nobody@example.com'],
]);

test('ASCII でない・途中に制御文字や空白やタブのあるアドレスは、正しいパスワードでも照合の前に拒否される', function (string $email) {
    User::factory()->owner()->createOne(['email' => 'owner@example.com']);
    $attempts = 0;
    Event::listen(Attempting::class, function () use (&$attempts) {
        $attempts++;
    });
    $client = new SessionClient;

    $client->post('/login', ['email' => $email, 'password' => 'password'])->assertRedirect(route('login'));

    $client->get('/login')->assertSee('メールアドレスには、空白や全角の文字を含まない半角の英数字と記号だけを使えます。')
        ->assertDontSee('メールアドレスかパスワードが正しくありません。');
    expect($attempts)->toBe(0)
        ->and($client->isAuthenticated())->toBeFalse();
})->with([
    'アクセント記号' => ['ówner@example.com'],
    '途中の制御文字（0x01）' => ["own\x01er@example.com"],
    '末尾の制御文字（0x01。TrimStrings が除かない）' => ["owner@example.com\x01"],
    '途中の空白' => ['own er@example.com'],
    '途中のタブ' => ["own\ter@example.com"],
    '@ の直前のタブ' => ["owner\t@example.com"],
    'ドメインの途中のタブ' => ["owner@exam\tple.com"],
    'DEL（0x7F）' => ["owner@example.com\x7F"],
    '全角の @' => ['owner＠example.com'],
]);

test('照合の前に拒否する綴りは、users.email の照合順序では owner@… と同じ行に当たる（上の検査が要る理由）', function (string $email) {
    User::factory()->owner()->createOne(['email' => 'owner@example.com']);

    expect(User::query()->where('email', $email)->exists())->toBeTrue();
})->with([
    'アクセント記号' => ['ówner@example.com'],
    '途中の制御文字（0x01）' => ["own\x01er@example.com"],
]);

test('前後の空白とタブは TrimStrings が除くので、ログインできる（上の拒否の対照）', function () {
    User::factory()->owner()->createOne(['email' => 'owner@example.com']);
    $client = new SessionClient;

    $client->post('/login', ['email' => " \towner@example.com\t ", 'password' => 'password'])->assertRedirect(route('home'));

    expect($client->isAuthenticated())->toBeTrue();
});

test('User::emailRules() は、形が正しく、0x21〜0x7E だけのアドレスを通す', function (string $email, bool $passes) {
    expect(Validator::make(['email' => $email], ['email' => User::emailRules()])->passes())->toBe($passes);
})->with([
    '普通のアドレス' => ['owner@example.com', true],
    '大文字' => ['OWNER@EXAMPLE.COM', true],
    '0x21 と 0x7E の記号' => ['a!b~c@example.com', true],
    '@ が無い' => ['owner.example.com', false],
    '空' => ['', false],
    '0x20（空白）' => ['own er@example.com', false],
    '0x09（タブ）' => ["own\ter@example.com", false],
    '@ の直前の 0x09' => ["owner\t@example.com", false],
    '0x01' => ["own\x01er@example.com", false],
    '0x7F' => ["own\x7Fer@example.com", false],
    '末尾の改行' => ["owner@example.com\n", false],
    '引用符で囲んだ名前' => ['"owner"@example.com', true],
    '引用符の中の改行（CRLF）' => ["\"own\r\ner\"@example.com", false],
    '引用符の中の改行（LF）' => ["\"own\ner\"@example.com", false],
    'アクセント記号' => ['ówner@example.com', false],
    '256文字' => [str_repeat('a', 244).'@example.com', false],
]);

test('入力に role を付けても、ロールは変わらない', function () {
    $engineer = User::factory()->engineer()->createOne(['email' => 'engineer@example.com']);
    $client = new SessionClient;

    $client->post('/login', ['email' => 'engineer@example.com', 'password' => 'password', 'role' => UserRole::Owner->value])
        ->assertRedirect(route('home'));

    $client->get('/')->assertRedirect(route('engineer.dashboard'));
    $client->get(route('agent.dashboard'))->assertForbidden();
    expect($engineer->fresh()?->role)->toBe(UserRole::Engineer);
});

test('未ログインで / と入口を開くと、ログイン画面へ送られる', function (string $name) {
    $client = new SessionClient;

    $client->get(route($name))->assertRedirect(route('login'));
})->with(['home'])->with('login entries');

test('ログイン済みでログイン画面を開くと、/ を経て自分の入口に着く。ログインを送り直しても同じ', function (UserRole $role, Closure $state) {
    /** @var Closure(UserFactory): UserFactory $state */
    $state(User::factory())->createOne(['email' => 'user@example.com']);
    $client = new SessionClient;
    $client->post('/login', ['email' => 'user@example.com', 'password' => 'password']);

    $client->get('/login')->assertRedirect(route('home'));
    $client->post('/login', ['email' => 'user@example.com', 'password' => 'password'])->assertRedirect(route('home'));
    $client->get('/')->assertRedirect(route($role->homeRouteName()));
})->with('login roles');

test('ログアウトするとセッション ID が変わり、その後に入口を開くとログイン画面へ送られる', function (UserRole $role, Closure $state) {
    /** @var Closure(UserFactory): UserFactory $state */
    $state(User::factory())->createOne(['email' => 'user@example.com']);
    $client = new SessionClient;
    $client->post('/login', ['email' => 'user@example.com', 'password' => 'password']);
    $client->get(route($role->homeRouteName()))->assertOk();
    $before = $client->sessionId();

    $client->post('/logout')->assertRedirect(route('login'));

    expect($client->sessionId())->not->toBe($before)
        ->and($client->isAuthenticated())->toBeFalse();
    $client->get(route($role->homeRouteName()))->assertRedirect(route('login'));
    $client->get('/')->assertRedirect(route('login'));
})->with('login roles');

test('未ログインでログアウトを送ると、ログイン画面へ送られる', function () {
    $client = new SessionClient;

    $client->post('/logout')->assertRedirect(route('login'));
});

test('ログイン画面は、CSRF のトークンを付けたフォームを日本語で出し、ログインしたままにする欄を持たない', function () {
    $client = new SessionClient;

    $client->get('/login')->assertOk()
        ->assertSee('<form method="POST" action="'.route('login.store').'"', false)
        ->assertSee('name="_token"', false)
        ->assertSee('name="email"', false)
        ->assertSee('name="password"', false)
        ->assertSee('メールアドレス')
        ->assertSee('パスワード')
        ->assertDontSee('remember');
});

test('入口と 403 の画面に、ログアウトのボタンがある', function (string $entry, Closure $state) {
    /** @var Closure(UserFactory): UserFactory $state */
    $state(User::factory())->createOne(['email' => 'user@example.com']);
    $client = new SessionClient;
    $client->post('/login', ['email' => 'user@example.com', 'password' => 'password']);
    $logout = '<form method="POST" action="'.route('logout').'"';

    $client->get(route($entry))->assertOk()->assertSee($logout, false)->assertSee('ログアウト');
    $other = $entry === 'engineer.dashboard' ? 'client.dashboard' : 'engineer.dashboard';
    $client->get(route($other))->assertForbidden()->assertSee($logout, false)->assertSee('ログアウト');
})->with([
    'エージェント用' => ['agent.dashboard', fn (UserFactory $factory): UserFactory => $factory->agent()],
    'エンジニア用' => ['engineer.dashboard', fn (UserFactory $factory): UserFactory => $factory->engineer()],
    'クライアント担当者用' => ['client.dashboard', fn (UserFactory $factory): UserFactory => $factory->clientContact()],
]);

test('ロケールは ja に固定で、環境変数 APP_LOCALE では変わらない', function () {
    $saved = getenv('APP_LOCALE');
    putenv('APP_LOCALE=en');
    try {
        $config = require config_path('app.php');
    } finally {
        $saved === false ? putenv('APP_LOCALE') : putenv("APP_LOCALE={$saved}");
    }

    expect(is_array($config) ? $config['locale'] ?? null : null)->toBe('ja')
        ->and(app()->getLocale())->toBe('ja')
        ->and(file_get_contents(base_path('.env.example')))->not->toMatch('/^APP_(FALLBACK_)?LOCALE=/m');
});
