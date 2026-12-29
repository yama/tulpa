<?php

use App\Models\EngineerLead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;

use function Pest\Laravel\actingAs;

// 見込みエンジニアの一覧と詳細が、狭い画面で横にはみ出さないこと（ExecPlan 028 U1）。登録から初回連絡までの通しは U5 で足す

uses(RefreshDatabase::class);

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
