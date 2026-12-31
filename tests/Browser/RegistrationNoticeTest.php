<?php

use App\Enums\EngineerLeadMailReason;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserUploads;
use Tests\Support\MailConfig;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;
use Tests\Support\RegistrationForm;
use Tests\Support\RegistrationMails;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertDatabaseCount;

// 新規登録の通知と受付完了メールの結果・宛先・受付の画面を、狭い画面で読める（ExecPlan 033 U1・U2）。登録から送り直しまでの通しは U4

uses(RefreshDatabase::class);

test('狭い画面で、見込みの詳細の「登録のメール」の結果と、一覧の通知の宛先か送らない理由を読めて、横にはみ出さない', function (string $address, Closure $record, string $result, string $state) {
    RegistrationForm::config(['notification_address' => $address]);
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com']);
    $record($lead);
    actingAs(User::factory()->agent()->createOne(['name' => '佐藤']));

    foreach ([route('agent.engineers.leads.show', $lead, absolute: false) => $result, route('agent.engineers.index', absolute: false) => $state] as $url => $text) {
        $page = visit($url);
        $page->resize(375, 800)->assertSee($text)->assertScript('document.documentElement.scrollWidth <= innerWidth');
        PageSmoke::assertClean($page);
        Readability::assertClean($page);
    }
})->with([
    '送った' => ['leads@example.com', fn (EngineerLead $lead) => EngineerLeadMail::factory()->for($lead)->createOne(), '送った', 'leads@example.com へメールで送ります。'],
    '送れなかった・長い共有アドレス' => [str_repeat('a', 64).'@example.com', fn (EngineerLead $lead) => EngineerLeadMail::factory()->for($lead)->failed(EngineerLeadMailReason::Undelivered)->createOne(), '送れなかった（送信サーバーへ渡せませんでした）', 'へメールで送ります。'],
    '送らなかった' => ['leads', fn (EngineerLead $lead) => EngineerLeadMail::factory()->for($lead)->skipped(EngineerLeadMailReason::AddressInvalid)->createOne(), '送らなかった（共有アドレスの形が違います）', '通知のメールを送りません。'],
]);

test('狭い画面で登録すると、受付の画面に受付のメールのことが出て、詳細に2通の結果が並び、上限の理由も読めて、横にはみ出さない', function () {
    RegistrationForm::config(['notification_address' => 'leads@example.com']);
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');

    // フォームはファイルを含む形で送るので、Pest のサーバに本文を読ませる
    BrowserUploads::accept();
    $page = visit('/engineer-registration');
    $page->resize(375, 800);
    BrowserActions::enter($page, ['name' => '山田 花子', 'email' => 'hanako@example.com', 'skills' => 'PHP']);
    $page->check('consent');
    BrowserActions::press($page, 'main button[type=submit]');
    $page->assertPathIs('/engineer-registration/received')
        ->assertSee('入力されたメールアドレスへ、受付のメールを送ります。届かないことがありますが、登録は済んでいます。')
        ->assertScript('document.documentElement.scrollWidth <= innerWidth');
    PageSmoke::assertClean($page);
    Readability::assertClean($page);

    assertDatabaseCount('engineer_lead_mails', 2);
    $lead = EngineerLead::query()->sole();
    actingAs(User::factory()->agent()->createOne(['name' => '佐藤']));
    expect(RegistrationMails::shown($lead))->toBe(['受付完了メール' => '送った', '新規登録の通知' => '送った']);
    $url = route('agent.engineers.leads.show', $lead, absolute: false);
    $detail = visit($url);
    $detail->resize(375, 800)->assertSee('受付完了メール')->assertSee('新規登録の通知');

    EngineerLeadMail::query()->where('type', 'registration_acknowledgement')->update(['result' => 'skipped', 'reason' => 'limit_reached']);
    $limited = visit($url);
    $limited->resize(375, 800)->assertSee('送らなかった（同じメールアドレスへ送る上限（24時間に2通）に達しています）')->assertScript('document.documentElement.scrollWidth <= innerWidth');
    PageSmoke::assertClean($limited);
    Readability::assertClean($limited);
});

test('狭い画面で、ダッシュボードの2つの表示から詳細へ進み、受付完了メールを送り直せる。送れない設定の理由も読めて、横にはみ出さない', function () {
    // 空白の無い長い共有アドレスでも、画面を横に広げない
    RegistrationForm::config(['notification_address' => str_repeat('a', 64).'@example.com']);
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com']);
    EngineerLeadMail::factory()->for($lead)->failed()->createOne();
    EngineerLeadMail::factory()->for($lead)->acknowledgement()->failed(EngineerLeadMailReason::Unencrypted)->createOne();
    actingAs(User::factory()->agent()->createOne(['name' => '佐藤']));
    $check = function (PendingAwaitablePage $page): void {
        $page->assertScript('document.documentElement.scrollWidth <= innerWidth');
        PageSmoke::assertClean($page);
        Readability::assertClean($page);
    };

    $page = visit('/agent');
    $page->resize(375, 800)->assertSee('の登録の通知を、共有アドレスへ送れませんでした。')->assertSee('受付のメールを送れませんでした');
    $check($page);

    // actingAs のログインはメモリにあるので、それを捨てる BrowserActions::press() は使わない
    $page->assertVisible("a[href$='/agent/engineer-leads/{$lead->id}']")->click("a[href$='/agent/engineer-leads/{$lead->id}']");
    $page->assertPathIs("/agent/engineer-leads/{$lead->id}")->assertSee('受付完了メールを送り直す');
    $check($page);

    $page->assertVisible('form[action$="/acknowledgement"] button')->click('form[action$="/acknowledgement"] button');
    $page->assertSee('受付完了メールを送りました。')->assertSee('送った人');
    $check($page);
    expect($lead->mails()->count())->toBe(3);

    MailConfig::use('smtp', environment: 'local', url: 'https://tulpa.example.com');
    $blocked = visit("/agent/engineer-leads/{$lead->id}");
    $blocked->resize(375, 800)->assertSee('メールを送れない設定なので、受付完了メールを送り直せません。');
    $check($blocked);
});
