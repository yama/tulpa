<?php

use App\Models\Invitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserMemory;
use Tests\Support\FakeSmtpServer;
use Tests\Support\MailConfig;
use Tests\Support\NarrowJourney;

// 招待か再発行を送ってから登録リンクの画面が出るまで、ボタンを押せず、送信中と分かる。戻ると、また押せる。送った結果は、狭い画面で登録リンクの下に出る
// （ExecPlan 035 U1・U2。access-control-and-roles.md「6.17」）。結果の場合分けは tests/Feature/InvitationMailTest

uses(RefreshDatabase::class);

const INVITATION_MAIL_SCREEN = '/agent/engineers/invitations/create';

const INVITATION_MAIL_BUTTON = 'main button:text-is("登録リンクを作る")';

const INVITATION_MAIL_SENDING = '送信しています。登録リンクの画面が出るまで、このままお待ちください。';

/** ボタンを押せないかと、送信中の文 */
const INVITATION_MAIL_STATE = '[document.querySelector("main form button").disabled, document.querySelector("main form [x-text]").textContent].join()';

/** 登録リンク・送った結果・写し方の案内が、この順で上から並び、どれもカードの中に収まる */
const INVITATION_MAIL_ORDER = <<<'JS'
    (() => {
        const link = document.querySelector('main [x-ref=text]');
        const result = document.querySelector('main strong').closest('p');
        const card = link.closest('.card').getBoundingClientRect();
        const boxes = [link, result, result.nextElementSibling].map((element) => element.getBoundingClientRect());

        return boxes.every((box, index) => box.height > 0 && box.right <= card.right && (index === 0 || box.top >= boxes[index - 1].bottom));
    })()
    JS;

function openInvitationMailScreen(PendingAwaitablePage $page): void
{
    BrowserMemory::forget();
    $page->navigate(INVITATION_MAIL_SCREEN);
    NarrowJourney::assertScreen($page, INVITATION_MAIL_SCREEN, 'エンジニアの招待');
}

function invitationMailPage(): PendingAwaitablePage
{
    User::factory()->agent()->createOne(['email' => 'sato@example.com']);
    $page = NarrowJourney::open('/login');
    BrowserActions::enter($page, ['email' => 'sato@example.com', 'password' => 'password']);
    BrowserActions::press($page, 'main button:text-is("ログイン")');
    $page->assertPathIs('/agent');
    openInvitationMailScreen($page);

    return $page;
}

test('送信を待つ間は、ボタンを押せず、送信中と分かり、もう一度送っても2つ目は送られない。画面が復元されると、また押せる', function () {
    $page = invitationMailPage();
    $page->assertScript(INVITATION_MAIL_STATE, 'false,');
    BrowserActions::enter($page, ['name' => '山田 花子', 'email' => 'hanako@example.com']);
    // 画面の処理が送信を止めたかを覚えてから、画面が移るのを止めて、応答を待っている間の形のままにする
    // （アプリはテストと同じプロセスで動くので、アプリの側を待たせると、待っている間の画面を見られない）
    $page->script("window.stopped = []; window.addEventListener('submit', (event) => { window.stopped.push(event.defaultPrevented); event.preventDefault(); })");

    BrowserActions::press($page, INVITATION_MAIL_BUTTON);

    $page->assertScript(INVITATION_MAIL_STATE, 'true,'.INVITATION_MAIL_SENDING);
    // ボタンを通らない送信（描き直す前の2回目など）も止める
    $page->script("document.querySelector('main form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))");
    $page->assertScript('window.stopped.join()', 'false,true');
    $page->script("window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }))");
    $page->assertScript(INVITATION_MAIL_STATE, 'false,');
});

test('[U2] 再発行も、待つ間は押せず、送信中と分かり、2つ目は送られない。画面が復元されると、また押せて、送るとリンクの下に結果が出る', function () {
    Invitation::factory()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com']);
    $page = invitationMailPage();
    BrowserMemory::forget();
    $page->navigate('/agent/engineers');
    NarrowJourney::assertScreen($page, '/agent/engineers', 'エンジニア');
    $page->assertSee('新しい登録リンクのメールが送られます。')->assertScript(INVITATION_MAIL_STATE, 'false,');
    $page->script("window.stopped = []; window.holds = true; window.addEventListener('submit', (event) => { window.stopped.push(event.defaultPrevented); window.holds && event.preventDefault(); })");

    NarrowJourney::press($page, '再発行する', tabs: true);

    $page->assertScript(INVITATION_MAIL_STATE, 'true,'.INVITATION_MAIL_SENDING);
    $page->script("document.querySelector('main form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))");
    $page->assertScript('window.stopped.join()', 'false,true');
    $page->script("window.holds = false; window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }))");
    $page->assertScript(INVITATION_MAIL_STATE, 'false,');

    NarrowJourney::press($page, '再発行する', tabs: true);
    $page->assertSee('登録リンクを作りました')->assertSee('登録リンクのメールを、本人へ送りました。')->assertScript(INVITATION_MAIL_ORDER);
    expect(Invitation::query()->sole()->version)->toBe(2);
});

test('戻るボタンで戻った画面でも、入力の誤りで戻った画面でも、また押せて、送れる', function () {
    $page = invitationMailPage();
    BrowserActions::enter($page, ['name' => '山田 花子', 'email' => 'x']);
    BrowserActions::press($page, INVITATION_MAIL_BUTTON);
    $page->assertVisible('#error-email')->assertScript(INVITATION_MAIL_STATE, 'false,');

    BrowserActions::enter($page, ['email' => 'hanako@example.com']);
    BrowserActions::press($page, INVITATION_MAIL_BUTTON);
    NarrowJourney::assertScreen($page, INVITATION_MAIL_SCREEN, '登録リンクを作りました');

    BrowserMemory::forget();
    $page->script('history.back()');
    NarrowJourney::assertScreen($page, INVITATION_MAIL_SCREEN, 'エンジニアの招待');
    $page->assertScript(INVITATION_MAIL_STATE, 'false,');
    BrowserActions::enter($page, ['name' => '田中 次郎', 'email' => 'jiro@example.com']);
    BrowserActions::press($page, INVITATION_MAIL_BUTTON);
    NarrowJourney::assertScreen($page, INVITATION_MAIL_SCREEN, '登録リンクを作りました');

    expect(Invitation::query()->orderBy('id')->pluck('email')->all())->toBe(['hanako@example.com', 'jiro@example.com']);
});

test('送れた・送れなかった・送れない設定のどれでも、狭い画面で、登録リンクの下に結果が出て、横にはみ出さない', function (string $mailer, string $environment, string $notice, string $result) {
    $page = invitationMailPage();
    MailConfig::use($mailer, environment: $environment, url: 'https://tulpa.example.com', port: FakeSmtpServer::closedPort());
    openInvitationMailScreen($page);
    $page->assertSee($notice);
    BrowserActions::enter($page, ['name' => '山田 花子', 'email' => str_repeat('a', 64).'@'.str_repeat('b', 60).'.example.com']);
    NarrowJourney::press($page, '登録リンクを作る', tabs: true);

    NarrowJourney::assertScreen($page, INVITATION_MAIL_SCREEN, '登録リンクを作りました');
    $page->assertSee($result)->assertScript(INVITATION_MAIL_ORDER);
})->with([
    '送れた' => ['array', 'testing', '登録リンクのメールが送られます。', '登録リンクのメールを、本人へ送りました。'],
    '送れなかった' => ['smtp', 'production', '登録リンクのメールが送られます。', '登録リンクのメールを送れませんでした。'],
    '送れない設定' => ['smtp', 'local', '本人へのメールは送られません。', '登録リンクのメールは送っていません。'],
]);
