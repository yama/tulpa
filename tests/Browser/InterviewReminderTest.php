<?php

use App\Enums\EngineerLeadMailReason;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BrowserActions;
use Tests\Support\InterviewReminders;
use Tests\Support\MailConfig;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;
use Tests\Support\RegistrationForm;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

// 面談のリマインダーの宛先・ボタン・結果・送れない理由を、狭い画面で読めて押せる（ExecPlan 038 U1）。ダッシュボードからの通しは U5

uses(RefreshDatabase::class);

test('狭い画面で、見込みの詳細から面談のリマインダーを送り、結果と、送れない理由を読めて、横にはみ出さない', function (Closure $assignee, string $before) {
    travelTo(CarbonImmutable::parse('2027-01-14 08:30:00', 'Asia/Tokyo'));
    RegistrationForm::config(['notification_address' => 'leads@example.com']);
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
    /** @var User|null $user */
    $user = $assignee();
    $lead = InterviewReminders::lead($user);
    actingAs(User::factory()->agent()->createOne(['name' => '鈴木']));
    $open = function (EngineerLead $lead, string $text): PendingAwaitablePage {
        $page = visit(route('agent.engineers.leads.show', $lead, absolute: false));
        $page->resize(375, 800)->assertSee($text);

        return $page;
    };
    $check = function (PendingAwaitablePage $page): void {
        $page->assertScript('document.documentElement.scrollWidth <= innerWidth');
        PageSmoke::assertClean($page);
        Readability::assertClean($page);
    };

    $page = $open($lead, $before);
    $check($page);
    $page->assertVisible('form[action$="/interview-reminder"] button')->click('form[action$="/interview-reminder"] button');
    $page->assertSee('面談のリマインダーを送りました。')->assertSee('2027-01-14 10:00 の面談')->assertSee('今の確定日時の面談のリマインダーは、送ってあります。');
    $check($page);

    // 知らせる相手が居ない見込みの、送れない理由と直し方
    RegistrationForm::config(['notification_address' => str_repeat('a', 64)]);
    $check($open(InterviewReminders::lead(), '知らせる相手が居ないので、リマインダーを送れません。'));
})->with([
    '担当者へ' => [fn () => InterviewReminders::sato(), '担当者の佐藤へ、2027-01-14 10:00 の面談の予定があることを、メールで知らせます。'],
    '共有アドレスへ' => [fn () => null, '担当者が未定なので、共有アドレスへ、2027-01-14 10:00 の面談の予定があることを、メールで知らせます。'],
]);

test('狭い画面で、送り方を変える画面の宛先と文の見本を読んで、「本人へ送る」に変えられ、長い会社名でも横にはみ出さない', function (string $company, string $contact) {
    travelTo(CarbonImmutable::parse('2027-01-13 10:00:00', 'Asia/Tokyo'));
    RegistrationForm::config(['company_name' => $company, 'contact' => $contact]);
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    actingAs(User::factory()->agent()->createOne(['name' => '鈴木']));

    $page = visit(route('agent.engineers.leads.show', $lead, absolute: false));
    $page->resize(375, 800)->click('リマインダーの送り方を変える');
    $page->assertSee('hanako@example.com（本人）')->assertSee('担当者の佐藤')->assertDontSee('sato@example.com')->assertSee($company)->assertSee($contact)
        ->assertScript('document.documentElement.scrollWidth <= innerWidth');
    PageSmoke::assertClean($page);
    Readability::assertClean($page);

    $page->select('reminder_mode', 'lead')->press('保存する');
    $page->assertSee('リマインダーの送り方を「本人へ送る」にしました。')->assertSee('本人（hanako@example.com）へ、')
        ->assertScript('document.documentElement.scrollWidth <= innerWidth');
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
})->with(['例の値' => ['見本エージェント', 'contact@example.com'], '空白の無い長い値' => [str_repeat('a', 120), str_repeat('b', 120)]]);

test('狭い画面のダッシュボードで「今日の面談」を読み、氏名から詳細へ進め、長い氏名と結果でも画面は横にはみ出さない', function (string $name, string $agent) {
    travelTo(CarbonImmutable::parse('2027-01-14 08:30:00', 'Asia/Tokyo'));
    RegistrationForm::config();
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
    $lead = InterviewReminders::lead(User::factory()->agent()->createOne(['name' => $agent, 'is_active' => false]), ['name' => $name]);
    EngineerLeadMail::factory()->for($lead)->agentReminder('2027-01-14 10:00:00')->skipped(EngineerLeadMailReason::RecipientMissing)->createOne();
    actingAs(User::factory()->agent()->createOne(['name' => '鈴木']));

    $page = visit('/agent');
    $page->resize(375, 800)->assertSee('今日の面談')->assertSee('送らなかった（知らせる相手が居ません（担当者にも共有アドレスにも送れません））')
        ->assertScript('document.documentElement.scrollWidth <= innerWidth');
    PageSmoke::assertClean($page);
    Readability::assertClean($page);

    $page->click('section:has(h2:text-is("今日の面談")) a')->assertPathIs("/agent/engineer-leads/{$lead->id}")->assertSee('面談のリマインダー');
})->with(['例の値' => ['山田 花子', '佐藤'], '空白の無い長い値' => [str_repeat('a', 180), str_repeat('d', 180)]]);

test('[038 U5-2] 狭い画面で、「今日の面談」から詳細へ進み、送り方を「本人へ送る」に変え、手で送って結果を見る。主なボタンは下部のタブに隠れない', function () {
    travelTo(CarbonImmutable::parse('2027-01-14 08:30:00', 'Asia/Tokyo'));
    RegistrationForm::config();
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    User::factory()->agent()->createOne(['name' => '鈴木', 'email' => 'suzuki@example.com']);
    $check = function (PendingAwaitablePage $page, ?string $button = null): void {
        $page->assertScript('document.documentElement.scrollWidth <= innerWidth');
        PageSmoke::assertClean($page);
        Readability::assertClean($page);
        if ($button !== null) {
            // キーボードで移ったとき、送られた先でタブの上に全部見え、真ん中を押すとそのボタンに当たる
            $page->assertScript(<<<JS
                (() => {
                    const buttons = [...document.querySelectorAll('main button')].filter((each) => each.textContent.trim() === '{$button}');
                    window.scrollTo(0, 0);
                    buttons[0]?.focus();
                    const [rect, tabs] = [buttons[0]?.getBoundingClientRect(), document.querySelector('.dock').getBoundingClientRect()];
                    return buttons.length === 1 && rect.top >= 0 && rect.bottom <= tabs.top && tabs.height > 0
                        && buttons[0].contains(document.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2));
                })()
                JS);
        }
    };

    $page = visit('/login');
    $page->resize(375, 800);
    BrowserActions::enter($page, ['email' => 'suzuki@example.com', 'password' => 'password']);
    BrowserActions::press($page, 'main button:text-is("ログイン")');
    $page->assertPathIs('/agent')->assertSee('まだ送っていません');
    $check($page);
    BrowserActions::press($page, 'section:has(h2:text-is("今日の面談")) a');
    $page->assertPathIs("/agent/engineer-leads/{$lead->id}");
    $check($page, 'リマインダーを送る');

    BrowserActions::press($page, 'main a:text-is("リマインダーの送り方を変える")');
    $page->assertSee('hanako@example.com（本人）');
    $check($page, '保存する');
    BrowserActions::enter($page, [], ['reminder_mode' => 'lead']);
    BrowserActions::press($page, 'main button:text-is("保存する")');
    $page->assertSee('リマインダーの送り方を「本人へ送る」にしました。')->assertSee('本人（hanako@example.com）へ、');
    $check($page, 'リマインダーを送る');

    BrowserActions::press($page, 'main button:text-is("リマインダーを送る")');
    $page->assertSee('面談のリマインダーを送りました。')->assertSee('本人へ')->assertSee('2027-01-14 10:00 の面談')->assertSee('送ってあります。');
    $check($page);
    BrowserActions::press($page, 'nav:visible :text-is("ダッシュボード")');
    $page->assertPathIs('/agent')->assertSee('送った')->assertDontSee('まだ送っていません');
    $check($page);
});
