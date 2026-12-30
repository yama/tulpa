<?php

use App\Http\Controllers\Owner\PasswordResetLinkController;
use App\Models\PasswordResetEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Pest\Browser\Api\PendingAwaitablePage;
use Pest\Browser\Execution;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserMemory;
use Tests\Support\MailConfig;
use Tests\Support\NarrowJourney;

// パスワードを忘れてからログインするまでを、本物のブラウザの狭い画面で通す（ExecPlan 026 U5。access-control-and-roles.md「6.9」）。
// 規則の細かい場合分けは tests/Feature の PasswordResetTest・PasswordResetMailTest・PasswordResetOwnerTest

uses(RefreshDatabase::class);

const RESET_JOURNEY_PASSWORD = 'himitsu-no-aikotoba';

const RESET_JOURNEY_LIST = '/owner/password-resets';

/** 開き方（読み込み直しは reload、「戻る」は back_forward） */
const RESET_JOURNEY_NAVIGATION = 'performance.getEntriesByType("navigation")[0].type';

/** 画面にあるリンクの値の数 */
const RESET_JOURNEY_LINKS = '(document.documentElement.textContent.match(/[0-9a-f]{64}/g) ?? []).length';

function hanakoOnResetJourney(): User
{
    return User::factory()->engineer()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com']);
}

/**
 * 外へは送らず、メモリにためる送り方にする。メールのリンクは APP_URL（Pest が、立てたサーバーの URL にする）から作られるので、画面を1つ開いた後に呼ぶ
 */
function keepMailsOnResetJourney(): void
{
    MailConfig::use('array', environment: 'testing', url: config()->string('app.url'));
}

/**
 * ためたメールが $count 通になるまで待ち、最後の1通の宛先と本文を返す
 *
 * @return array{string, string}
 */
function lastMailOnResetJourney(int $count): array
{
    $transport = Mail::mailer('array')->getSymfonyTransport();
    assert($transport instanceof ArrayTransport);
    Execution::instance()->waitForExpectation(fn () => expect($transport->messages())->toHaveCount($count));
    $sent = $transport->messages()->last();
    assert($sent instanceof SentMessage);
    $mail = $sent->getOriginalMessage();
    assert($mail instanceof Email);

    return [implode(',', array_map(fn (Address $to): string => $to->getAddress(), $sent->getEnvelope()->getRecipients())), (string) $mail->getTextBody()];
}

/**
 * ログイン画面を開き、ログインする。$home は着く画面のパスと見出し
 *
 * @param  array{string, string}  $home
 */
function loginOnResetJourney(PendingAwaitablePage $page, string $email, string $password, array $home): void
{
    NarrowJourney::assertScreen($page, '/login', 'Tulpa');
    BrowserActions::enter($page, ['email' => $email, 'password' => $password]);
    NarrowJourney::press($page, 'ログイン', tabs: false);
    NarrowJourney::assertScreen($page, ...$home);
}

/**
 * オーナーが新しいブラウザの狭い画面でログインし、エージェントの一覧から、再設定の一覧を開く
 */
function openListOnResetJourney(bool $dark = false): PendingAwaitablePage
{
    $page = NarrowJourney::open('/login', $dark);
    loginOnResetJourney($page, 'owner@example.com', 'password', ['/agent', 'ダッシュボード']);
    BrowserActions::press($page, 'header a:text-is("エージェント")');
    NarrowJourney::assertScreen($page, '/owner/agents', 'エージェント');
    NarrowJourney::press($page, 'パスワードを忘れた人に再設定リンクを出す（エンジニア・クライアント担当者も）', tabs: true, element: 'a');
    NarrowJourney::assertScreen($page, RESET_JOURNEY_LIST, 'パスワードの再設定');

    return $page;
}

/**
 * 一覧からリンクを出し、応答の画面に出たリンクを返す（ボタンのある人が1人だけのとき）
 */
function issueOnResetJourney(PendingAwaitablePage $page, User $user): string
{
    NarrowJourney::press($page, '再設定リンクを出す', tabs: true);
    NarrowJourney::assertScreen($page, RESET_JOURNEY_LIST.'/'.$user->id, '再設定リンクを出しました');
    NarrowJourney::assertAction($page, 'main button', 'リンクを写す', tabs: true);
    NarrowJourney::assertAction($page, 'main a', 'パスワードの再設定の一覧へ戻る', tabs: true);
    $link = $page->script('document.querySelector("main [x-ref=text]").textContent.trim()');
    assert(is_string($link));
    expect(parse_url($link, PHP_URL_PATH))->toMatch('#^/reset-password/[0-9a-f]{64}$#');

    return $link;
}

/**
 * 開いた再設定の画面で決め直し、ログイン画面から新しいパスワードで入る
 */
function resetAndLoginOnResetJourney(PendingAwaitablePage $page, string $link): void
{
    NarrowJourney::assertScreen($page, (string) parse_url($link, PHP_URL_PATH), 'パスワードの再設定');
    BrowserActions::enter($page, ['email' => 'hanako@example.com', 'password' => RESET_JOURNEY_PASSWORD, 'password_confirmation' => RESET_JOURNEY_PASSWORD]);
    NarrowJourney::press($page, 'パスワードを決め直す', tabs: false);
    NarrowJourney::assertScreen($page, '/login', 'Tulpa');
    $page->assertSee('パスワードを決め直しました。');
    loginOnResetJourney($page, 'hanako@example.com', RESET_JOURNEY_PASSWORD, ['/engineer', 'ホーム']);
    $page->assertScript('document.querySelector("header").textContent.includes("山田 花子")');
}

/**
 * リンクの表と記録の、今の中身（変わっていないことを見る）
 */
function resetRowsOnResetJourney(): string
{
    return DB::table('password_reset_tokens')->get()->toJson().PasswordResetEvent::query()->orderBy('id')->get()->toJson();
}

test('[026 U5] ログイン画面から再設定を頼み、届いたメールのリンクを開いて決め直し、新しいパスワードでログインする', function (bool $dark) {
    hanakoOnResetJourney();
    $page = NarrowJourney::open('/login', $dark);
    NarrowJourney::assertScreen($page, '/login', 'Tulpa');
    keepMailsOnResetJourney();

    NarrowJourney::press($page, 'パスワードを忘れた', tabs: false, element: 'a');
    NarrowJourney::assertScreen($page, '/forgot-password', 'パスワードを忘れたとき');
    NarrowJourney::assertAction($page, 'main a', 'ログイン画面へ戻る', tabs: false);
    BrowserActions::enter($page, ['email' => 'hanako@example.com']);
    NarrowJourney::press($page, 'リンクを送る', tabs: false);
    NarrowJourney::assertScreen($page, '/forgot-password', 'リンクの送信を受け付けました');
    foreach (['もう一度頼む', 'ログイン画面へ戻る'] as $label) {
        NarrowJourney::assertAction($page, 'main a', $label, tabs: false);
    }

    [$to, $text] = lastMailOnResetJourney(1);
    expect($to)->toBe('hanako@example.com')->and(preg_match('~^http\S+/reset-password/[0-9a-f]{64}$~m', $text, $link))->toBe(1);
    BrowserMemory::forget();
    $page->navigate($link[0] ?? '');
    resetAndLoginOnResetJourney($page, $link[0] ?? '');

    [$to, $text] = lastMailOnResetJourney(2);
    expect($to)->toBe('hanako@example.com')->and($text)->toContain('パスワード')
        ->and($text)->not->toContain('://');
})->with(['明るい表示' => [false], '暗い表示' => [true]]);

test('[026 U5] オーナーが出したリンクを、読み込み直しても、作り直されない。本人が別のブラウザで開いて決め直し、ログインすると、一覧に済んだ日時が出る', function (bool $dark) {
    $hanako = hanakoOnResetJourney();
    User::factory()->owner()->createOne(['name' => '大田 社長', 'email' => 'owner@example.com']);
    $owner = openListOnResetJourney($dark);
    keepMailsOnResetJourney();
    $link = issueOnResetJourney($owner, $hanako);
    $rows = resetRowsOnResetJourney();

    // 読み込み直すと、同じ送信がもう一度届いて断られ、一覧に理由が出る
    BrowserMemory::forget();
    $owner->refresh();
    NarrowJourney::assertScreen($owner, RESET_JOURNEY_LIST, 'パスワードの再設定');
    $owner->assertScript(RESET_JOURNEY_NAVIGATION, 'reload')
        ->assertScript('[...document.querySelectorAll("main [role=alert]")].map((alert) => alert.textContent.trim())', [PasswordResetLinkController::ALREADY_ISSUED])
        ->assertScript(RESET_JOURNEY_LINKS, 0);
    expect(resetRowsOnResetJourney())->toBe($rows);

    // ここから、本人の別のブラウザ。オーナーのログインは引き継がない（ログイン中なら、この画面は開けない）
    $other = NarrowJourney::open($link, $dark);
    resetAndLoginOnResetJourney($other, $link);

    BrowserMemory::forget();
    $owner->navigate(RESET_JOURNEY_LIST);
    NarrowJourney::assertScreen($owner, RESET_JOURNEY_LIST, 'パスワードの再設定');
    [$issued, $completed] = PasswordResetEvent::query()->orderBy('id')->limit(2)->get()->map(fn (PasswordResetEvent $event): string => $event->occurred_at->format('Y-m-d H:i'))->all();
    $owner->assertScript('[...document.querySelectorAll("main .card")].find((card) => card.textContent.includes("hanako@example.com")).innerText.split(/\n+/).slice(6)',
        ['代わりに出したリンク', $issued.'（出した人: 大田 社長）', '再設定が済んだ日時', $completed, '済んだことの知らせ', $completed.' 送れました', '再設定リンクを出す']);
})->with(['明るい表示' => [false], '暗い表示' => [true]]);

test('[026 U5] リンクを出した画面から「戻る」と新しい一覧が出て、離れた後に「戻る」でその画面へ戻ろうとしても、リンクは出ず、送り直されもしない', function () {
    $hanako = hanakoOnResetJourney();
    User::factory()->owner()->createOne(['email' => 'owner@example.com']);
    $page = openListOnResetJourney();
    issueOnResetJourney($page, $hanako);
    $rows = resetRowsOnResetJourney();
    // Pest の back() は、着いた先がブラウザのエラーの画面だと、もう1つ前まで戻るので使わない
    $back = function () use ($page): void {
        BrowserMemory::forget();
        $page->script('void setTimeout(() => history.back(), 0)');
        $page->assertScript(RESET_JOURNEY_NAVIGATION, 'back_forward');
    };

    // 一覧は、ブラウザに残した古いものでなく、読み直したもの。誤りは出ない
    $back();
    NarrowJourney::assertScreen($page, RESET_JOURNEY_LIST, 'パスワードの再設定');
    $page->assertScript('document.querySelector("main [name=version]").value', (string) PasswordResetEvent::query()->sole()->id)
        ->assertScript('document.querySelectorAll("main [role=alert]").length', 0);
    expect(resetRowsOnResetJourney())->toBe($rows);

    // もう一度出してから、リンクで一覧へ移り、「戻る」
    $link = issueOnResetJourney($page, $hanako);
    $rows = resetRowsOnResetJourney();
    NarrowJourney::press($page, 'パスワードの再設定の一覧へ戻る', tabs: true, element: 'a');
    NarrowJourney::assertScreen($page, RESET_JOURNEY_LIST, 'パスワードの再設定');
    $back();
    $page->assertScript('document.querySelectorAll("main").length', 0)->assertScript(RESET_JOURNEY_LINKS, 0);
    expect(resetRowsOnResetJourney())->toBe($rows);

    resetAndLoginOnResetJourney(NarrowJourney::open($link), $link);
});

test('[026 U5] 空白の無い長い氏名とメールアドレスと、長いリンクでも、頼む画面・一覧・リンクを出した画面が、狭い画面で横にはみ出さない', function () {
    [$name, $email] = [str_repeat('Abc123', 42), 'n'.str_repeat('a', 63).'@'.implode('.', array_fill(0, 3, str_repeat('b', 60))).'.test'];
    $user = User::factory()->agent()->createOne(['name' => $name, 'email' => $email]);
    User::factory()->owner()->createOne(['name' => str_repeat('Owner1', 42), 'email' => 'owner@example.com']);

    $page = NarrowJourney::open('/forgot-password');
    keepMailsOnResetJourney();
    BrowserActions::enter($page, ['email' => $email]);
    NarrowJourney::assertScreen($page, '/forgot-password', 'パスワードを忘れたとき');
    NarrowJourney::assertAction($page, 'main button', 'リンクを送る', tabs: false);

    $page = openListOnResetJourney();
    // 本番の、長い名前の URL で公開しているとき
    $host = implode('.', array_fill(0, 3, str_repeat('t', 60))).'.example.com';
    app()->detectEnvironment(fn (): string => 'production');
    config(['app.url' => 'https://'.$host]);
    $link = issueOnResetJourney($page, $user);
    expect(parse_url($link, PHP_URL_HOST))->toBe($host);
    $page->assertScript('[...document.querySelectorAll("main dd")].map((dd) => dd.textContent.trim()).slice(0, 2)', [$name, $email]);
    NarrowJourney::press($page, 'パスワードの再設定の一覧へ戻る', tabs: true, element: 'a');
    NarrowJourney::assertScreen($page, RESET_JOURNEY_LIST, 'パスワードの再設定');
    NarrowJourney::assertAction($page, 'main button', '再設定リンクを出す', tabs: true);
});
