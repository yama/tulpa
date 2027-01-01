<?php

use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\InterviewNote;
use App\Models\InterviewSupplement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BrowserClock;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;
use Tests\Support\RegistrationForm;

use function Pest\Laravel\actingAs;

// 見込みエンジニアの一覧・詳細・初回連絡の画面とダッシュボードが、狭い画面で横にはみ出さないこと（ExecPlan 028 U1・U3）。登録から初回連絡までの通しは EngineerLeadJourneyTest

uses(RefreshDatabase::class);

// 「今」は 2027-02-03 10:00 に固定する（期日・補足の日付の例を、いつ実行しても同じに見せる）
beforeEach(fn () => BrowserClock::freeze('2027-02-03 10:00'));

test('登録フォームの設定の足りない所と、空白の無い長い値が出ていても、一覧と詳細は狭い画面で横にはみ出さない', function () {
    config(['engineer_registration' => ['enabled' => true, 'company_name' => null, 'privacy_policy_url' => 'example.com', 'contact' => null]]);
    $long = str_repeat('a', 180);
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子', 'email' => $long.'@example.com', 'residence' => $long, 'desired_work_style' => $long, 'consent_text' => $long]);
    actingAs(User::factory()->agent()->createOne());

    foreach (['/agent/engineers' => 'ENGINEER_REGISTRATION_PRIVACY_POLICY_URL', "/agent/engineer-leads/{$lead->id}" => '希望する働き方'] as $path => $text) {
        $page = visit($path);
        $page->resize(375, 800);
        $page->assertSee($text)->assertScript('document.documentElement.scrollWidth <= innerWidth');
        PageSmoke::assertClean($page);
        Readability::assertClean($page);
    }
});

test('空白の無い長い氏名と候補日時でも、ダッシュボード・詳細・初回連絡の記録・状態の変更・面談の日時・次のアクション期日は、狭い画面で横にはみ出さない', function () {
    $lead = EngineerLead::factory()->createOne(['name' => str_repeat('a', 180), 'email' => str_repeat('b', 60).'@example.com', 'interview_candidates' => str_repeat('c', 500), 'next_action_on' => '2027-01-08']);
    actingAs(User::factory()->agent()->createOne());

    foreach (['/agent' => '初回連絡が未実施の登録者', "/agent/engineer-leads/{$lead->id}" => '担当者を保存する', "/agent/engineer-leads/{$lead->id}/first-contact" => '連絡した日時', "/agent/engineer-leads/{$lead->id}/state" => '今の状態', "/agent/engineer-leads/{$lead->id}/interview" => '面談の候補日時', "/agent/engineer-leads/{$lead->id}/next-action" => '今の期日'] as $path => $text) {
        $page = visit($path);
        $page->resize(375, 800);
        $page->assertSee($text)->assertScript('document.documentElement.scrollWidth <= innerWidth');
        PageSmoke::assertClean($page);
        Readability::assertClean($page);
    }
});

test('[029 U3][029 U4-2] 空白の無い長い候補日時と面談メモがあっても、一覧・詳細・書く画面・本文を消す画面・見込みを消す画面は、狭い画面で横にはみ出さない', function () {
    $agent = User::factory()->agent()->createOne(['name' => str_repeat('d', 180)]);
    $lead = EngineerLead::factory()->createOne(['name' => str_repeat('a', 180), 'interview_candidates' => str_repeat('e', 500), 'next_action_on' => '2027-01-08']);
    $note = InterviewNote::factory()->for($lead)->for($agent, 'author')->createOne(['content' => str_repeat('c', 2000)]);
    InterviewNote::factory()->for($lead)->erased()->create(['erased_by_user_id' => $agent->id]);
    actingAs($agent);
    $path = "/agent/engineer-leads/{$lead->id}";

    foreach (['/agent/engineers' => '2027-01-08', $path => '本文を消す画面へ進む', "{$path}/interview-notes/create" => '紹介の判断に要らない情報', "{$path}/interview-notes/{$note->id}/erasure" => '本文を消す', "{$path}/deletion" => '面談メモ2件も消えます'] as $url => $text) {
        $page = visit($url);
        $page->resize(375, 800);
        $page->assertSee($text)->assertScript('document.documentElement.scrollWidth <= innerWidth');
        PageSmoke::assertClean($page);
        Readability::assertClean($page);
    }
});

test('[028 U5] 空白の無い長い氏名・メールアドレス・メモの重複の候補があっても、ダッシュボード・一覧・詳細・削除の確認は、狭い画面で横にはみ出さない', function () {
    $leads = EngineerLead::factory()->count(2)->create(['name' => str_repeat('a', 180), 'email' => str_repeat('b', 180).'@example.com', 'profile_text' => str_repeat('c', 500)]);
    $path = '/agent/engineer-leads/'.$leads->firstOrFail()->id;
    actingAs(User::factory()->agent()->createOne());

    foreach (['/agent' => '初回連絡が未実施の登録者', '/agent/engineers' => '重複の候補あり', $path => 'この登録を消す画面へ進む', "{$path}/deletion" => 'この登録を消す'] as $url => $text) {
        $page = visit($url);
        $page->resize(375, 800);
        $page->assertSee($text)->assertScript('document.documentElement.scrollWidth <= innerWidth');
        PageSmoke::assertClean($page);
        Readability::assertClean($page);
    }
});

test('[036 U5] 重複の候補・補足の件数・登録の通知の設定の不足が一緒に出ても、一覧とエンジニアの詳細は、狭い画面で横にはみ出さず、件数は横に送らずに読める', function () {
    RegistrationForm::config();
    config(['engineer_registration.notification_address' => 'not-an-address']);
    $leads = EngineerLead::factory()->count(2)->create(['name' => str_repeat('a', 180), 'email' => 'same@example.com']);
    InterviewSupplement::factory()->for($leads->firstOrFail())->fromLink()->count(2)->create(['logged_at' => '2027-02-02 15:30:00']);
    $registered = EngineerLead::factory()->createOne(['email' => 'hanako@example.com']);
    InterviewSupplement::factory()->for($registered)->fromLink()->createOne(['logged_at' => '2027-02-02 15:30:00']);
    $engineer = Engineer::factory()->for($registered)->createOne();
    actingAs(User::factory()->agent()->createOne());

    foreach (['/agent/engineers' => ['重複の候補あり', '通知のメールを送りません', '本人の補足 2件（いちばん新しいもの: 2027-02-02 15:30）'], "/agent/engineers/{$engineer->id}" => ['そのうち1件は、リンクから届いた文です。', '本人の補足 1件（いちばん新しいもの: 2027-02-02 15:30）']] as $url => $texts) {
        $page = visit($url);
        $page->resize(375, 800);
        foreach ($texts as $text) {
            $page->assertSee($text);
        }
        $page->assertScript('document.documentElement.scrollWidth <= innerWidth')
            ->assertScript("(() => { const p = [...document.querySelectorAll('main p')].filter((p) => p.textContent.includes('いちばん新しいもの')); return p.length === 1 && p[0].getBoundingClientRect().right <= innerWidth; })()");
        PageSmoke::assertClean($page);
        Readability::assertClean($page);
    }
});
