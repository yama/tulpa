<?php

use App\Exceptions\PushSubscriptionRefusedException;
use App\Models\Engineer;
use App\Models\PushSubscription;
use App\Models\User;
use App\View\Notice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserMemory;
use Tests\Support\FakePushBrowser;
use Tests\Support\NarrowJourney;
use Tests\Support\PageSmoke;
use Tests\Support\PushDevices;
use Tests\Support\Readability;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travel;

// 「プロフィール」で差戻しの通知を受け取る・やめるときの、画面の中の動き（ExecPlan 037 U2。access-control-and-roles.md「6.19」）。
// ブラウザのプッシュ通知の API は偽物に差し替え（FakePushBrowser）、本物の配信サービスとは通信しない

uses(RefreshDatabase::class);

const PUSH_RECEIVE = 'この端末で受け取る';
const PUSH_STOP = 'この端末で受け取るのをやめる';
const PUSH_REGISTERED = ['requestPermission', 'register /push-worker.js /', 'subscribe'];

/**
 * 花子でログインし、偽の API のブラウザで「プロフィール」を開く
 *
 * @param  array<string, mixed>  $browser
 */
function openPushSetting(array $browser = [], bool $dark = false): PendingAwaitablePage
{
    PushDevices::configure();
    FakePushBrowser::install($browser);
    $page = NarrowJourney::open('/login', $dark);
    BrowserActions::enter($page, ['email' => Engineer::factory()->createOne()->user()->sole()->email, 'password' => 'password']);
    BrowserActions::press($page, 'ログイン');
    $page->assertPathIs('/engineer');
    BrowserMemory::forget();
    $page->navigate('/engineer/profile')->assertPathIs('/engineer/profile');

    return $page;
}

/**
 * 見えている「差戻しの通知」の文に $text があるまで待つ。画面のほかの検査も通し、スキルシートの入口も使えることを見る
 */
function assertPushScreen(PendingAwaitablePage $page, string $text, bool $canReceive): void
{
    $page->assertSee($text)
        ->assertScript('[...document.querySelectorAll("main button")].some((button) => button.textContent.trim() === "'.PUSH_RECEIVE.'" && button.checkVisibility())', $canReceive)
        ->assertScript('[innerWidth, document.documentElement.scrollWidth <= innerWidth]', [390, true])
        ->assertScript('[...document.querySelectorAll("main .card p")].every((text) => text.scrollWidth <= text.clientWidth && text.getBoundingClientRect().right <= text.closest(".card").getBoundingClientRect().right)')
        ->assertVisible('main a:text-is("スキルシートを登録する")')
        ->assertDontSee('JavaScript が動かないので');
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
}

test('正常系の通し: 開いただけでは何も起きず、押すと許しと登録が1回ずつ起きて、受け取っていると出る。やめると登録も購読も無くなり、ボタンが戻る', function () {
    $page = openPushSetting();
    assertPushScreen($page, 'この端末では、受け取っていません。', true);
    FakePushBrowser::assertCalled($page, []);

    NarrowJourney::press($page, PUSH_RECEIVE, tabs: true);

    $page->assertSee('この端末で、差戻しの通知を受け取るようにしました。');
    assertPushScreen($page, 'この端末で、受け取っています。', false);
    FakePushBrowser::assertCalled($page, PUSH_REGISTERED);
    expect(PushSubscription::query()->sole()->endpoint)->toBe('https://fcm.googleapis.com/fcm/send/browser');

    NarrowJourney::press($page, PUSH_STOP, tabs: true);

    $page->assertSee('この端末で、差戻しの通知を受け取るのをやめました。');
    assertPushScreen($page, 'この端末では、受け取っていません。', true);
    FakePushBrowser::assertCalled($page, [...PUSH_REGISTERED, 'unsubscribe']);
    expect(PushSubscription::query()->count())->toBe(0);
});

test('「すべての端末でやめる」でも、このブラウザの購読が解かれ、登録が0件になる', function () {
    $page = openPushSetting();
    PushSubscription::factory()->createOne(['user_id' => User::query()->sole()->id]);
    NarrowJourney::press($page, PUSH_RECEIVE, tabs: true);
    $page->assertSee('2 台です');

    NarrowJourney::press($page, 'すべての端末でやめる', tabs: true);

    $page->assertSee('すべての端末で、差戻しの通知を受け取るのをやめました。');
    FakePushBrowser::assertCalled($page, [...PUSH_REGISTERED, 'unsubscribe']);
    expect(PushSubscription::query()->count())->toBe(0);
});

test('使えないときは、場合ごとに違う理由と次にすることが出て、受け取るボタンは出ず、どの API も呼ばれない', function (array $browser, string $text, bool $dark) {
    /** @var array<string, mixed> $browser */
    $page = openPushSetting($browser, $dark);

    assertPushScreen($page, $text, false);
    FakePushBrowser::assertCalled($page, []);
    // 状態の文は、読み上げに伝わる囲みの中に1つだけ出る
    $page->assertScript('[...document.querySelectorAll("main [aria-live=polite] p")].filter((text) => text.checkVisibility()).length', 1);
})->with([
    '断られている' => [['permission' => 'denied'], 'ブラウザか端末の設定でこのサイトの通知を許してから、この画面に戻ってください。'],
    '対応していない' => [['supported' => false], 'このブラウザは、差戻しの通知に対応していません。'],
    'iPhone で追加していない' => [['supported' => false, 'userAgent' => FakePushBrowser::IPHONE], '下の「ホーム画面に追加」の手順で追加し、そのアイコンから開いて'],
    '追加してある古い iPhone' => [['supported' => false, 'userAgent' => FakePushBrowser::IPHONE, 'standalone' => true], 'このブラウザは、差戻しの通知に対応していません。'],
])->with(['明るい表示' => false, '暗い表示' => true]);

/**
 * Tab を押していき、$label のボタンに着いたら、下部のタブに隠れず、着いている印が見えることを確かめる
 */
function tabToPushButton(PendingAwaitablePage $page, string $label): void
{
    for ($presses = 0; $page->script('document.activeElement.textContent.trim()') !== $label; $presses++) {
        if ($presses > 60) {
            throw new RuntimeException("Tab で「{$label}」に着かない");
        }
        $page->withKeyDown('Tab', fn (): null => null);
    }
    $page->assertScript(<<<'JS'
        (() => {
            const button = document.activeElement;
            const place = button.getBoundingClientRect();
            return button.matches('main button:focus-visible') && getComputedStyle(button).outlineStyle !== 'none'
                && place.top >= 0 && place.bottom <= document.querySelector('.dock').getBoundingClientRect().top;
        })()
        JS);
}

test('キーボードだけで、受け取る・やめるを押せ、結果が読み上げに伝わる囲みに出る', function () {
    $page = openPushSetting();
    $announced = '[...document.querySelectorAll("main [role='.Notice::ROLE.']")].map((notice) => notice.textContent.trim())';
    $page->assertSee('この端末では、受け取っていません。');

    tabToPushButton($page, PUSH_RECEIVE);
    BrowserMemory::forget();
    $page->withKeyDown('Enter', fn (): null => null);

    $page->assertScript($announced, ['この端末で、差戻しの通知を受け取るようにしました。']);
    assertPushScreen($page, 'この端末で、受け取っています。', false);
    expect(PushSubscription::query()->count())->toBe(1);

    tabToPushButton($page, PUSH_STOP);
    BrowserMemory::forget();
    $page->withKeyDown('Space', fn (): null => null);

    $page->assertScript($announced, ['この端末で、差戻しの通知を受け取るのをやめました。']);
    assertPushScreen($page, 'この端末では、受け取っていません。', true);
    expect(PushSubscription::query()->count())->toBe(0);
});

test('キーボードで押して許しの画面を閉じると、理由が読み上げに伝わり、続けてキーボードで押し直せる', function () {
    $page = openPushSetting(['answer' => 'default']);
    $page->assertSee('この端末では、受け取っていません。');
    foreach ([1, 2] as $count) {
        tabToPushButton($page, PUSH_RECEIVE);
        $page->withKeyDown('Enter', fn (): null => null);
        FakePushBrowser::assertCalled($page, array_fill(0, $count, 'requestPermission'));
        $page->assertScript('[...document.querySelectorAll("main [aria-live=assertive] p")].filter((text) => text.checkVisibility()).map((text) => text.textContent.includes("もう一度「この端末で受け取る」を押せます。"))', [true])
            ->assertEnabled('main button:text-is("'.PUSH_RECEIVE.'")');
    }
});

test('許しの画面を閉じると、もう一度押せることが出て、押し直せる。断ると、設定で許し直すことが出る。どちらも登録は0件', function (string $answer, string $text, bool $canReceive) {
    $page = openPushSetting(['answer' => $answer]);

    NarrowJourney::press($page, PUSH_RECEIVE, tabs: true);

    assertPushScreen($page, $text, $canReceive);
    FakePushBrowser::assertCalled($page, ['requestPermission']);
    if ($canReceive) {
        NarrowJourney::press($page, PUSH_RECEIVE, tabs: true);
        FakePushBrowser::assertCalled($page, ['requestPermission', 'requestPermission']);
    }
    expect(PushSubscription::query()->count())->toBe(0);
})->with([
    '閉じた' => ['default', 'もう一度「この端末で受け取る」を押せます。', true],
    '断った' => ['denied', 'この端末の設定で、通知が断られています。', false],
]);

test('設定で許し直して画面に戻ると、開き直さなくても受け取れるようになる', function () {
    $page = openPushSetting(['permission' => 'denied']);
    assertPushScreen($page, 'この端末の設定で、通知が断られています。', false);

    $page->script('window.fakePush.write((now) => now.permission = "granted"); window.dispatchEvent(new Event("focus")); true');

    assertPushScreen($page, 'この端末では、受け取っていません。', true);
});

test('サーバーが配信先を断ると、ブラウザの側の購読も解かれ、使えないことが出て、登録は0件。前からあるほかの端末の登録は残る', function (string $endpoint) {
    $page = openPushSetting(['endpoint' => $endpoint]);
    $other = PushSubscription::factory()->createOne(['user_id' => User::query()->sole()->id]);

    NarrowJourney::press($page, PUSH_RECEIVE, tabs: true);

    assertPushScreen($page, PushSubscriptionRefusedException::ENDPOINT, true);
    FakePushBrowser::assertCalled($page, [...PUSH_REGISTERED, 'unsubscribe']);
    $page->assertScript('window.fakePush.read().subscription', null);
    expect(PushSubscription::query()->sole()->id)->toBe($other->id);
})->with(['https://updates.push.services.mozilla.com/wpush/v2/x', 'https://wns2-am3p.notify.windows.com/w/?token=x']);

test('ブラウザが購読に失敗したときと、サーバーが失敗したときは、開き直すことが出て、購読は残らず、もう一度押せる', function (array $browser, Closure $break, array $calls) {
    /** @var array<string, mixed> $browser */
    /** @var list<string> $calls */
    $page = openPushSetting($browser);
    $break();

    NarrowJourney::press($page, PUSH_RECEIVE, tabs: true);

    assertPushScreen($page, '登録できませんでした。この画面を開き直してから、もう一度押してください。', true);
    FakePushBrowser::assertCalled($page, $calls);
    expect(PushSubscription::query()->count())->toBe(0);
})->with([
    'ブラウザ' => [['subscribeFails' => true], fn () => null, PUSH_REGISTERED],
    'サーバー' => [[], fn () => config(['web_push.public_key' => null]), [...PUSH_REGISTERED, 'unsubscribe']],
]);

test('ブラウザかサーバーが答えないままでも、時間で切れて、もう一度押せる。遅れてできた購読も解かれ、登録は0件', function (string $hangs, string $text, array $calls) {
    /** @var list<string> $calls */
    $page = openPushSetting(['hangs' => $hangs]);

    NarrowJourney::press($page, PUSH_RECEIVE, tabs: true);

    assertPushScreen($page, $text, true);
    $page->assertEnabled('main button:text-is("'.PUSH_RECEIVE.'")');
    FakePushBrowser::assertCalled($page, $calls);
    $page->assertScript('window.fakePush.read().subscription', null);
    NarrowJourney::press($page, PUSH_RECEIVE, tabs: true);
    $page->assertScript('window.fakePush.read().calls.filter((name) => name === "requestPermission").length', 2);
    expect(PushSubscription::query()->count())->toBe(0);
})->with([
    '許しの画面' => ['permission', '通知を許す答えを確かめられませんでした。', ['requestPermission']],
    'Service Worker の準備' => ['ready', '登録できませんでした。', ['requestPermission', 'register /push-worker.js /']],
    '購読' => ['subscribe', '登録できませんでした。', PUSH_REGISTERED],
    '遅れてできた購読' => ['late', '登録できませんでした。', [...PUSH_REGISTERED, 'unsubscribe']],
    'サーバー' => ['server', '登録できませんでした。', [...PUSH_REGISTERED, 'unsubscribe']],
]);

test('ブラウザの購読が無くなっているか作り直されていると、受け取っていないと出て、もう一度押せば1件に戻る', function (string $change) {
    $page = openPushSetting();
    NarrowJourney::press($page, PUSH_RECEIVE, tabs: true);
    assertPushScreen($page, 'この端末で、受け取っています。', false);

    $page->script("window.fakePush.write((now) => { {$change} }); window.dispatchEvent(new Event('focus')); true");

    assertPushScreen($page, 'この端末では、受け取っていません。', true);
    NarrowJourney::press($page, PUSH_RECEIVE, tabs: true);
    assertPushScreen($page, 'この端末で、受け取っています。', false);
    expect(PushSubscription::query()->count())->toBe(1);
})->with([
    '無くなった' => 'now.subscription = null',
    '作り直された' => 'now.subscription.endpoint = "https://fcm.googleapis.com/fcm/send/renewed"',
]);

test('鍵を作り直した後は、前の鍵の購読を解いてから、新しい鍵で登録する', function () {
    $page = openPushSetting();
    NarrowJourney::press($page, PUSH_RECEIVE, tabs: true);
    assertPushScreen($page, 'この端末で、受け取っています。', false);

    PushDevices::configure();
    BrowserMemory::forget();
    $page->navigate('/engineer/profile');
    assertPushScreen($page, 'この端末では、受け取っていません。', true);
    NarrowJourney::press($page, PUSH_RECEIVE, tabs: true);

    assertPushScreen($page, 'この端末で、受け取っています。', false);
    FakePushBrowser::assertCalled($page, [...PUSH_REGISTERED, 'requestPermission', 'register /push-worker.js /', 'unsubscribe', 'subscribe']);
    expect(PushSubscription::query()->count())->toBe(1);
});

test('ログアウトの直後のログイン画面で、ブラウザの購読も解かれる。セッションが切れた後に押したときと、解くのに失敗したときも、ログインできる', function (bool $isExpired, bool $fails) {
    $page = openPushSetting(['unsubscribeFails' => $fails]);
    NarrowJourney::press($page, PUSH_RECEIVE, tabs: true);
    assertPushScreen($page, 'この端末で、受け取っています。', false);
    BrowserMemory::forget();
    if ($isExpired) {
        travel(121)->minutes();
    }

    BrowserActions::press($page, 'header button:text-is("ログアウト")');

    $page->assertPathIs('/login');
    FakePushBrowser::assertCalled($page, [...PUSH_REGISTERED, 'unsubscribe']);
    expect(PushSubscription::query()->count())->toBe(0);
    PageSmoke::assertClean($page);
    BrowserMemory::forget();
    BrowserActions::enter($page, ['email' => User::query()->sole()->email, 'password' => 'password']);
    BrowserActions::press($page, 'ログイン');
    $page->assertPathIs('/engineer');
    // 入口を開いても、もう一度解くことは無い
    FakePushBrowser::assertCalled($page, [...PUSH_REGISTERED, 'unsubscribe']);
})->with(['ログイン中' => [false, false], 'セッションが切れた後' => [true, false], '解くのに失敗' => [false, true]]);

test('セッションが切れて出たログイン画面では購読を解かず、本人がログインし直すと、受け取っているまま', function () {
    $page = openPushSetting();
    NarrowJourney::press($page, PUSH_RECEIVE, tabs: true);
    assertPushScreen($page, 'この端末で、受け取っています。', false);
    BrowserMemory::forget();
    travel(121)->minutes();

    $page->navigate('/engineer/profile')->assertPathIs('/login')->assertScript('document.readyState', 'complete');
    FakePushBrowser::assertCalled($page, PUSH_REGISTERED);
    BrowserMemory::forget();
    BrowserActions::enter($page, ['email' => User::query()->sole()->email, 'password' => 'password']);
    BrowserActions::press($page, 'ログイン');
    $page->assertPathIs('/engineer');
    BrowserMemory::forget();
    $page->navigate('/engineer/profile');

    assertPushScreen($page, 'この端末で、受け取っています。', false);
    FakePushBrowser::assertCalled($page, PUSH_REGISTERED);
    expect(PushSubscription::query()->count())->toBe(1);
});

test('JavaScript が動かないと、受け取る設定を始められないことと直し方が出て、受け取るボタンは出ない。やめる操作は送れる', function () {
    PushDevices::configure();
    $user = Engineer::factory()->createOne()->user()->sole();
    PushSubscription::factory()->createOne(['user_id' => $user->id]);
    actingAs($user);

    $page = visit('/engineer/profile', ['javaScriptEnabled' => false]);

    $page->assertSee('この画面の JavaScript が動かないので、受け取る設定を始められません。')
        ->assertDontSee('この端末では、受け取っていません。')
        ->assertCount('main button:text-is("'.PUSH_RECEIVE.'")', 0)
        ->assertVisible('main a:text-is("スキルシートを登録する")');
    $page->click('main button:text-is("すべての端末でやめる")');
    $page->assertSee('すべての端末で、差戻しの通知を受け取るのをやめました。');
    expect(PushSubscription::query()->count())->toBe(0);
});

test('本物の API のまま「プロフィール」を開いても、Service Worker は登録されず、許しも求めず、キャッシュも無い', function () {
    PushDevices::configure();
    actingAs(Engineer::factory()->createOne()->user()->sole());

    $page = visit('/engineer/profile');

    $page->assertSee('差戻しの通知')
        ->assertScript('document.readyState', 'complete')
        ->assertScript('navigator.serviceWorker.getRegistrations().then((registrations) => registrations.length)', 0)
        ->assertScript('caches.keys().then((keys) => keys.length)', 0);
    PageSmoke::assertClean($page);
});

test('本物の push-worker.js を登録しても、キャッシュは無く、通知を渡すと同じ文の通知が1つ出て、押すと閉じて入口が開く。中身は読まない', function (string $scope) {
    $page = visit('/login');
    // 通知の許しは、画面なしの Chromium では与えられない。登録は本物で行い、出来事は、差し替えた self の下で同じファイルを読み込んで起こす
    $page->assertScript('navigator.serviceWorker.register("/push-worker.js").then(() => navigator.serviceWorker.ready).then((worker) => new URL(worker.active.scriptURL).pathname)', '/push-worker.js')
        ->assertScript('caches.keys().then((keys) => keys.length)', 0);
    $quoted = json_encode($scope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

    $page->assertScript(<<<JS
        (async () => {
            const source = await (await fetch('/push-worker.js')).text();
            const handlers = {};
            const log = [];
            const waits = [];
            const self = {
                addEventListener: (name, handler) => handlers[name] = handler,
                registration: { scope: {$quoted}, showNotification: async (title, options) => log.push([title, options.tag, options.icon, options.body ?? null, options.data ?? null]) },
                clients: { openWindow: async (url) => log.push(['open', url]) },
            };
            new Function('self', source)(self);
            const waitUntil = (promise) => waits.push(promise);
            for (const data of [null, { json() { throw new Error('壊れた中身') }, text: () => '{' }, { json: () => ({ type: 'unknown' }) }]) {
                handlers.push({ data, waitUntil });
            }
            handlers.notificationclick({ notification: { close: () => log.push(['close']) }, waitUntil });
            await Promise.all(waits);
            return JSON.stringify([Object.keys(handlers), waits.length, log]);
        })()
        JS, json_encode([['push', 'notificationclick'], 4, [
        ...array_fill(0, 3, ['差戻しがあります', 'work-report-returned', $scope.'app-icons/icon-192.png', null, null]),
        ['close'], ['open', $scope],
    ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
})->with(['https://tulpa.example.com/', 'https://example.com/tulpa/']);
