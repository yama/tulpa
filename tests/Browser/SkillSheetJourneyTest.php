<?php

use App\Actions\SaveSkillSheet;
use App\Models\Engineer;
use App\Models\SkillSheet;
use Database\Seeders\DevelopmentEngineerSeeder;
use Database\Seeders\DevelopmentUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BottomTabs;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserMemory;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;

use function Pest\Laravel\seed;

// 開発用のエンジニアが、本物のブラウザの狭い画面で、自分のスキルシートを登録して直し、エージェントがそれを読む（ExecPlan 018 U3。
// ui-and-screen-design.md「3.1」）。ほかに、空白の無い長い文と、書きかけの間に別の画面の変更が入ったときの再読み込み・「戻る」。
// 規則の細かい場合分けは EngineerProfileScreenTest。画面を開く前に BrowserMemory::forget() で前の通信のログイン状態を捨てる

uses(RefreshDatabase::class);

/** 画面に出ている保存済みの内容（スキル・AIスキル・経験の順。エージェントの画面では、スキルシートのほかの項目もあるので名前と組にする） */
const SKILL_SHEET_JOURNEY_CONTENT = '[...document.querySelectorAll("main dt")].filter((dt) => ["スキル", "AIスキル", "経験"].includes(dt.textContent.trim()))'
    .'.map((dt) => [dt.textContent.trim(), dt.nextElementSibling.innerText])';

/** 値が、どれも自分の枠（カード）からはみ出していないか */
const SKILL_SHEET_JOURNEY_VALUES_FIT = '[...document.querySelectorAll("main dd")].every((dd) => dd.scrollWidth <= dd.clientWidth && dd.getBoundingClientRect().right <= dd.closest(".card").getBoundingClientRect().right)';

/** 入力欄に入っている文（並び順） */
const SKILL_SHEET_JOURNEY_INPUTS = '[...document.querySelectorAll("main textarea")].map((textarea) => textarea.value)';

/**
 * 着いた画面を、見出しとパスで確かめ（どちらも満たすまで待つ）、横にはみ出さず、JavaScript のエラーが無く、読みやすいことを見る
 */
function assertSkillSheetJourneyScreen(PendingAwaitablePage $page, string $path, string $heading): void
{
    $page->assertScript('[...document.querySelectorAll("h1")].map((h1) => h1.textContent.trim()).join()', $heading)
        ->assertPathIs($path)
        // CSS の読み込みの前や、取得に失敗した画面を見て、コントラストとはみ出しの検査が空振りしないようにする
        ->assertScript('document.readyState', 'complete')
        ->assertScript('getComputedStyle(document.documentElement).getPropertyValue("--color-base-100").trim() !== ""')
        ->assertScript('document.documentElement.scrollWidth <= innerWidth');
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
}

/**
 * 主なボタン（リンクかボタン）が1つだけあり、下部のタブにも、ほかの要素にも隠れずに押せることを、座標で確かめる。
 * $scrolls は、入力欄が縦に長く、送った先にボタンがある画面。送り切ったところで見る
 */
function assertMainActionOnSkillSheetJourney(PendingAwaitablePage $page, string $label, bool $scrolls = false): void
{
    $quoted = json_encode($label, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $scrollTo = $scrolls ? 'document.documentElement.scrollHeight' : '0';
    $isAtBottom = BottomTabs::IS_AT_BOTTOM;
    $page->assertScript(<<<JS
        (() => {
            scrollTo(0, {$scrollTo});
            const actions = [...document.querySelectorAll('main .btn')].filter((element) => element.textContent.trim() === {$quoted});
            const action = actions[0]?.getBoundingClientRect();
            const tabs = document.querySelector('.dock').getBoundingClientRect();

            return actions.length === 1 && action.height > 0 && action.top >= 0
                && {$isAtBottom}(tabs) && action.bottom <= tabs.top
                && actions[0].contains(document.elementFromPoint(action.left + action.width / 2, action.top + action.height / 2));
        })()
        JS);
}

/**
 * 狭い画面からログインする
 */
function loginOnSkillSheetJourney(string $email, bool $dark = false): PendingAwaitablePage
{
    BrowserMemory::forget();
    $page = $dark ? visit('/login')->inDarkMode() : visit('/login')->inLightMode();
    $page->resize(390, 844);
    BrowserActions::enter($page, ['email' => $email, 'password' => DevelopmentUserSeeder::PASSWORD]);
    BrowserActions::press($page, 'ログイン');

    return $page;
}

/**
 * 開発用のエンジニアでログインし、下部のタブから「プロフィール」を開く
 */
function openProfileOnSkillSheetJourney(bool $dark = false): PendingAwaitablePage
{
    $page = loginOnSkillSheetJourney(DevelopmentEngineerSeeder::ENGINEER_EMAIL, $dark);
    assertSkillSheetJourneyScreen($page, '/engineer', 'ホーム');
    BrowserActions::press($page, 'nav:visible :text-is("プロフィール")');
    assertSkillSheetJourneyScreen($page, '/engineer/profile', 'プロフィール');

    return $page;
}

/**
 * 別の画面（ほかの端末など）で、開発用のエンジニアのスキルシートを保存する
 *
 * @param  array{skills: string, ai_skills: ?string, experience: ?string}  $content
 */
function saveElsewhereOnSkillSheetJourney(array $content): void
{
    $engineer = Engineer::query()->sole();
    app(SaveSkillSheet::class)->handle($engineer, SaveSkillSheet::openedKey(SaveSkillSheet::current($engineer)), $content);
}

const SKILL_SHEET_JOURNEY_ELSEWHERE = ['skills' => '別の画面のスキル', 'ai_skills' => '別の画面のAIスキル', 'experience' => '別の画面の経験'];

test('[018 U3] スキルシートの無いエンジニアが狭い画面でタブから登録し、続けて直すと、エージェントのエンジニアの詳細に直した内容が出る', function (bool $dark) {
    seed([DevelopmentUserSeeder::class, DevelopmentEngineerSeeder::class]);
    SkillSheet::query()->delete();
    $engineer = Engineer::query()->sole();

    $page = openProfileOnSkillSheetJourney($dark);
    $page->assertSee('スキルシートはまだ登録されていません。');
    assertMainActionOnSkillSheetJourney($page, 'スキルシートを登録する');

    BrowserActions::press($page, 'main a:text-is("スキルシートを登録する")');
    assertSkillSheetJourneyScreen($page, '/engineer/profile/skill-sheet/create', 'スキルシートの登録');
    assertMainActionOnSkillSheetJourney($page, '登録する', scrolls: true);
    BrowserActions::enter($page, ['skills' => "PHP 10年\nLaravel 5年", 'ai_skills' => 'Claude Code を毎日使う', 'experience' => '決済基盤の開発']);
    BrowserActions::press($page, 'main button:text-is("登録する")');
    assertSkillSheetJourneyScreen($page, '/engineer/profile', 'プロフィール');
    $page->assertSee('スキルシートを登録しました。')
        ->assertScript(SKILL_SHEET_JOURNEY_CONTENT, [['スキル', "PHP 10年\nLaravel 5年"], ['AIスキル', 'Claude Code を毎日使う'], ['経験', '決済基盤の開発']]);
    assertMainActionOnSkillSheetJourney($page, 'スキルシートを編集する');

    BrowserActions::press($page, 'main a:text-is("スキルシートを編集する")');
    assertSkillSheetJourneyScreen($page, '/engineer/profile/skill-sheet/edit', 'スキルシートの編集');
    $page->assertScript(SKILL_SHEET_JOURNEY_INPUTS, ["PHP 10年\nLaravel 5年", 'Claude Code を毎日使う', '決済基盤の開発']);
    assertMainActionOnSkillSheetJourney($page, '保存する', scrolls: true);
    BrowserActions::enter($page, ['skills' => "PHP 11年\nGo 1年", 'ai_skills' => '']);
    BrowserActions::press($page, 'main button:text-is("保存する")');
    assertSkillSheetJourneyScreen($page, '/engineer/profile', 'プロフィール');
    $saved = [['スキル', "PHP 11年\nGo 1年"], ['AIスキル', '未登録'], ['経験', '決済基盤の開発']];
    $page->assertSee('スキルシートを保存しました。')
        ->assertScript(SKILL_SHEET_JOURNEY_CONTENT, $saved);
    assertMainActionOnSkillSheetJourney($page, 'スキルシートを編集する');

    // エージェント（別のブラウザ）
    $agent = loginOnSkillSheetJourney('agent@tulpa.test', $dark);
    assertSkillSheetJourneyScreen($agent, '/agent', 'ダッシュボード');
    BrowserActions::press($agent, 'nav:visible :text-is("エンジニア")');
    assertSkillSheetJourneyScreen($agent, '/agent/engineers', 'エンジニア');
    BrowserActions::press($agent, 'main a:text-is("開発用のエンジニア")');
    assertSkillSheetJourneyScreen($agent, "/agent/engineers/{$engineer->id}", '開発用のエンジニア');
    $agent->assertScript(SKILL_SHEET_JOURNEY_CONTENT, $saved);
})->with(['明るい表示' => [false], '暗い表示' => [true]]);

test('[018 U3] 空白の無い長い英数字を入れても、狭い画面の「プロフィール」・編集の画面・エージェントのエンジニアの詳細が横にはみ出さない', function () {
    seed([DevelopmentUserSeeder::class, DevelopmentEngineerSeeder::class]);
    $long = str_repeat('Abc123', 100);

    $page = openProfileOnSkillSheetJourney();
    BrowserActions::press($page, 'main a:text-is("スキルシートを編集する")');
    assertSkillSheetJourneyScreen($page, '/engineer/profile/skill-sheet/edit', 'スキルシートの編集');
    BrowserActions::enter($page, ['skills' => $long, 'ai_skills' => $long, 'experience' => $long]);
    BrowserActions::press($page, 'main button:text-is("保存する")');

    assertSkillSheetJourneyScreen($page, '/engineer/profile', 'プロフィール');
    $page->assertScript(SKILL_SHEET_JOURNEY_CONTENT, [['スキル', $long], ['AIスキル', $long], ['経験', $long]])
        // 画面の幅だけでなく、値が自分の枠（カード）からもはみ出さない
        ->assertScript(SKILL_SHEET_JOURNEY_VALUES_FIT);
    assertMainActionOnSkillSheetJourney($page, 'スキルシートを編集する');

    BrowserActions::press($page, 'main a:text-is("スキルシートを編集する")');
    assertSkillSheetJourneyScreen($page, '/engineer/profile/skill-sheet/edit', 'スキルシートの編集');

    // エージェントが読む画面も同じ
    $agent = loginOnSkillSheetJourney('agent@tulpa.test');
    assertSkillSheetJourneyScreen($agent, '/agent', 'ダッシュボード');
    BrowserActions::press($agent, 'nav:visible :text-is("エンジニア")');
    BrowserActions::press($agent, 'main a:text-is("開発用のエンジニア")');
    assertSkillSheetJourneyScreen($agent, '/agent/engineers/'.Engineer::query()->sole()->id, '開発用のエンジニア');
    $agent->assertScript(SKILL_SHEET_JOURNEY_CONTENT, [['スキル', $long], ['AIスキル', $long], ['経験', $long]])
        ->assertScript(SKILL_SHEET_JOURNEY_VALUES_FIT);
});

// Chromium は、autocomplete="off" が無くても読み込み直しで文を戻さない（戻すのは Firefox）。属性そのものは EngineerProfileScreenTest が見る
test('[018 U3] 書きかけの間に別の画面で保存され、読み込み直すと、入力欄はどれも今の内容になる', function () {
    seed([DevelopmentUserSeeder::class, DevelopmentEngineerSeeder::class]);
    $page = openProfileOnSkillSheetJourney();
    BrowserActions::press($page, 'main a:text-is("スキルシートを編集する")');
    assertSkillSheetJourneyScreen($page, '/engineer/profile/skill-sheet/edit', 'スキルシートの編集');
    BrowserActions::enter($page, ['skills' => '書きかけのスキル']);

    saveElsewhereOnSkillSheetJourney(SKILL_SHEET_JOURNEY_ELSEWHERE);
    BrowserMemory::forget();
    $page->refresh();

    assertSkillSheetJourneyScreen($page, '/engineer/profile/skill-sheet/edit', 'スキルシートの編集');
    $page->assertScript('performance.getEntriesByType("navigation")[0].type', 'reload')
        ->assertScript(SKILL_SHEET_JOURNEY_INPUTS, array_values(SKILL_SHEET_JOURNEY_ELSEWHERE));
});

test('[018 U3] 別の画面で保存された後に「戻る」で編集へ戻ると今の内容を読み直し、その後にまた別の画面で保存されていれば、保存しても上書きせず、今の内容と送った内容を並べ、もう一度保存すると通る', function () {
    seed([DevelopmentUserSeeder::class, DevelopmentEngineerSeeder::class]);
    $page = openProfileOnSkillSheetJourney();
    BrowserActions::press($page, 'main a:text-is("スキルシートを編集する")');
    assertSkillSheetJourneyScreen($page, '/engineer/profile/skill-sheet/edit', 'スキルシートの編集');

    BrowserActions::press($page, 'main a:text-is("プロフィールへ戻る")');
    assertSkillSheetJourneyScreen($page, '/engineer/profile', 'プロフィール');
    $first = ['skills' => '先に保存したスキル', 'ai_skills' => '先に保存したAIスキル', 'experience' => '先に保存した経験'];
    saveElsewhereOnSkillSheetJourney($first);
    BrowserMemory::forget();
    $page->back();
    assertSkillSheetJourneyScreen($page, '/engineer/profile/skill-sheet/edit', 'スキルシートの編集');
    // 画面をブラウザに残させないので、「戻る」でもサーバから読み直す（ExecPlan 027 U2）
    $page->assertScript('performance.getEntriesByType("navigation")[0].type', 'back_forward')
        ->assertScript(SKILL_SHEET_JOURNEY_INPUTS, array_values($first));
    saveElsewhereOnSkillSheetJourney(SKILL_SHEET_JOURNEY_ELSEWHERE);

    BrowserActions::enter($page, ['skills' => '後から送ったスキル', 'ai_skills' => '', 'experience' => '']);
    BrowserActions::press($page, 'main button:text-is("保存する")');
    $page->assertScript('[...document.querySelectorAll("main [role=alert]")].map((e) => e.textContent.trim())', [SaveSkillSheet::STALE]);
    assertSkillSheetJourneyScreen($page, '/engineer/profile/skill-sheet/edit', 'スキルシートの編集');
    $page->assertScript(SKILL_SHEET_JOURNEY_CONTENT, [['スキル', '別の画面のスキル'], ['AIスキル', '別の画面のAIスキル'], ['経験', '別の画面の経験']])
        ->assertScript(SKILL_SHEET_JOURNEY_INPUTS, ['後から送ったスキル', '', '']);
    expect(SkillSheet::query()->sole()->only(array_keys(SKILL_SHEET_JOURNEY_ELSEWHERE)))->toBe(SKILL_SHEET_JOURNEY_ELSEWHERE);
    assertMainActionOnSkillSheetJourney($page, '保存する', scrolls: true);

    BrowserActions::press($page, 'main button:text-is("保存する")');
    assertSkillSheetJourneyScreen($page, '/engineer/profile', 'プロフィール');
    $page->assertSee('スキルシートを保存しました。')
        ->assertScript(SKILL_SHEET_JOURNEY_CONTENT, [['スキル', '後から送ったスキル'], ['AIスキル', '未登録'], ['経験', '未登録']]);
});
