<?php

use App\Enums\UserRole;
use App\Exceptions\PushSubscriptionNotSavedException;
use App\Exceptions\PushSubscriptionRefusedException;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Base64Url;
use App\Services\PushDevice;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\DemoQuery;
use Tests\Support\NarrowSelect;
use Tests\Support\PushDevices;
use Tests\Support\PushEndpoints;
use Tests\Support\TraceLog;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\travelTo;
use function Pest\Laravel\withSession;

// 差戻しの通知を受け取る端末の登録と停止、「プロフィール」の設定の画面（ExecPlan 037 U2。access-control-and-roles.md「6.19」、open-questions.md「2.24」）。
// 画面の中の動き（ブラウザの API）は tests/Browser/PushSettingJourneyTest.php

uses(RefreshDatabase::class);

beforeEach(function () {
    travelTo(CarbonImmutable::parse('2027-02-01 09:00:00', 'Asia/Tokyo'));
    // どのテストも、外へは通信しない
    Http::preventStrayRequests();
    // 登録のやり直しの間の待ちで、本当には待たない
    Sleep::fake();
    PushDevices::configure();
});

function pushEngineer(string $name = '山田 花子'): User
{
    return User::factory()->engineerRoleOnly()->createOne(['name' => $name]);
}

/**
 * 登録の、持ち主と配信先（古い順）
 *
 * @return list<array{int, string}>
 */
function pushRows(): array
{
    return array_values(PushSubscription::query()->orderBy('id')->get()->map(fn (PushSubscription $row): array => [$row->user_id, $row->endpoint])->all());
}

/**
 * 表のすべて（列を足しても見る）
 */
function pushTable(): string
{
    return json_encode(DB::table('push_subscriptions')->orderBy('id')->get(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
}

/**
 * @param  TestResponse<Response>  $response
 */
function assertPushRefused(TestResponse $response, string $message): void
{
    $response->assertStatus(422)->assertExactJson(['refusal' => $message]);
}

test('正常系の通し: 受け取ると登録が1件でき、受け取っていることが出る。やめると0件になり、ボタンの出る前の画面に戻る', function (string $endpoint) {
    $hanako = pushEngineer();
    actingAs($hanako);
    get('/engineer/profile')->assertOk()->assertDontSee('この端末で受け取るのをやめる')->assertDontSee('すべての端末でやめる');

    $input = PushDevices::input($endpoint);
    $response = PushDevices::register($input)->assertStatus(201)->assertExactJson([]);

    $row = PushSubscription::query()->sole();
    expect($row->only(['user_id', 'endpoint', 'p256dh', 'auth']))->toBe(['user_id' => $hanako->id, 'endpoint' => $endpoint, 'p256dh' => $input['p256dh'], 'auth' => $input['auth']])
        ->and($row->created_at->format('Y-m-d H:i:s'))->toBe('2027-02-01 09:00:00');

    $token = PushDevices::token($response);
    PushDevices::profile($token)->assertOk()
        ->assertSee('この端末で、差戻しの通知を受け取るようにしました。')
        ->assertDontSee('外しました')
        ->assertSee('この端末で受け取るのをやめる')
        ->assertSee('1 台です（5 台まで）')
        ->assertSee($row->endpoint_hash)
        // 配信先の URL と端末の鍵は、画面に出さない
        ->assertDontSee($endpoint)->assertDontSee($row->p256dh)->assertDontSee($row->auth);

    PushDevices::stop(PushDevices::PATH, $token)->assertRedirect('/engineer/profile')->assertCookieExpired(PushDevice::COOKIE);
    expect(pushRows())->toBe([]);
    get('/engineer/profile')->assertSee('この端末で、差戻しの通知を受け取るのをやめました。')->assertDontSee('この端末で受け取るのをやめる');
})->with(['https://fcm.googleapis.com/fcm/send/x', 'https://web.push.apple.com/x', '%と記号' => 'https://web.push.apple.com/Q%2F-_~!$&()*+,;=:@?a=b/c']);

test('受け取る前の画面に、出る文・通る会社・使わなくてもよいこと・共用の端末では使わないことが出る。スキルシートと、追加の手順も今までどおり出る', function () {
    actingAs(pushEngineer());

    get('/engineer/profile')->assertOk()
        ->assertSee('差戻しの通知')
        ->assertSee('出る文は「差戻しがあります」だけ')
        ->assertSee('Google か Apple のサーバーを通って')
        ->assertSee('通知を受け取らなくても、差戻しがあることはホームで分かります。')
        ->assertSee('ほかの人と一緒に使う端末では、受け取らないでください。')
        ->assertSeeInOrder(['スキルシート', '差戻しの通知', 'ホーム画面に追加']);
});

test('本番以外では、設定の画面に、この環境では送られないことが出る。本番では出ない', function (string $environment, bool $shown) {
    app()->detectEnvironment(fn (): string => $environment);
    config(['app.url' => 'https://tulpa.example.com']);
    actingAs(pushEngineer());

    $response = get('/engineer/profile')->assertOk()->assertSee('差戻しの通知');
    $shown ? $response->assertSee('この環境では') : $response->assertDontSee('この環境では');
})->with([['local', true], ['staging', true], ['production', false]]);

test('鍵が使えない設定では、見出しも出ず、登録は 404。前からある登録は残っていて、やめる操作は通る', function (Closure $break) {
    $hanako = pushEngineer();
    actingAs($hanako);
    $input = PushDevices::input();
    $token = PushDevices::token(PushDevices::register($input));
    PushSubscription::factory()->createOne(['user_id' => $hanako->id]);
    // 登録できた知らせを、先に出しておく
    PushDevices::profile($token)->assertSee('差戻しの通知');
    $other = PushDevices::input('https://fcm.googleapis.com/fcm/send/other');
    // 本番の設定にすると、CSRF の検査も働く
    withSession(['_token' => 'the-token'])->withServerVariables(['HTTP_X_CSRF_TOKEN' => 'the-token']);

    $break();

    PushDevices::profile($token)->assertOk()->assertDontSee('差戻しの通知')->assertDontSee('push');
    PushDevices::register($other, $token)->assertNotFound();
    expect(PushSubscription::query()->count())->toBe(2);

    PushDevices::stop(PushDevices::PATH, $token)->assertRedirect('/engineer/profile');
    expect(PushSubscription::query()->count())->toBe(1);
    PushDevices::stop(PushDevices::ALL_PATH)->assertRedirect('/engineer/profile');
    expect(PushSubscription::query()->count())->toBe(0);
})->with([
    '鍵なし' => [fn () => config(['web_push.public_key' => null])],
    '組でない' => [function (): void {
        $private = config('web_push.private_key');
        PushDevices::configure();
        config(['web_push.private_key' => $private]);
    }],
    '本番の http' => [function (): void {
        app()->detectEnvironment(fn (): string => 'production');
        config(['app.url' => 'http://tulpa.example.com']);
    }],
]);

test('許していない配信先は 422 で断り、登録は増えず、通信もしない。ログに残るのはホスト名だけ。前からのほかの端末の登録は変わらない', function (string $endpoint, string $host) {
    Http::fake();
    $hanako = pushEngineer();
    actingAs($hanako);
    PushSubscription::factory()->createOne(['user_id' => $hanako->id]);
    $before = pushTable();
    $input = PushDevices::input($endpoint);

    [$response, $log] = TraceLog::capture(fn (): TestResponse => PushDevices::register($input));

    assertPushRefused($response, PushSubscriptionRefusedException::ENDPOINT);
    expect(pushTable())->toBe($before)
        ->and($log)->toContain(json_encode(['host' => $host], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
        ->and(substr_count(trim($log), "\n"))->toBe(0);
    PushDevices::assertHasNone($log.json_encode(session()->all(), JSON_THROW_ON_ERROR), ['secret', $input['p256dh'], $input['auth']]);
    Http::assertNothingSent();
})->with(PushEndpoints::refused());

test('2048文字の配信先は、書き換えずにそのまま保存する', function () {
    actingAs(pushEngineer());
    $endpoint = str_pad('https://web.push.apple.com/', 2048, 'aB-_');

    PushDevices::register(PushDevices::input($endpoint))->assertStatus(201);

    expect(PushSubscription::query()->sole()->endpoint)->toBe($endpoint);
});

test('端末の鍵の形が違う登録・前の公開の鍵で作られた登録・読めない本文は断り、送った値を応答・セッション・ログに残さない', function (Closure $change, string $message) {
    actingAs(pushEngineer());
    /** @var array<string, mixed>|string $input */
    $input = $change(PushDevices::input('https://fcm.googleapis.com/fcm/send/secret'));

    [$response, $log] = TraceLog::capture(fn (): TestResponse => PushDevices::register($input));

    assertPushRefused($response, $message);
    $left = $log.json_encode(session()->all(), JSON_THROW_ON_ERROR).get('/engineer/profile')->getContent();
    expect(pushRows())->toBe([])->and($left)->not->toContain('secret');
    foreach (is_array($input) ? $input : [] as $name => $value) {
        // 今の公開の鍵は、画面がブラウザに渡す
        if (is_string($value) && $value !== config('web_push.public_key')) {
            expect($left)->not->toContain($value);
        }
    }
})->with([
    'p256dh が64バイト' => [fn (array $input): array => [...$input, 'p256dh' => Base64Url::encode(random_bytes(64))], PushSubscriptionRefusedException::MALFORMED],
    'p256dh が66バイト' => [fn (array $input): array => [...$input, 'p256dh' => Base64Url::encode(random_bytes(66))], PushSubscriptionRefusedException::MALFORMED],
    'p256dh が無い' => [fn (array $input): array => array_diff_key($input, ['p256dh' => true]), PushSubscriptionRefusedException::MALFORMED],
    'p256dh が配列' => [fn (array $input): array => [...$input, 'p256dh' => ['x']], PushSubscriptionRefusedException::MALFORMED],
    'auth が15バイト' => [fn (array $input): array => [...$input, 'auth' => Base64Url::encode(random_bytes(15))], PushSubscriptionRefusedException::MALFORMED],
    'auth が17バイト' => [fn (array $input): array => [...$input, 'auth' => Base64Url::encode(random_bytes(17))], PushSubscriptionRefusedException::MALFORMED],
    'auth の末尾の =' => [fn (array $input): array => [...$input, 'auth' => Base64Url::encode(random_bytes(16)).'=='], PushSubscriptionRefusedException::MALFORMED],
    '別の公開の鍵' => [fn (array $input): array => [...$input, 'server_key' => Base64Url::encode("\x04".random_bytes(64))], PushSubscriptionRefusedException::SERVER_KEY],
    '公開の鍵が無い' => [fn (array $input): array => array_diff_key($input, ['server_key' => true]), PushSubscriptionRefusedException::SERVER_KEY],
    '配信先が配列' => [fn (array $input): array => [...$input, 'endpoint' => ['https://fcm.googleapis.com/fcm/send/secret']], PushSubscriptionRefusedException::MALFORMED],
    'JSON でない' => [fn (array $input): string => 'endpoint=https://fcm.googleapis.com/fcm/send/secret', PushSubscriptionRefusedException::MALFORMED],
    'JSON の文字列' => [fn (array $input): string => '"secret"', PushSubscriptionRefusedException::MALFORMED],
    '空' => [fn (array $input): string => '', PushSubscriptionRefusedException::MALFORMED],
]);

test('同じ端末で2回登録しても1件。クッキーが消えていても、購読が作り直されていても、同じ端末の分は1件にまとまる。別の端末なら2件', function () {
    $hanako = pushEngineer();
    actingAs($hanako);
    $first = 'https://fcm.googleapis.com/fcm/send/first';
    $token = PushDevices::token(PushDevices::register(PushDevices::input($first)));

    expect(PushDevices::token(PushDevices::register(PushDevices::input($first), $token)))->toBe($token)
        ->and(pushRows())->toBe([[$hanako->id, $first]]);

    // クッキーだけが消えた
    $renewed = PushDevices::token(PushDevices::register(PushDevices::input($first)));
    expect($renewed)->not->toBe($token)->and(pushRows())->toBe([[$hanako->id, $first]]);

    // ブラウザが購読を作り直した
    PushDevices::register(PushDevices::input('https://fcm.googleapis.com/fcm/send/second'), $renewed);
    expect(pushRows())->toBe([[$hanako->id, 'https://fcm.googleapis.com/fcm/send/second']]);

    // 大文字と小文字だけが違う配信先は、別の端末
    PushDevices::register(PushDevices::input('https://fcm.googleapis.com/fcm/send/Second'));
    expect(pushRows())->toHaveCount(2);
});

test('6台目を登録すると、いちばん古い1台が外れて5件のままになり、そのことが画面に出る。次郎の登録は外れない', function () {
    $jiro = PushSubscription::factory()->createOne();
    actingAs($hanako = pushEngineer());
    $url = fn (int $number): string => "https://fcm.googleapis.com/fcm/send/{$number}";
    foreach (range(1, 5) as $number) {
        PushDevices::register(PushDevices::input($url($number)))->assertStatus(201);
    }
    get('/engineer/profile')->assertDontSee('外しました')->assertSee('5 台です');

    PushDevices::register(PushDevices::input($url(6)))->assertStatus(201);

    expect(pushRows())->toBe([[$jiro->user_id, $jiro->endpoint], ...array_map(fn (int $number): array => [$hanako->id, $url($number)], range(2, 6))]);
    get('/engineer/profile')->assertSee('受け取れるのは 5 台までなので、登録がいちばん古い端末を外しました。')->assertSee('5 台です');
});

test('登録は、自分のトランザクションの中で、本人の行を主キーでロックしてから、消して、足して、数える', function () {
    actingAs($hanako = pushEngineer());
    $input = PushDevices::input();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        // デモ中かを見る問い合わせ（ExecPlan 040 U2）は、トランザクションの前に出るので除く
        if (! DemoQuery::matches($query->sql)) {
            $queries[] = [$query->sql, $query->bindings, DB::transactionLevel()];
        }
    });
    $outer = DB::transactionLevel();

    PushDevices::register($input)->assertStatus(201);

    expect($queries[0][0] ?? '')->toContain('from `users`')->toContain('for update')
        ->and($queries[0][1] ?? null)->toBe([$hanako->id])
        ->and(array_unique(array_column($queries, 2)))->toBe([$outer + 1]);
    foreach (['delete from `push_subscriptions` where `endpoint_hash`', 'delete from `push_subscriptions` where `device_hash`', 'insert into `push_subscriptions`', 'select `id` from `push_subscriptions` where `user_id`'] as $index => $sql) {
        expect($queries[$index + 1][0] ?? '')->toStartWith($sql);
    }
});

test('次郎が、花子の登録と同じ配信先か、同じ端末から登録すると、持ち主が次郎に変わり、花子の分は無くなる', function (bool $isSameEndpoint) {
    actingAs($hanako = pushEngineer());
    $endpoint = 'https://web.push.apple.com/shared';
    $token = PushDevices::token(PushDevices::register(PushDevices::input($endpoint)));
    expect(pushRows())->toBe([[$hanako->id, $endpoint]]);
    actingAs($jiro = pushEngineer('佐藤 次郎'));
    // 花子が使った端末の画面でも、次郎には、受け取っていると出ない
    PushDevices::profile($token)->assertDontSee('この端末で受け取るのをやめる')->assertDontSee('台です');
    $sent = $isSameEndpoint ? $endpoint : 'https://web.push.apple.com/renewed';

    PushDevices::register(PushDevices::input($sent), $isSameEndpoint ? null : $token)->assertStatus(201);

    expect(pushRows())->toBe([[$jiro->id, $sent]]);
})->with(['同じ配信先' => true, '同じクッキー' => false]);

test('確かめた後に、同じ配信先の登録が割り込んでも、500 にならずにやり直し、後から送った人のものになる', function () {
    $other = pushEngineer('佐藤 次郎');
    actingAs($hanako = pushEngineer());
    $endpoint = 'https://fcm.googleapis.com/fcm/send/race';
    $interrupted = 0;
    DB::listen(function (QueryExecuted $query) use (&$interrupted, $other, $endpoint): void {
        if ($interrupted === 0 && str_starts_with($query->sql, 'delete from `push_subscriptions` where `device_hash`')) {
            $interrupted++;
            PushSubscription::factory()->createOne(['user_id' => $other->id, 'endpoint' => $endpoint, 'endpoint_hash' => PushSubscription::fingerprint($endpoint)]);
        }
    });

    PushDevices::register(PushDevices::input($endpoint))->assertStatus(201);

    expect($interrupted)->toBe(1)->and(pushRows())->toBe([[$hanako->id, $endpoint]]);
    Sleep::assertSleptTimes(1);
});

test('保存に失敗し続けたら 500 で終わり、前の登録は残り、配信先と端末の鍵が、ログ・例外の文・トレース・応答に残らない', function () {
    actingAs($hanako = pushEngineer());
    PushDevices::register(PushDevices::input('https://fcm.googleapis.com/fcm/send/before'));
    $before = pushTable();
    $attempts = 0;
    DB::beforeExecuting(function (string $sql, array $bindings) use (&$attempts): void {
        if (str_starts_with($sql, 'insert into `push_subscriptions`')) {
            $attempts++;
            throw new QueryException('mysql', $sql, $bindings, new PDOException('保存の失敗（テスト）'));
        }
    });
    $input = PushDevices::input('https://fcm.googleapis.com/fcm/send/secret');

    [$response, $log] = TraceLog::capture(fn (): TestResponse => PushDevices::register($input));

    $response->assertStatus(500);
    // 最後の失敗の後は待たない
    Sleep::assertSleptTimes(2);
    Sleep::assertSlept(fn (CarbonInterval $wait): bool => $wait->totalMilliseconds >= 1 && $wait->totalMilliseconds <= 300, 2);
    expect($attempts)->toBe(3)
        ->and(pushTable())->toBe($before)
        ->and($log)->toContain(PushSubscriptionNotSavedException::class);
    foreach (['secret', substr($input['p256dh'], 0, 15), substr($input['auth'], 0, 15), 'https://fcm.goo'] as $value) {
        expect($log.$response->getContent())->not->toContain($value);
    }
});

test('「この端末でやめる」は本人のこの端末だけ、「すべての端末でやめる」は本人の分だけを消す。user_id を足しても、ほかの人の分は変わらない', function (string $path, int $left) {
    [$hanako, $jiro] = [pushEngineer(), pushEngineer('佐藤 次郎')];
    $token = PushDevice::newToken();
    PushSubscription::factory()->createOne(['user_id' => $hanako->id, 'device_hash' => PushSubscription::fingerprint($token)]);
    PushSubscription::factory()->createOne(['user_id' => $hanako->id]);
    PushSubscription::factory()->createOne(['user_id' => $jiro->id]);
    actingAs($hanako);

    PushDevices::stop("{$path}?user_id={$jiro->id}", $token)->assertRedirect('/engineer/profile');

    expect(PushSubscription::query()->where('user_id', $hanako->id)->count())->toBe($left)
        ->and(PushSubscription::query()->where('user_id', $jiro->id)->count())->toBe(1);
    // もう一度送っても、同じ応答
    PushDevices::stop($path, $token)->assertRedirect('/engineer/profile');
})->with(['この端末' => [PushDevices::PATH, 1], 'すべての端末' => [PushDevices::ALL_PATH, 0]]);

test('次郎が、花子の端末のクッキーを付けてやめても、花子の登録は消えない。登録に user_id を足しても、持ち主は本人', function () {
    [$hanako, $jiro] = [pushEngineer(), pushEngineer('佐藤 次郎')];
    actingAs($hanako);
    $token = PushDevices::token(PushDevices::register([...PushDevices::input(), 'user_id' => $jiro->id]));
    actingAs($jiro);

    PushDevices::stop(PushDevices::PATH, $token)->assertRedirect('/engineer/profile');
    PushDevices::stop(PushDevices::PATH, 'でたらめな値')->assertRedirect('/engineer/profile');
    PushDevices::stop(PushDevices::PATH)->assertRedirect('/engineer/profile');

    expect(PushSubscription::query()->sole()->user_id)->toBe($hanako->id);
});

test('前の人の登録がこの端末に残っていれば、本人がやめても、クッキーは残り、ログアウトで前の人の登録を消せる', function (string $path) {
    [$hanako, $jiro] = [pushEngineer(), pushEngineer('佐藤 次郎')];
    $token = PushDevice::newToken();
    // 次郎のログインのときに、花子の登録を消せなかった
    PushSubscription::factory()->createOne(['user_id' => $hanako->id, 'device_hash' => PushSubscription::fingerprint($token)]);
    PushSubscription::factory()->createOne(['user_id' => $jiro->id]);
    actingAs($jiro);

    PushDevices::stop($path, $token)->assertRedirect('/engineer/profile')->assertCookieMissing(PushDevice::COOKIE);
    PushDevices::logout($token)->assertRedirect('/login')->assertCookieExpired(PushDevice::COOKIE);

    expect(PushSubscription::query()->where('user_id', $hanako->id)->count())->toBe(0);
})->with([PushDevices::PATH, PushDevices::ALL_PATH]);

test('オーナー・エージェント・クライアント担当者は 403、未ログインはログイン画面（登録の通信は 401）で、どれも何も変わらない', function (?UserRole $role) {
    PushSubscription::factory()->createOne();
    $before = pushTable();
    if ($role !== null) {
        actingAs(User::factory()->createOne(['role' => $role]));
    }

    PushDevices::register(PushDevices::input())->assertStatus($role === null ? 401 : 403);
    foreach ([PushDevices::PATH, PushDevices::ALL_PATH] as $path) {
        $response = PushDevices::stop($path);
        $role === null ? $response->assertRedirect('/login') : $response->assertForbidden();
    }
    if ($role === null) {
        Pest\Laravel\post(PushDevices::PATH)->assertRedirect('/login');
    }

    expect(pushTable())->toBe($before);
})->with(['オーナー' => UserRole::Owner, 'エージェント' => UserRole::Agent, 'クライアント担当者' => UserRole::ClientContact, '未ログイン' => null]);

test('3つの操作は CSRF の検査を通る。画面の印の無い送信は 419 で、何も変わらない', function () {
    actingAs($hanako = pushEngineer());
    $token = PushDevice::newToken();
    PushSubscription::factory()->createOne(['user_id' => $hanako->id, 'device_hash' => PushSubscription::fingerprint($token)]);
    $before = pushTable();
    // Laravel は、テストの実行中は CSRF の検査を飛ばす
    app()->detectEnvironment(fn (): string => 'local');

    foreach ([PushDevices::register(PushDevices::input(), $token), PushDevices::stop(PushDevices::PATH, $token), PushDevices::stop(PushDevices::ALL_PATH, $token)] as $response) {
        $response->assertStatus(419);
    }

    expect(pushTable())->toBe($before);

    // 画面が付ける印があれば通る
    withSession(['_token' => 'the-token'])->withServerVariables(['HTTP_X_CSRF_TOKEN' => 'the-token']);
    PushDevices::register(PushDevices::input(), $token)->assertStatus(201);
});

test('端末のクッキーは、JavaScript から読めず、SameSite=Lax で、400日残り、HTTPS では Secure。DB にはハッシュだけがある', function (string $url, bool $isSecure) {
    config(['app.url' => $url]);
    actingAs(pushEngineer());

    $response = PushDevices::register(PushDevices::input());

    $cookie = $response->getCookie(PushDevice::COOKIE);
    $token = PushDevices::token($response);
    expect($cookie?->isHttpOnly())->toBeTrue()
        ->and($cookie?->getSameSite())->toBe('lax')
        ->and($cookie?->isSecure())->toBe($isSecure)
        ->and($cookie?->getExpiresTime())->toBe(now()->addDays(400)->getTimestamp())
        ->and($token)->toMatch('/\A[A-Za-z0-9]{64}\z/')
        ->and(pushTable())->not->toContain($token)->toContain(hash('sha256', $token))
        // 応答のクッキーは暗号化されている
        ->and((string) $response->baseResponse->headers->get('Set-Cookie'))->not->toContain($token);
})->with([['https://tulpa.example.com', true], ['http://localhost', false]]);

test('鍵を作り直した後は、前の鍵の登録では、受け取っていないと出る。もう一度登録すると、新しい鍵の1件になる', function () {
    actingAs(pushEngineer());
    $token = PushDevices::token(PushDevices::register(PushDevices::input()));
    $old = PushSubscription::query()->sole()->server_key_hash;

    PushDevices::configure();

    PushDevices::profile($token)->assertDontSee('この端末で受け取るのをやめる')->assertSee('すべての端末でやめる');
    PushDevices::register(PushDevices::input(), $token)->assertStatus(201);
    expect(PushSubscription::query()->sole()->server_key_hash)->not->toBe($old);
    PushDevices::profile($token)->assertSee('この端末で受け取るのをやめる');
});

test('「プロフィール」は、登録の要る列だけを1回で読む。配信先と端末の鍵は、配列と JSON にも出ない', function () {
    actingAs($hanako = pushEngineer());
    PushSubscription::factory()->count(3)->create(['user_id' => $hanako->id]);
    $sql = [];
    DB::listen(function (QueryExecuted $query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    NarrowSelect::assertNarrow(fn () => get('/engineer/profile')->assertOk(), ['push_subscriptions']);

    $read = array_values(array_filter($sql, fn (string $query): bool => str_contains($query, 'push_subscriptions')));
    expect($read)->toHaveCount(1);
    PushDevices::assertHasNone($read[0] ?? '', ['`endpoint`', 'p256dh']);
    expect(array_intersect(['endpoint', 'p256dh', 'auth'], array_keys(PushSubscription::query()->firstOrFail()->toArray())))->toBe([]);
});

test('push-worker.js は、通知と、押されたことのほかの出来事を扱わず、保存の API を使わない', function () {
    $source = (string) file_get_contents(public_path('push-worker.js'));
    preg_match_all('/addEventListener\(\'(\w+)\'/', $source, $events);

    expect($events[1])->toBe(['push', 'notificationclick']);
    foreach (['fetch', 'caches', 'indexedDB', 'importScripts', 'localStorage', 'onfetch'] as $name) {
        expect(stripos($source, $name))->toBeFalse($name);
    }
});
