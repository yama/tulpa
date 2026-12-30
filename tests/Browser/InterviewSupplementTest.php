<?php

use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BrowserActions;
use Tests\Support\NarrowJourney;

// 面談の補足を、狭い画面で本人が書き、エージェントが読む。空白の無い長い値でも横にはみ出さない（ExecPlan 034 U3）。規則の細かい場合分けは
// InterviewSupplementTest（Feature）

uses(RefreshDatabase::class);

test('[034 U3] 狭い画面で、花子が空白の無い長い補足を書いてプロフィールで読み、エージェントが見込みの詳細で読む。どの画面も横にはみ出さない', function () {
    $text = "チームの設計の経験\n".str_repeat('Abc123', 40);
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com']);
    $user = User::factory()->engineerRoleOnly()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com']);
    $engineer = Engineer::factory()->for($user)->for($lead)->createOne();
    $shown = '[...document.querySelectorAll("main section")].filter((section) => ["面談の補足", "本人の補足"].includes(section.querySelector("h2").textContent)).map((section) => [...section.querySelectorAll("dd")].at(-1).innerText)';

    $page = NarrowJourney::open('/login');
    BrowserActions::enter($page, ['email' => 'hanako@example.com', 'password' => 'password']);
    BrowserActions::press($page, 'ログイン');
    NarrowJourney::assertScreen($page, '/engineer', 'ホーム');
    BrowserActions::press($page, 'nav:visible :text-is("プロフィール")');
    NarrowJourney::assertScreen($page, '/engineer/profile', 'プロフィール');
    NarrowJourney::press($page, '面談の補足を書く', tabs: true, element: 'a');
    NarrowJourney::assertScreen($page, '/engineer/profile/interview-supplements/create', '面談の補足を書く');
    BrowserActions::enter($page, ['content' => $text]);
    NarrowJourney::press($page, '保存する', tabs: true);
    NarrowJourney::assertScreen($page, '/engineer/profile', 'プロフィール');
    $page->assertSee('面談の補足を保存しました。')->assertScript($shown, [$text]);

    $agent = NarrowJourney::open('/login');
    BrowserActions::enter($agent, ['email' => User::factory()->agent()->createOne()->email, 'password' => 'password']);
    BrowserActions::press($agent, 'ログイン');
    NarrowJourney::assertScreen($agent, '/agent', 'ダッシュボード');
    $agent->navigate("/agent/engineers/{$engineer->id}");
    NarrowJourney::assertScreen($agent, "/agent/engineers/{$engineer->id}", '山田 花子');
    NarrowJourney::press($agent, '見込みエンジニアの詳細で読む', tabs: true, element: 'a');
    NarrowJourney::assertScreen($agent, "/agent/engineer-leads/{$lead->id}", '山田 花子');
    $agent->assertScript($shown, [$text]);
});
