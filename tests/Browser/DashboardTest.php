<?php

use App\Models\Contract;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\DashboardStates;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;
use Tests\Support\RegistrationForm;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

// ダッシュボードのまとめから中身へ移れることと、ダッシュボードとエンジニアの一覧の表が、狭い画面で読めること（ExecPlan 039 U1）。
// 中身の文と件数は tests/Feature/DashboardTasksTest.php

uses(RefreshDatabase::class);

beforeEach(function () {
    RegistrationForm::config();
    travelTo(CarbonImmutable::parse(DashboardStates::NOW, 'Asia/Tokyo'));
    actingAs(User::factory()->agent()->createOne(['name' => '佐藤']));
});

test('[039 U1-1] まとめの「初回連絡が未実施の登録者」を押すと、同じ画面のその見出しが見える所へ移る', function (int $width) {
    DashboardStates::reports(30);
    DashboardStates::leads(21);
    $heading = '(() => { const top = document.querySelector("#first-contacts h2").getBoundingClientRect().top; return top >= 0 && top < innerHeight / 2; })()';

    $page = visit('/agent');
    $page->resize($width, 800)->assertSee('初回連絡が未実施の登録者 21人')
        ->assertScript($heading, false)
        ->click('main nav a:text-is("初回連絡が未実施の登録者 21人")')
        ->assertScript($heading)
        ->assertScript('location.pathname + location.hash', '/agent#first-contacts');
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
})->with(['狭い画面' => [375], '広い画面' => [1280]]);

/** 表の欄の文字が、何行に折れているか（文字ごとの上端の種類の数） */
const DASHBOARD_LINES = <<<'JS'
    (text) => {
        const cell = [...document.querySelectorAll('main td')].find((td) => td.textContent.trim() === text);
        const walker = document.createTreeWalker(cell, NodeFilter.SHOW_TEXT);
        const tops = new Set();
        while (walker.nextNode()) {
            for (let i = 0; i < walker.currentNode.length; i++) {
                const range = document.createRange();
                range.setStart(walker.currentNode, i);
                range.setEnd(walker.currentNode, i + 1);
                range.getClientRects().length > 0 && range.toString().trim() !== '' && tops.add(Math.round(range.getBoundingClientRect().top));
            }
        }
        return tops.size;
    }
    JS;

test('[039 U1-11] 幅 375px で、登録日時が1行に収まり、表だけが横に送れる', function () {
    DashboardStates::leads(1);
    // 表が画面より広く、列を詰めようとする状態にする（短い値だけでは、折れる場面にならない）
    EngineerLead::query()->sole()->forceFill(['assigned_agent_id' => User::factory()->agent()->createOne(['name' => '長宗我部権左衛門之丞盛親'])->id])->save();

    $page = visit('/agent');
    $page->resize(375, 800)->assertSee('全部で1人です。')
        ->assertScript('(({ scrollWidth, clientWidth }) => scrollWidth > clientWidth)(document.querySelector("main table").parentElement)')
        ->assertScript('('.DASHBOARD_LINES.')("2027-02-10 09:15")', 1)
        ->assertScript('getComputedStyle(document.querySelector("main table").parentElement).overflowX', 'auto')
        ->assertScript('document.documentElement.scrollWidth <= innerWidth');
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
});

test('[039 U1-11] 幅 375px のエンジニアの一覧で、60文字のメールアドレスの人がいても、氏名と「稼働中」が1文字ずつ折れない', function () {
    $user = User::factory()->engineerRoleOnly()->createOne(['name' => '山田 花子', 'email' => str_repeat('a', 48).'@example.com']);
    Contract::factory()->for(Engineer::factory()->for($user)->createOne())->createOne(['start_date' => '2027-01-01', 'end_date' => '2027-04-30']);

    $page = visit('/agent/engineers');
    $page->resize(375, 800)->assertSee('山田 花子')
        // 氏名は、姓と名の間でだけ折れてよい
        ->assertScript('('.DASHBOARD_LINES.')("山田 花子") <= 2')
        ->assertScript('('.DASHBOARD_LINES.')("稼働中")', 1)
        ->assertScript('document.documentElement.scrollWidth <= innerWidth');
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
});

test('[039 U2-1] 狭い画面と広い画面で、「はじめに」のリンクがどれも、送らずに押せる', function (int $width) {
    actingAs(User::factory()->owner()->createOne(['name' => '高橋']));

    $page = visit('/agent');
    $page->resize($width, 800)->assertSee('はじめに')
        ->assertScript(<<<'JS'
            [...document.querySelectorAll('main section li a')].map((link) => {
                const rect = link.getBoundingClientRect();
                return link.contains(document.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2));
            })
            JS, [true, true, true])
        ->assertScript('document.documentElement.scrollWidth <= innerWidth');
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
    $page->click('main a:text-is("エージェントを招待する")')->assertPathIs('/owner/agents/invitations/create');
})->with(['狭い画面' => [375], '広い画面' => [1280]]);
