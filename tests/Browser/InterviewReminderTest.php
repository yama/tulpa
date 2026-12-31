<?php

use App\Enums\EngineerLeadMailReason;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\PendingAwaitablePage;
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
