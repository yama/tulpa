<?php

use App\Models\EngineerLead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserMemory;
use Tests\Support\BrowserUploads;
use Tests\Support\MailConfig;
use Tests\Support\PageSmoke;
use Tests\Support\RegistrationForm;
use Tests\Support\WorkReportUploads;

// ログイン無しで個人の情報を書くフォームを送り終えた後に「戻る」を押しても、書いた値が欄に出ないこと（x-sent-form-clear）。同じ端末を使う次の人に見せない。
// 面談の補足は InterviewSupplementLinkJourneyTest が見る。招待の登録と、パスワードを決め直す画面は、使い終えたリンクの画面になる

uses(RefreshDatabase::class);

beforeEach(function () {
    BrowserUploads::accept();
    RegistrationForm::config();
});

const SENT_FORM_VALUES = ['name' => '山田 花子', 'email' => 'hanako@example.com', 'residence' => '東京都', 'years_of_experience' => '8', 'skills' => 'PHP、Laravel', 'desired_work_style' => '週4日', 'profile_text' => '3月から参加できます'];

/** 値の入っている欄の名前と値、付いている印 */
const SENT_FORM_FILLED = <<<'JS'
    [...document.querySelectorAll('main input:not([type=hidden]), main textarea')]
        .filter((field) => field.type === 'checkbox' ? field.checked : field.value !== '').map((field) => `${field.name}=${field.value}`)
    JS;

/**
 * ブラウザの「戻る」を押し、画面のスクリプトが動き終わるまで待つ。$path は着く画面
 */
function backToSentForm(PendingAwaitablePage $page, string $path, string $heading): void
{
    BrowserMemory::forget();
    $page->script('void setTimeout(() => history.back(), 0)');
    $page->assertScript('[performance.getEntriesByType("navigation")[0].type, location.pathname, document.querySelector("h1")?.textContent.trim(), document.readyState]', ['back_forward', $path, $heading, 'complete'])
        // pageshow は、読み込みが終わった直後に起きる
        ->assertScript('new Promise((resolve) => setTimeout(() => resolve(performance.getEntriesByType("navigation")[0].loadEventEnd > 0), 100))');
}

/**
 * 登録フォームに全部書いて送る
 *
 * @param  array<string, string>  $values
 */
function sendRegistrationForm(PendingAwaitablePage $page, array $values = SENT_FORM_VALUES): void
{
    BrowserActions::enter($page, $values);
    $page->check('consent');
    BrowserActions::press($page, 'main button[type=submit]');
}

test('登録を受け付けた後に「戻る」を押すと、登録フォームは空で出て、また書いて送れる。氏名とメールアドレスの入力の補助は残る', function () {
    $page = visit('/engineer-registration');
    BrowserUploads::choose($page, 'file', '職務経歴書.pdf', WorkReportUploads::pdf());
    sendRegistrationForm($page);
    $page->assertPathIs('/engineer-registration/received')->assertSee('登録を受け付けました');

    backToSentForm($page, '/engineer-registration', 'エンジニアの登録');
    $page->assertScript(SENT_FORM_FILLED, [])
        ->assertScript('["name", "email"].map((name) => document.querySelector(`[name=${name}]`).autocomplete)', ['name', 'email'])
        ->assertScript('document.querySelector("main button[type=submit]").disabled', false);
    PageSmoke::assertClean($page);

    // 次の人が、戻った画面から送れる
    sendRegistrationForm($page, [...SENT_FORM_VALUES, 'name' => '鈴木 一郎', 'email' => 'ichiro@example.com']);
    $page->assertPathIs('/engineer-registration/received')->assertSee('登録を受け付けました');
    expect(EngineerLead::query()->orderBy('id')->pluck('name')->all())->toBe(['山田 花子', '鈴木 一郎']);
});

test('入力の誤りで戻った画面には書いた値が残り、直して送った後は、「戻る」を重ねても、直す前の画面まで空で出る', function () {
    $page = visit('/engineer-registration');
    BrowserActions::enter($page, [...SENT_FORM_VALUES, 'years_of_experience' => '八']);
    BrowserActions::press($page, 'main button[type=submit]');
    $page->assertSee('経験年数は整数で入力してください。')
        ->assertScript(SENT_FORM_FILLED, array_map(fn (string $name, string $value): string => "{$name}={$value}", array_keys(SENT_FORM_VALUES), [...SENT_FORM_VALUES, 'years_of_experience' => '八']));

    BrowserActions::enter($page, ['years_of_experience' => '8']);
    $page->check('consent');
    BrowserActions::press($page, 'main button[type=submit]');
    $page->assertPathIs('/engineer-registration/received')->assertSee('登録を受け付けました');

    foreach (['直した画面', '直す前の画面'] as $_) {
        backToSentForm($page, '/engineer-registration', 'エンジニアの登録');
        $page->assertScript(SENT_FORM_FILLED, []);
    }
});

test('送る前に別の画面へ行って「戻る」と、書いた値は残る', function () {
    $page = visit('/engineer-registration');
    BrowserActions::enter($page, SENT_FORM_VALUES);
    BrowserMemory::forget();
    $page->navigate('/login');
    $page->assertPathIs('/login');

    backToSentForm($page, '/engineer-registration', 'エンジニアの登録');
    $page->assertScript(SENT_FORM_FILLED, array_map(fn (string $name, string $value): string => "{$name}={$value}", array_keys(SENT_FORM_VALUES), SENT_FORM_VALUES));
});

test('送り終えた後に新しく開いて書いた値は、画面がそのまま復元されたときだけ消え、入力の誤りでは残る', function () {
    $page = visit('/engineer-registration');
    sendRegistrationForm($page);
    $page->assertPathIs('/engineer-registration/received')->assertSee('登録を受け付けました');
    BrowserActions::press($page, 'main a:text-is("登録フォームへ戻る")');
    $page->assertPathIs('/engineer-registration');
    BrowserActions::enter($page, ['name' => '鈴木 一郎']);
    BrowserActions::press($page, 'main button[type=submit]');
    $page->assertSee('まだ登録していません。')->assertScript(SENT_FORM_FILLED, ['name=鈴木 一郎']);

    // ブラウザが、読み直さずに前の画面を復元したとき。画面のスクリプトが動き出してから起こす
    $page->assertScript('document.readyState', 'complete')->assertScript('document.querySelector("main form")._x_dataStack !== undefined');
    $page->script('window.dispatchEvent(new PageTransitionEvent("pageshow", { persisted: true }))');
    $page->assertScript(SENT_FORM_FILLED, []);
});

test('パスワードの再設定を頼んだ後に「戻る」を押すと、メールアドレスの欄は空で出る。入力の誤りでは残る', function () {
    $page = visit('/forgot-password');
    MailConfig::use('array', environment: 'testing', url: config()->string('app.url'));
    BrowserActions::enter($page, ['email' => 'hanako']);
    BrowserActions::press($page, 'main button[type=submit]');
    $page->assertVisible('#error-email')->assertScript(SENT_FORM_FILLED, ['email=hanako']);

    BrowserActions::enter($page, ['email' => 'hanako@example.com']);
    BrowserActions::press($page, 'main button[type=submit]');
    $page->assertSee('リンクの送信を受け付けました');

    foreach (['直した画面', '直す前の画面'] as $_) {
        backToSentForm($page, '/forgot-password', 'パスワードを忘れたとき');
        $page->assertScript(SENT_FORM_FILLED, [])->assertScript('document.querySelector("[name=email]").autocomplete', 'username');
    }
    PageSmoke::assertClean($page);
});
