<?php

use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\SkillSheet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BrowserActions;
use Tests\Support\NarrowJourney;

// 本人のプロフィールの「登録フォームで送った内容」と、本人に見せていないことの出る見込みエンジニアの詳細が、空白の無い長い値でも、狭い画面で
// 横にはみ出さない（ExecPlan 034 U1）。送ったスキルの入った、スキルシートの登録の画面も見る（同 U2）。出る値と、出してはいけない値は EngineerSubmittedContentTest（Feature）

uses(RefreshDatabase::class);

test('[034 U1] 空白の無い長い値でも、狭い画面の本人のプロフィールと見込みエンジニアの詳細が横にはみ出さない', function () {
    $long = str_repeat('Abc123', 40);
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com', 'residence' => $long, 'years_of_experience' => 8, 'skills' => $long, 'desired_work_style' => $long, 'profile_text' => "https://example.com/{$long}"]);
    $user = User::factory()->engineerRoleOnly()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com']);
    Engineer::factory()->for($user)->for($lead)->createOne();

    $page = NarrowJourney::open('/login');
    BrowserActions::enter($page, ['email' => 'hanako@example.com', 'password' => 'password']);
    BrowserActions::press($page, 'ログイン');
    NarrowJourney::assertScreen($page, '/engineer', 'ホーム');
    BrowserActions::press($page, 'nav:visible :text-is("プロフィール")');
    NarrowJourney::assertScreen($page, '/engineer/profile', 'プロフィール');
    $page->assertScript('[...document.querySelectorAll("main dt")].map((dt) => dt.textContent)', ['氏名', 'メールアドレス', '居住地', '経験年数', '登録時のスキル', '希望する働き方', '自由記述メモ'])
        ->assertScript('document.querySelectorAll("main dd a").length', 0);

    // 担当者の画面（別のブラウザ）。メールアドレスが違うので、本人に見せていない
    $lead->update(['email' => 'hanako@example.net']);
    $agent = NarrowJourney::open('/login');
    BrowserActions::enter($agent, ['email' => User::factory()->agent()->createOne()->email, 'password' => 'password']);
    BrowserActions::press($agent, 'ログイン');
    NarrowJourney::assertScreen($agent, '/agent', 'ダッシュボード');
    $agent->navigate("/agent/engineer-leads/{$lead->id}");
    NarrowJourney::assertScreen($agent, "/agent/engineer-leads/{$lead->id}", '山田 花子');
    $agent->assertSee('登録内容は本人に見せていません。');
});

test('[034 U2] 改行・<b>・空白の無い長い値を含むスキルが、本物のブラウザの登録の画面の欄にそのまま入り、直さずに保存でき、狭い画面で横にはみ出さない', function () {
    $skills = "<b>PHP</b> </textarea> & \"Laravel\"\n\n".str_repeat('Abc123', 40)."\nGo";
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com', 'skills' => $skills]);
    $user = User::factory()->engineerRoleOnly()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com']);
    Engineer::factory()->for($user)->for($lead)->createOne();

    $page = NarrowJourney::open('/login');
    BrowserActions::enter($page, ['email' => 'hanako@example.com', 'password' => 'password']);
    BrowserActions::press($page, 'ログイン');
    NarrowJourney::assertScreen($page, '/engineer', 'ホーム');
    BrowserActions::press($page, 'nav:visible :text-is("プロフィール")');
    NarrowJourney::press($page, 'スキルシートを登録する', tabs: true, element: 'a');
    NarrowJourney::assertScreen($page, '/engineer/profile/skill-sheet/create', 'スキルシートの登録');
    $page->assertScript('[...document.querySelectorAll("main textarea")].map((textarea) => textarea.value)', [$skills, '', '']);

    NarrowJourney::press($page, '登録する', tabs: true);
    NarrowJourney::assertScreen($page, '/engineer/profile', 'プロフィール');
    expect(SkillSheet::query()->sole()->skills)->toBe($skills);
});
