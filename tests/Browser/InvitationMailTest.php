<?php

use App\Actions\InviteEngineer;
use App\Actions\SendInvitationMail;
use App\Enums\InvitationMailReason;
use App\Enums\InvitationMailResult;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Engineer;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Pest\Browser\Api\PendingAwaitablePage;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserMemory;
use Tests\Support\FakeSmtpServer;
use Tests\Support\MailConfig;
use Tests\Support\NarrowJourney;

// 招待か再発行を送ってから登録リンクの画面が出るまで、ボタンを押せず、送信中と分かる。戻ると、また押せる。送った結果は、狭い画面で登録リンクの下に出る
// （ExecPlan 035 U1・U2）。招待から、最後に届いたメールのリンクでの登録までを、狭い画面で通す（U4。access-control-and-roles.md「6.17」）。結果の場合分けは tests/Feature/InvitationMailTest

uses(RefreshDatabase::class);

const INVITATION_MAIL_SCREEN = '/agent/engineers/invitations/create';

const INVITATION_MAIL_BUTTON = 'main button:text-is("登録リンクを作る")';

const INVITATION_MAIL_SENDING = '送信しています。登録リンクの画面が出るまで、このままお待ちください。途中で止めたときは、画面を読み込み直し、招待中の人の「登録リンクのメール」で結果を確かめてください。';

/** 送信中の文が、画面からも、フォームの枠からもはみ出さない */
const INVITATION_MAIL_SENDING_FITS = <<<'JS'
    (() => {
        const text = document.querySelector('main form [x-text]');
        const box = text.getBoundingClientRect();

        return box.height > 0 && box.right <= innerWidth && text.scrollWidth <= text.clientWidth && document.documentElement.scrollWidth <= innerWidth;
    })()
    JS;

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

/** 登録リンクの全体と「リンクを写す」が、送らずに、下部のタブにもほかの要素にも隠れずに見える */
const INVITATION_MAIL_LINK_SHOWN = <<<'JS'
    (() => {
        scrollTo(0, 0);
        const link = document.querySelector('main [x-ref=text]');
        const button = [...document.querySelectorAll('main button')].find((element) => element.textContent.trim() === 'リンクを写す');
        const tabs = document.querySelector('.dock').getBoundingClientRect();

        return tabs.height > 0 && link.scrollWidth <= link.clientWidth && [link, button].every((element) => {
            const box = element.getBoundingClientRect();

            return box.height > 0 && box.top >= 0 && box.left >= 0 && box.right <= innerWidth && box.bottom <= tabs.top
                && element.contains(document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2));
        });
    })()
    JS;

/** 項目の並びの値（$term の項目） */
function invitationMailValue(string $term): string
{
    return "[...document.querySelectorAll('main dt')].filter((term) => term.textContent.trim() === '{$term}').map((term) => term.nextElementSibling.textContent.trim()).join('|')";
}

/**
 * 送ったメールの宛先と、中の登録リンク（送った順）
 *
 * @return list<array{string, string}>
 */
function invitationMailSentLinks(): array
{
    $transport = Mail::mailer('array')->getSymfonyTransport();
    $links = [];
    foreach ($transport instanceof ArrayTransport ? $transport->messages() : throw new LogicException('array のメーラーでない') as $sent) {
        $mail = $sent instanceof SentMessage ? $sent->getOriginalMessage() : null;
        $mail instanceof Email || throw new LogicException('知らないメール');
        preg_match('~https?://\S+~', (string) $mail->getTextBody(), $link);
        $links[] = [$mail->getTo()[0]->getAddress(), $link[0] ?? ''];
    }

    return $links;
}

function openInvitationMailScreen(PendingAwaitablePage $page): void
{
    BrowserMemory::forget();
    $page->navigate(INVITATION_MAIL_SCREEN);
    NarrowJourney::assertScreen($page, INVITATION_MAIL_SCREEN, 'エンジニアの招待');
}

function invitationMailPage(bool $dark = false, UserRole $role = UserRole::Agent): PendingAwaitablePage
{
    User::factory()->createOne(['role' => $role, 'name' => '佐藤', 'email' => 'sato@example.com']);
    $page = NarrowJourney::open('/login', $dark);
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

    $page->assertScript(INVITATION_MAIL_STATE, 'true,'.INVITATION_MAIL_SENDING)->assertScript(INVITATION_MAIL_SENDING_FITS);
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

    $page->assertScript(INVITATION_MAIL_STATE, 'true,'.INVITATION_MAIL_SENDING)->assertScript(INVITATION_MAIL_SENDING_FITS);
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

test('[U4] 招待して結果を見て、一覧でも確かめ、再発行する。ログアウトした後、最後に届いたメールのリンクから本人が登録し、ログインできる', function (bool $dark) {
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
    $page = invitationMailPage($dark);
    $page->assertScript('matchMedia("(prefers-color-scheme: dark)").matches', $dark);
    $page->assertSee('登録リンクのメールが送られます。');
    BrowserActions::enter($page, ['name' => '山田 花子', 'email' => 'hanako@example.com']);
    NarrowJourney::press($page, '登録リンクを作る', tabs: true);
    NarrowJourney::assertScreen($page, INVITATION_MAIL_SCREEN, '登録リンクを作りました');
    $page->assertSee('登録リンクのメールを、本人へ送りました。')->assertScript(INVITATION_MAIL_ORDER)->assertScript(INVITATION_MAIL_LINK_SHOWN);

    NarrowJourney::press($page, 'エンジニアの一覧へ戻る', tabs: true, element: 'a');
    NarrowJourney::assertScreen($page, '/agent/engineers', 'エンジニア');
    $page->assertScript(invitationMailValue('氏名'), '山田 花子')
        ->assertScript('/^送った（\d{4}-\d\d-\d\d \d\d:\d\d）$/.test('.invitationMailValue('登録リンクのメール').')');

    NarrowJourney::press($page, '再発行する', tabs: true);
    NarrowJourney::assertScreen($page, (string) parse_url(route('agent.engineers.invitations.reissue.store', Invitation::query()->sole()->uuid), PHP_URL_PATH), '登録リンクを作りました');
    $page->assertSee('登録リンクのメールを、本人へ送りました。')->assertScript(INVITATION_MAIL_LINK_SHOWN);
    BrowserActions::press($page, 'ログアウト');
    NarrowJourney::assertScreen($page, '/login', 'Tulpa');

    // ここから本人。画面のリンクは使わず、届いたメールだけを見る
    $links = invitationMailSentLinks();
    expect(array_column($links, 0))->toBe(['hanako@example.com', 'hanako@example.com'])
        ->and($links[1][1] ?? '')->toMatch('#^https://tulpa\.example\.com/invitations/[A-Za-z0-9]{40}$#');
    [$old, $new] = array_map(fn (array $link): string => (string) parse_url($link[1], PHP_URL_PATH), $links);
    BrowserMemory::forget();
    $page->navigate($old);
    NarrowJourney::assertScreen($page, $old, 'この登録リンクは使えません');
    BrowserMemory::forget();
    $page->navigate($new);
    NarrowJourney::assertScreen($page, $new, 'Tulpaへの登録');
    $password = 'himitsu-no-aikotoba';
    $page->assertValue('[name="name"]', '山田 花子');
    BrowserActions::enter($page, ['password' => $password, 'password_confirmation' => $password]);
    NarrowJourney::press($page, '登録する', tabs: false);
    NarrowJourney::assertScreen($page, '/login', 'Tulpa');
    $page->assertSee('登録が済みました。');
    BrowserActions::enter($page, ['email' => 'hanako@example.com', 'password' => $password]);
    NarrowJourney::press($page, 'ログイン', tabs: false);
    NarrowJourney::assertScreen($page, '/engineer', 'ホーム');

    expect(Engineer::query()->sole()->user?->email)->toBe('hanako@example.com')
        ->and(Invitation::query()->count())->toBe(0);
})->with(['明るい表示' => [false], '暗い表示' => [true]]);

/**
 * 空白の無い長い氏名とメールアドレス
 *
 * @return array{name: string, email: string}
 */
function invitationMailLongPerson(): array
{
    return ['name' => str_repeat('Abc123', 42), 'email' => str_repeat('a', 64).'@'.implode('.', array_fill(0, 2, str_repeat('b', 60))).'.example.com'];
}

test('[U4] 送れなかった・送れない設定・上限のどの画面でも、長い氏名とメールアドレスで横にはみ出さず、登録リンクと「リンクを写す」が、送らずに見える', function (string $mode, string $result, string $listed) {
    $person = invitationMailLongPerson();
    $page = invitationMailPage();
    if ($mode === '上限') {
        MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
        foreach (range(1, SendInvitationMail::MAILS_PER_HOUR) as $number) {
            app(SendInvitationMail::class)->handle(app(InviteEngineer::class)->handle($person['name'], $person['email']));
            Invitation::query()->delete();
        }
    } else {
        MailConfig::use('smtp', environment: $mode === '送れない設定' ? 'local' : 'production', url: 'https://tulpa.example.com', port: FakeSmtpServer::closedPort());
    }
    openInvitationMailScreen($page);
    BrowserActions::enter($page, $person);
    NarrowJourney::press($page, '登録リンクを作る', tabs: true);

    NarrowJourney::assertScreen($page, INVITATION_MAIL_SCREEN, '登録リンクを作りました');
    $page->assertSee($result)->assertScript(INVITATION_MAIL_ORDER)->assertScript(INVITATION_MAIL_LINK_SHOWN);
    NarrowJourney::press($page, 'エンジニアの一覧へ戻る', tabs: true, element: 'a');
    NarrowJourney::assertScreen($page, '/agent/engineers', 'エンジニア');
    $page->assertScript(invitationMailValue('氏名'), $person['name'])->assertSee($listed);
})->with([
    ['送れなかった', '登録リンクのメールを送れませんでした。', '送信サーバーへ渡せませんでした。'],
    ['送れない設定', 'メールを送れない設定です。', 'メールを送れない設定です。'],
    ['上限', '同じメールアドレスへ送れるのは、1時間に5通までです。', '同じメールアドレスへ送る上限に達しています。'],
]);

test('[U4] 長い氏名とメールアドレスの「招待中」は、どの種類でも、いちばん長い結果の文が出ても、横にはみ出さず、再発行も取り消しも押せる', function (string $kind) {
    $page = invitationMailPage(role: UserRole::Owner);
    $person = invitationMailLongPerson();
    $client = Client::factory()->createOne();
    $contact = $kind === '担当者' ? ClientContact::factory()->for($client)->createOne(['user_id' => null, ...$person]) : null;
    $factory = Invitation::factory();
    $factory = match (true) {
        $contact !== null => $factory->forContact($contact),
        $kind === 'エージェント' => $factory->forAgent(),
        default => $factory,
    };
    [$path, $heading] = match (true) {
        $contact !== null => ["/agent/clients/{$client->id}", $client->name],
        $kind === 'エージェント' => ['/owner/agents', 'エージェント'],
        default => ['/agent/engineers', 'エンジニア'],
    };

    foreach ([[InvitationMailResult::Pending, null, '送れたか分からない'], [InvitationMailResult::Failed, InvitationMailReason::Unencrypted, '送れなかった']] as [$result, $reason, $text]) {
        Invitation::query()->delete();
        $factory->mailed($result, $reason, now()->subHour())->createOne($person);
        BrowserMemory::forget();
        $page->navigate($path);
        NarrowJourney::assertScreen($page, $path, $heading);
        $page->assertScript(invitationMailValue('登録リンクのメール').".startsWith('{$text}')")
            ->assertScript(invitationMailValue('氏名'), $person['name']);
        NarrowJourney::assertAction($page, 'main button', '再発行する', tabs: true);
        NarrowJourney::assertAction($page, 'main button', '取り消す', tabs: true);
    }
})->with(['エンジニア', '担当者', 'エージェント']);
