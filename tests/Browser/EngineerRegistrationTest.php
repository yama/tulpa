<?php

use App\Actions\EngineerLeadFileLimit;
use App\Models\EngineerLead;
use App\Models\EngineerLeadFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserUploads;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;
use Tests\Support\RegistrationForm;
use Tests\Support\WorkReportUploads;

// エンジニアの登録フォームの、ブラウザでしか分からない所（ExecPlan 028 U2）: 送信中のボタン、人には見えない欄、狭い画面。
// 応答の中身は tests/Feature/EngineerRegistrationTest.php。登録から初回連絡までの通しは EngineerLeadJourneyTest

uses(RefreshDatabase::class);

beforeEach(function () {
    // フォームはファイルを含む形で送る（ExecPlan 031 U3）ので、Pest のサーバに本文を読ませる
    BrowserUploads::accept();
    RegistrationForm::config(['company_name' => '見本エージェント'.str_repeat('a', 60), 'privacy_policy_url' => 'https://example.com/'.str_repeat('p', 80)]);
});

/** 横にはみ出していないか */
const REGISTRATION_FITS = 'document.documentElement.scrollWidth <= innerWidth';

/** 送信ボタンを押せないか */
const REGISTRATION_SENDING = 'document.querySelector("main button[type=submit]").disabled';

test('狭い画面で、入力の誤りで戻った後に直して登録できる。どの画面も読めて、横にはみ出さない', function (string $scheme) {
    $page = $scheme === 'dark' ? visit('/engineer-registration')->inDarkMode() : visit('/engineer-registration')->inLightMode();
    $page->resize(375, 800);
    $page->assertScript(REGISTRATION_FITS)->assertScript(REGISTRATION_SENDING, false);
    PageSmoke::assertClean($page);
    Readability::assertClean($page);

    BrowserActions::enter($page, ['name' => '山田 花子', 'email' => 'hanako@example.com', 'years_of_experience' => '八', 'skills' => 'PHP、Laravel']);
    BrowserActions::press($page, 'main button[type=submit]');
    $page->assertSee('経験年数は整数で入力してください。')
        ->assertSee('利用目的を読み、同意の印を付けてください。')
        ->assertScript(REGISTRATION_SENDING, false)
        ->assertScript(REGISTRATION_FITS);
    PageSmoke::assertClean($page);
    Readability::assertClean($page);

    BrowserActions::enter($page, ['years_of_experience' => '8']);
    $page->assertVisible('[name="consent"]')->check('consent');
    BrowserActions::press($page, 'main button[type=submit]');
    $page->assertPathIs('/engineer-registration/received')->assertSee('登録を受け付けました')->assertScript(REGISTRATION_FITS);
    PageSmoke::assertClean($page);
    Readability::assertClean($page);

    expect(EngineerLead::query()->sole()->only(['name', 'years_of_experience']))->toBe(['name' => '山田 花子', 'years_of_experience' => 8]);
})->with(['light', 'dark']);

test('送信中は送信ボタンを押せず、「戻る」で画面が復元されると、また押せる', function () {
    $page = visit('/engineer-registration');
    $page->assertScript(REGISTRATION_SENDING, false);

    // 応答を待っている間の状態を見るため、実際の送信だけを止める
    $page->script('window.addEventListener("submit", (event) => event.preventDefault())');
    $page->click('main button[type=submit]');
    $page->assertScript(REGISTRATION_SENDING, true);

    $page->script('window.dispatchEvent(new PageTransitionEvent("pageshow", { persisted: true }))');
    $page->assertScript(REGISTRATION_SENDING, false);
});

test('人には見えない欄は、描かれず、フォーカスも受けず、読み上げの対象でもない', function () {
    $page = visit('/engineer-registration');

    $page->assertScript('document.querySelector("[name=entry_check]").getClientRects().length', 0)
        ->assertScript('(() => { const field = document.querySelector("[name=entry_check]"); field.focus(); return document.activeElement === field; })()', false)
        ->assertScript('document.querySelector("[name=entry_check]").tabIndex', -1)
        ->assertScript('document.querySelector("[name=entry_check]").closest("[aria-hidden=true]") !== null');
});

test('狭い画面で、選んだファイルが誤りの後に残っていないことが分かり、選び直して登録できる（ExecPlan 031 U3）', function () {
    Storage::fake(EngineerLeadFile::DISK);
    $page = visit('/engineer-registration');
    $page->resize(375, 800);
    BrowserActions::enter($page, ['email' => 'hanako@example.com', 'skills' => 'PHP']);
    BrowserUploads::choose($page, 'file', '職務経歴書.pdf', WorkReportUploads::pdf());
    BrowserActions::press($page, 'main button[type=submit]');
    $page->assertSee('選んだファイルは残っていません。もう一度選んでください。')
        ->assertScript('document.querySelector("[name=file]").files.length', 0)
        ->assertScript(REGISTRATION_FITS);
    PageSmoke::assertClean($page);
    Readability::assertClean($page);

    BrowserActions::enter($page, ['name' => '山田 花子']);
    BrowserUploads::choose($page, 'file', '職務経歴書.pdf', WorkReportUploads::pdf());
    $page->check('consent');
    BrowserActions::press($page, 'main button[type=submit]');
    $page->assertPathIs('/engineer-registration/received')->assertSee('ファイルを受け取りました')->assertScript(REGISTRATION_FITS);
    expect(EngineerLeadFile::query()->sole()->name)->toBe('職務経歴書.pdf');
});

test('[031 U4] 上限を超えるファイルを選ぶと、送る前に欄のそばに出て、送られず、入力は残る。上限ちょうどに替えるか、選択を外すと送れる', function (bool $clears) {
    Storage::fake(EngineerLeadFile::DISK);
    // 動いている PHP の設定に左右されないよう、小さい上限に固定する
    app()->instance(EngineerLeadFileLimit::class, new EngineerLeadFileLimit('20K', '8M', '1', '20'));
    $page = visit('/engineer-registration');
    $page->resize(375, 800);
    BrowserActions::enter($page, ['name' => '山田 花子', 'email' => 'hanako@example.com', 'skills' => 'PHP']);
    $page->check('consent');
    $error = 'document.querySelector("#error-file-warning")?.textContent ?? ""';
    $page->assertScript($error, '');

    BrowserUploads::choose($page, 'file', 'a.pdf', WorkReportUploads::pdf(20 * 1024 + 1));
    $page->assertScript($error, 'ファイルが大きすぎます。1つ 20KB までのファイルを1つ選んでください。')->assertScript(REGISTRATION_FITS);
    PageSmoke::assertClean($page);
    Readability::assertClean($page);

    // 送信が始まれば window.stayed の無い画面に替わる
    $page->script('window.stayed = true');
    $page->click('main button[type=submit]');
    $page->assertScript('[window.stayed, document.activeElement.name]', [true, 'file'])
        ->assertScript(REGISTRATION_SENDING, false)
        ->assertScript('document.querySelector("[name=email]").value', 'hanako@example.com');
    expect(EngineerLead::query()->count())->toBe(0);

    if ($clears) {
        $page->script('(() => { const field = document.querySelector("[name=file]"); field.value = ""; field.dispatchEvent(new Event("change", { bubbles: true })); })()');
    } else {
        BrowserUploads::choose($page, 'file', 'a.pdf', WorkReportUploads::pdf(20 * 1024));
    }
    $page->assertScript($error, '');
    BrowserActions::press($page, 'main button[type=submit]');
    $page->assertPathIs('/engineer-registration/received')->assertSee($clears ? 'ファイルは添えられていません' : 'ファイルを受け取りました');
    expect(EngineerLeadFile::query()->pluck('size')->all())->toBe($clears ? [] : [20 * 1024]);
})->with(['小さいファイルに替える' => [false], '選択を外す' => [true]]);
