<?php

use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\SkillSheet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BrowserActions;
use Tests\Support\NarrowJourney;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;

use function Pest\Laravel\actingAs;

// スキルシートの登録の画面で、登録フォームで送った内容を、押して開き、読んで閉じる（ExecPlan 039 U5）。日付は画面に出ない。
// 中身と、ほかの画面が変わらないことは tests/Feature の EngineerSubmittedDisclosureTest

uses(RefreshDatabase::class);

const SUBMITTED_DISCLOSURE_PATH = '/engineer/profile/skill-sheet/create';

const SUBMITTED_DISCLOSURE_SUMMARY = 'main summary:text-is("送った内容を読む")';

/** 開いているかと、自由記述メモの値が見えているか */
const SUBMITTED_DISCLOSURE_STATE = '[document.querySelector("main details").open, [...document.querySelectorAll("main details dd")].at(-1).checkVisibility({ contentVisibilityAuto: true })]';

/**
 * 登録フォームから入り、正式登録した花子
 *
 * @param  array<string, mixed>  $lead
 */
function submittedDisclosureUser(array $lead = []): User
{
    $user = User::factory()->engineerRoleOnly()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com']);
    Engineer::factory()->for($user)->for(EngineerLead::factory()->state([
        'name' => '山田 花子', 'email' => 'hanako@example.com', 'skills' => 'PHP、Laravel', 'desired_work_style' => '週4日', 'profile_text' => '水曜は連絡が遅れます', ...$lead,
    ]))->createOne();

    return $user;
}

/** 幅 375px・高さ 800px で開いた、ページの先頭から「スキル」の欄の上端までの距離。送らずに、下部のタブにも隠れずに見えることも確かめる */
function submittedDisclosureDistance(User $user): float
{
    actingAs($user);
    $page = visit(SUBMITTED_DISCLOSURE_PATH);
    $page->resize(375, 800)->assertSee('送った内容を読む')
        ->assertScript('document.readyState', 'complete')
        ->assertScript('getComputedStyle(document.documentElement).getPropertyValue("--color-base-100").trim() !== ""')
        ->assertScript('(() => { const top = document.querySelector("[name=skills]").getBoundingClientRect().top; return scrollY === 0 && top > 0 && top < document.querySelector(".dock").getBoundingClientRect().top; })()');

    $distance = $page->script('document.querySelector("[name=skills]").getBoundingClientRect().top');
    expect($distance)->toBeNumeric();

    return is_numeric($distance) ? (float) $distance : 0.0;
}

/** 開閉の状態になるまで待って確かめる */
function submittedDisclosureAssertOpen(PendingAwaitablePage $page, bool $isOpen): void
{
    $page->assertScript(SUBMITTED_DISCLOSURE_STATE, [$isOpen, $isOpen]);
}

test('[039 U5-1] 3つの項目に2000文字ずつ書いていても、狭い画面で、送らずに「スキル」の欄の上端が見え、そこまでの距離は短い内容のときと同じ', function () {
    $long = str_repeat('水曜は連絡が遅れます', 200);
    $short = submittedDisclosureDistance(submittedDisclosureUser());
    $user = User::query()->sole();
    EngineerLead::query()->sole()->forceFill(['skills' => $long, 'desired_work_style' => $long, 'profile_text' => $long])->save();

    expect(submittedDisclosureDistance($user))->toBe($short);
});

test('[039 U5-1][039 U5-3] 本物のログインから、押して開いてメモを読み、閉じて登録できる。入力の誤りで戻ると、入力した文は残り、閉じている', function () {
    submittedDisclosureUser();
    $page = NarrowJourney::open('/login', width: 375);
    BrowserActions::enter($page, ['email' => 'hanako@example.com', 'password' => 'password']);
    BrowserActions::press($page, 'ログイン');
    NarrowJourney::assertScreen($page, '/engineer', 'ホーム', 375);
    BrowserActions::press($page, 'nav:visible :text-is("プロフィール")');
    NarrowJourney::press($page, 'スキルシートを登録する', tabs: true, element: 'a');
    NarrowJourney::assertScreen($page, SUBMITTED_DISCLOSURE_PATH, 'スキルシートの登録', 375);

    submittedDisclosureAssertOpen($page, false);
    NarrowJourney::press($page, '送った内容を読む', tabs: true, element: 'summary');
    submittedDisclosureAssertOpen($page, true);
    $page->assertSee('水曜は連絡が遅れます');
    NarrowJourney::assertScreen($page, SUBMITTED_DISCLOSURE_PATH, 'スキルシートの登録', 375);

    // 開いたまま、「スキル」を空にして送る
    BrowserActions::enter($page, ['skills' => '', 'experience' => '書いた経験']);
    NarrowJourney::press($page, '登録する', tabs: true);
    $page->assertVisible('main [aria-invalid="true"]')->assertValue('[name="experience"]', '書いた経験')->assertValue('[name="skills"]', '');
    submittedDisclosureAssertOpen($page, false);

    NarrowJourney::press($page, '送った内容を読む', tabs: true, element: 'summary');
    submittedDisclosureAssertOpen($page, true);
    NarrowJourney::press($page, '送った内容を読む', tabs: true, element: 'summary');
    submittedDisclosureAssertOpen($page, false);
    BrowserActions::enter($page, ['skills' => 'PHP 8年']);
    NarrowJourney::press($page, '登録する', tabs: true);
    NarrowJourney::assertScreen($page, '/engineer/profile', 'プロフィール', 375);
    expect(SkillSheet::query()->sole()->only(['skills', 'experience']))->toBe(['skills' => 'PHP 8年', 'experience' => '書いた経験']);
});

test('[039 U5-2] JavaScript を切っても、クリックと、Tab で移って Enter か Space で開閉できる。押す所は標準の要素で、三角の印が出る', function () {
    actingAs(submittedDisclosureUser());
    $page = visit(SUBMITTED_DISCLOSURE_PATH, ['javaScriptEnabled' => false]);
    $page->resize(375, 800)->assertVisible(SUBMITTED_DISCLOSURE_SUMMARY)->assertDontSee('水曜は連絡が遅れます');

    $page->click(SUBMITTED_DISCLOSURE_SUMMARY);
    $page->assertSee('水曜は連絡が遅れます')->assertCount('main details[open]', 1);
    $page->click(SUBMITTED_DISCLOSURE_SUMMARY);
    $page->assertDontSee('水曜は連絡が遅れます')->assertCount('main details[open]', 0);

    // 欄から Shift+Tab で戻ると押す所に着き（間に、ほかの移り先が無い）、Tab で欄へ進む。閉じた中身には移らない
    $page->keys('[name="skills"]', ['Shift+Tab']);
    $page->assertCount('main details > summary:first-child:focus', 1);
    // 1つ前へ離れてから、Tab で移る
    $page->keys('main summary:focus', ['Shift+Tab']);
    $page->assertCount('main summary:focus', 0);
    $page->keys('body :focus', ['Tab']);
    $page->assertCount('main details > summary:first-child:focus', 1);
    foreach (['Enter', 'Space'] as $key) {
        $page->keys('main summary:focus', [$key]);
        $page->assertSee('水曜は連絡が遅れます');
        $page->keys('main summary:focus', [$key]);
        $page->assertDontSee('水曜は連絡が遅れます');
    }
    $page->keys('main summary:focus', ['Tab']);
    $page->assertCount('[name="skills"]:focus', 1)
        ->assertScript('[getComputedStyle(document.querySelector("main summary")).display, getComputedStyle(document.querySelector("main summary")).listStyleType]', ['list-item', 'disclosure-closed']);
});

test('[039 U5-6] 空白の無い長いメモを開いても、狭い画面と広い画面で、横にはみ出さない', function (int $width) {
    $memo = 'https://example.com/'.str_repeat('Memo12', 330);
    actingAs(submittedDisclosureUser(['profile_text' => $memo]));
    $page = visit(SUBMITTED_DISCLOSURE_PATH);
    $page->resize($width, 800)->assertVisible(SUBMITTED_DISCLOSURE_SUMMARY);
    $page->click(SUBMITTED_DISCLOSURE_SUMMARY);

    submittedDisclosureAssertOpen($page, true);
    $page->assertScript('[...document.querySelectorAll("main details dd")].at(-1).innerText.trim()', $memo)
        ->assertScript('document.documentElement.scrollWidth <= innerWidth')
        ->assertScript('[...document.querySelectorAll("main dd")].every((dd) => dd.scrollWidth <= dd.clientWidth && dd.getBoundingClientRect().right <= dd.closest(".card").getBoundingClientRect().right)');
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
})->with(['狭い画面' => [375], '広い画面' => [1280]]);
