<?php

use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\InterviewSupplement;
use App\Models\SkillSheet;
use App\Models\User;
use App\View\EngineerLeadDisplay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserMemory;
use Tests\Support\NarrowJourney;
use Tests\Support\PageSmoke;

// 正式登録した花子が、送った内容を引き継いでスキルシートを登録し、面談の補足を書いて消し、エージェントが残りを読むまでを、別々のブラウザの
// 狭い画面で通す（ExecPlan 034 U5。access-control-and-roles.md「6.16」）。ほかに、空白の無い長い値と、ログアウトの後の「戻る」。
// 規則の細かい場合分けは tests/Feature の EngineerSubmittedContentTest・EngineerSkillSheetInitialValueTest・InterviewSupplementTest

uses(RefreshDatabase::class);

const HANDOVER_JOURNEY_FIRST = 'チームの設計を2年まとめた経験を話せませんでした';

const HANDOVER_JOURNEY_SECOND = '4月からは週5日も可能です';

/**
 * 見込みから正式登録した花子
 *
 * @param  array<string, mixed>  $lead  見込みの値
 */
function hanakoOnHandoverJourney(array $lead = []): Engineer
{
    return Engineer::factory()
        ->for(User::factory()->engineerRoleOnly()->state(['name' => '山田 花子', 'email' => 'hanako@example.com']))
        ->for(EngineerLead::factory()->state([
            'name' => '山田 花子', 'email' => 'hanako@example.com', 'residence' => '東京都', 'years_of_experience' => 8,
            'skills' => 'PHP、Laravel', 'desired_work_style' => '週4日', 'profile_text' => '水曜は連絡が遅れます', ...$lead,
        ]))
        ->createOne();
}

/**
 * 新しいブラウザの狭い画面でログインする。$home は着く画面のパスと見出し
 *
 * @param  array{string, string}  $home
 */
function loginOnHandoverJourney(string $email, array $home, bool $dark = false): PendingAwaitablePage
{
    $page = NarrowJourney::open('/login', $dark);
    NarrowJourney::assertScreen($page, '/login', 'Tulpa');
    BrowserActions::enter($page, ['email' => $email, 'password' => 'password']);
    NarrowJourney::press($page, 'ログイン', tabs: false);
    NarrowJourney::assertScreen($page, ...$home);

    return $page;
}

function openProfileOnHandoverJourney(bool $dark = false): PendingAwaitablePage
{
    $page = loginOnHandoverJourney('hanako@example.com', ['/engineer', 'ホーム'], $dark);
    BrowserActions::press($page, 'nav:visible :text-is("プロフィール")');
    NarrowJourney::assertScreen($page, '/engineer/profile', 'プロフィール');

    return $page;
}

/**
 * $heading の節のカードの中の文字（カードごとに、行に分けたもの）
 */
function cardsOnHandoverJourney(string $heading): string
{
    return "[...document.querySelectorAll('main section')].filter((section) => section.querySelector('h2')?.textContent.trim() === '{$heading}')"
        .".flatMap((section) => [...section.querySelectorAll('.card')]).map((card) => card.innerText.trim().split(/\\n+/))";
}

/**
 * 補足を1件書き、プロフィールへ戻る
 */
function writeOnHandoverJourney(PendingAwaitablePage $page, string $content): void
{
    NarrowJourney::press($page, '面談の補足を書く', tabs: true, element: 'a');
    NarrowJourney::assertScreen($page, '/engineer/profile/interview-supplements/create', '面談の補足を書く');
    BrowserActions::enter($page, ['content' => $content]);
    NarrowJourney::press($page, '保存する', tabs: true);
    NarrowJourney::assertScreen($page, '/engineer/profile', 'プロフィール');
    $page->assertSee('面談の補足を保存しました。');
}

/**
 * プロフィールの並びから、その補足の本文を消す確認の画面を開く
 */
function openErasureOnHandoverJourney(PendingAwaitablePage $page, InterviewSupplement $supplement): void
{
    $path = "/engineer/profile/interview-supplements/{$supplement->id}/erasure";
    NarrowJourney::assertAction($page, "main a[href$=\"{$path}\"]", '本文を消す画面へ進む', tabs: true);
    BrowserActions::press($page, "main a[href$=\"{$path}\"]");
    NarrowJourney::assertScreen($page, $path, '面談の補足の本文の削除');
    NarrowJourney::assertAction($page, 'main button', '本文を消す', tabs: true);
}

/**
 * エージェントが、エンジニアの一覧から花子の詳細を開き、見込みエンジニアの詳細へ移る
 */
function openLeadOnHandoverJourney(Engineer $engineer, int $count, bool $dark = false): PendingAwaitablePage
{
    $agent = loginOnHandoverJourney(User::factory()->agent()->createOne()->email, ['/agent', 'ダッシュボード'], $dark);
    BrowserActions::press($agent, 'nav:visible :text-is("エンジニア")');
    NarrowJourney::assertScreen($agent, '/agent/engineers', 'エンジニア');
    BrowserActions::press($agent, "main a[href$=\"/agent/engineers/{$engineer->id}\"]");
    NarrowJourney::assertScreen($agent, "/agent/engineers/{$engineer->id}", '山田 花子');
    $agent->assertSee("本人の補足 {$count}件");
    NarrowJourney::press($agent, '見込みエンジニアの詳細で読む', tabs: true, element: 'a');
    NarrowJourney::assertScreen($agent, "/agent/engineer-leads/{$engineer->engineer_lead_id}", '山田 花子');

    return $agent;
}

test('[034 U5] 花子が狭い画面で、送った内容を読み、スキルを直してスキルシートを登録し、補足を2件書いて1件を消すと、佐藤が見込みエンジニアの詳細で残りの1件を読む', function (bool $dark) {
    $engineer = hanakoOnHandoverJourney();
    $page = openProfileOnHandoverJourney($dark);
    $page->assertScript(cardsOnHandoverJourney('登録フォームで送った内容'), [[
        '氏名', '山田 花子', 'メールアドレス', 'hanako@example.com', '居住地', '東京都', '経験年数', '8年',
        '登録時のスキル', 'PHP、Laravel', '希望する働き方', '週4日', '自由記述メモ', '水曜は連絡が遅れます',
    ]]);

    // 送ったスキルが入った欄を直して登録する
    NarrowJourney::press($page, 'スキルシートを登録する', tabs: true, element: 'a');
    NarrowJourney::assertScreen($page, '/engineer/profile/skill-sheet/create', 'スキルシートの登録');
    $page->assertValue('[name="skills"]', 'PHP、Laravel');
    BrowserActions::enter($page, ['skills' => 'PHP 8年、Laravel 5年']);
    NarrowJourney::press($page, '登録する', tabs: true);
    NarrowJourney::assertScreen($page, '/engineer/profile', 'プロフィール');
    $page->assertSee('PHP 8年、Laravel 5年');
    expect(SkillSheet::query()->sole()->skills)->toBe('PHP 8年、Laravel 5年');

    // 補足を2件書いて、1件目の本文を消す
    writeOnHandoverJourney($page, HANDOVER_JOURNEY_FIRST);
    writeOnHandoverJourney($page, HANDOVER_JOURNEY_SECOND);
    [$first, $second] = InterviewSupplement::query()->orderBy('id')->get()->all();
    $time = EngineerLeadDisplay::dateTime(...);
    $remaining = ['書いた日時', $time($second->logged_at), '本文', HANDOVER_JOURNEY_SECOND];
    $page->assertScript(cardsOnHandoverJourney('面談の補足'), [
        [...$remaining, '本文を消す画面へ進む'],
        ['書いた日時', $time($first->logged_at), '本文', HANDOVER_JOURNEY_FIRST, '本文を消す画面へ進む'],
    ]);
    openErasureOnHandoverJourney($page, $first);
    $page->assertSee(HANDOVER_JOURNEY_FIRST)->assertDontSee(HANDOVER_JOURNEY_SECOND);
    NarrowJourney::press($page, '本文を消す', tabs: true);
    NarrowJourney::assertScreen($page, '/engineer/profile', 'プロフィール');
    $page->assertSee('面談の補足の本文を消しました。');
    $erasedAt = $time($first->refresh()->erased_at);
    $page->assertScript(cardsOnHandoverJourney('面談の補足'), [
        [...$remaining, '本文を消す画面へ進む'],
        ['書いた日時', $time($first->logged_at), '本文を消した日時', $erasedAt],
    ]);

    // 佐藤が、別のブラウザで読む。面談メモには混ざらない
    $agent = openLeadOnHandoverJourney($engineer, 1, $dark);
    $agent->assertScript(cardsOnHandoverJourney('本人の補足'), [$remaining, ["本人が {$erasedAt} に消した"]])
        ->assertSee('面談メモはまだありません。')
        ->assertScript('document.documentElement.outerHTML.includes('.json_encode(HANDOVER_JOURNEY_FIRST, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).')', false);
})->with(['明るい表示' => [false], '暗い表示' => [true]]);

test('[034 U5] 空白の無い長い自由記述メモと補足でも、プロフィール・スキルシートの登録・補足を消す確認・見込みエンジニアの詳細が、狭い画面で横にはみ出さない', function () {
    $memo = 'https://example.com/'.str_repeat('Memo12', 80);
    $content = str_repeat('Abc123', 80);
    $engineer = hanakoOnHandoverJourney(['profile_text' => $memo]);
    $supplement = InterviewSupplement::factory()->for($engineer->engineerLead()->sole())->createOne(['content' => $content]);
    // 値が枠に収まることは NarrowJourney::assertScreen() が見る。ここでは、長い値がそのまま出ていたことを確かめる
    $values = fn (string ...$expected): array => ['[...document.querySelectorAll("main dd")].map((dd) => dd.innerText.trim()).filter((text) => text.length > 400)', $expected];

    $page = openProfileOnHandoverJourney();
    $page->assertScript(...$values($memo, $content));
    NarrowJourney::press($page, 'スキルシートを登録する', tabs: true, element: 'a');
    NarrowJourney::assertScreen($page, '/engineer/profile/skill-sheet/create', 'スキルシートの登録');
    // 送った内容は閉じている（ExecPlan 039 U5）。開いてから見る
    NarrowJourney::press($page, '送った内容を読む', tabs: true, element: 'summary');
    $page->assertScript(...$values($memo));
    NarrowJourney::assertScreen($page, '/engineer/profile/skill-sheet/create', 'スキルシートの登録');
    NarrowJourney::assertAction($page, 'main button', '登録する', tabs: true);
    NarrowJourney::press($page, 'プロフィールへ戻る', tabs: true, element: 'a');
    NarrowJourney::assertScreen($page, '/engineer/profile', 'プロフィール');
    openErasureOnHandoverJourney($page, $supplement);
    $page->assertScript(...$values($content));

    $agent = openLeadOnHandoverJourney($engineer, 1);
    $agent->assertScript(...$values($content, $memo));
});

// Playwright の Chromium は bfcache を使わない。確かめるのは、通常のキャッシュの画面が出ず、サーバへ読み直すこと（SharedDeviceJourneyTest と同じ）
test('[034 U5] ログアウトの後に「戻る」を押しても、送った内容と補足は出ない', function () {
    $engineer = hanakoOnHandoverJourney();
    $supplement = InterviewSupplement::factory()->for($engineer->engineerLead()->sole())->createOne(['content' => HANDOVER_JOURNEY_FIRST]);
    $words = json_encode(['水曜は連絡が遅れます', HANDOVER_JOURNEY_FIRST, '山田 花子'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).'.filter((word) => document.documentElement.outerHTML.includes(word))';

    $page = openProfileOnHandoverJourney();
    $page->assertScript($words, ['水曜は連絡が遅れます', HANDOVER_JOURNEY_FIRST, '山田 花子']);
    openErasureOnHandoverJourney($page, $supplement);
    $page->assertScript($words, [HANDOVER_JOURNEY_FIRST, '山田 花子']);
    BrowserActions::press($page, 'ログアウト');
    $page->assertPathIs('/login')->assertScript($words, []);

    // 1回目は消す確認の画面、2回目はプロフィールへ戻ろうとする
    foreach (['消す確認', 'プロフィール'] as $screen) {
        BrowserMemory::forget();
        $page->back();
        $page->assertScript('performance.getEntriesByType("navigation")[0].type', 'back_forward')
            ->assertPathIs('/login')
            ->assertVisible('input[name="email"]')
            ->assertScript($words, []);
        PageSmoke::assertClean($page);
    }
});
