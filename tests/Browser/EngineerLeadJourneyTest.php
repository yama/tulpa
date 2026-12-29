<?php

use App\Models\EngineerLead;
use App\Models\User;
use App\View\EngineerLeadDisplay;
use Carbon\CarbonImmutable;
use Database\Seeders\DevelopmentUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserMemory;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;
use Tests\Support\RegistrationForm;

use function Pest\Laravel\seed;

// 未ログインの人が、本物のブラウザの狭い画面で登録フォームから登録し、エージェントが、同じ幅の画面でログインしてダッシュボードで気づき、
// 担当者を決めて初回連絡を記録する（ExecPlan 028 U5。access-control-and-roles.md「6.10」）。規則の細かい場合分けは tests/Feature の
// EngineerRegistrationTest・EngineerLeadContactTest。空白の無い長い値の画面は EngineerLeadListTest

uses(RefreshDatabase::class);

/**
 * 着いた画面を、見出しとパスで確かめ（どちらも満たすまで待つ）、横にはみ出さず、JavaScript のエラーが無く、読みやすいことを見る。
 * $actions の主なボタン（かリンク）は、それぞれ1つだけあり、送れば、下部のタブ（ログイン後だけ）にもほかの要素にも隠れずに押せること
 *
 * @param  list<string>  $actions
 */
function assertLeadJourneyScreen(PendingAwaitablePage $page, string $path, string $heading, array $actions, bool $tabs = true): void
{
    $page->assertScript('[...document.querySelectorAll("h1")].map((h1) => h1.textContent.trim()).join()', $heading)
        ->assertPathIs($path)
        // CSS の読み込みの前や、取得に失敗した画面を見て、検査が空振りしないようにする
        ->assertScript('document.readyState', 'complete')
        ->assertScript('getComputedStyle(document.documentElement).getPropertyValue("--color-base-100").trim() !== ""')
        ->assertScript('[innerWidth, document.documentElement.scrollWidth <= innerWidth]', [375, true])
        ->assertScript('(document.querySelector(".dock")?.getBoundingClientRect().height ?? 0) > 0', $tabs);
    // テスト中は CSRF の検査が働かないので、印の無いフォーム（本番では送れない）が通らないように、欄があることを見る
    $page->assertScript('[...document.querySelectorAll("main form")].every((form) => (form.querySelector("[name=_token]")?.value ?? "") !== "")');
    foreach ($actions as $label) {
        $quoted = json_encode($label, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $page->assertScript(<<<JS
            (() => {
                const actions = [...document.querySelectorAll('main :is(a, button)')].filter((element) => element.textContent.trim() === {$quoted});
                actions[0]?.scrollIntoView({ block: 'center', behavior: 'instant' });
                const action = actions[0]?.getBoundingClientRect();
                const bottom = document.querySelector('.dock')?.getBoundingClientRect().top ?? innerHeight;

                return actions.length === 1 && action.height > 0 && action.top >= 0 && action.bottom <= bottom
                    && actions[0].contains(document.elementFromPoint(action.left + action.width / 2, action.top + action.height / 2));
            })()
            JS);
    }
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
}

test('[028 U5] 狭い画面で、未ログインの人が登録し、エージェントがダッシュボードで気づいて、担当者を決め、初回連絡を記録すると、ダッシュボードから消える', function (bool $dark) {
    RegistrationForm::config();
    seed(DevelopmentUserSeeder::class);
    $agentName = User::query()->where('email', 'agent@tulpa.test')->sole()->name;

    // 登録する人
    $page = $dark ? visit('/engineer-registration')->inDarkMode() : visit('/engineer-registration')->inLightMode();
    $page->resize(375, 800);
    assertLeadJourneyScreen($page, '/engineer-registration', 'エンジニアの登録', ['登録する'], tabs: false);
    BrowserActions::enter($page, [
        'name' => '山田 花子', 'email' => 'hanako@example.com', 'residence' => '東京都', 'years_of_experience' => '8',
        'skills' => 'PHP、Laravel', 'desired_work_style' => '週4日・リモート', 'profile_text' => '3月から参加できます',
    ]);
    $page->assertVisible('[name="consent"]')->check('consent');
    BrowserActions::press($page, 'main button:text-is("登録する")');
    assertLeadJourneyScreen($page, '/engineer-registration/received', '登録を受け付けました', [], tabs: false);
    $lead = EngineerLead::query()->sole();
    $registeredAt = EngineerLeadDisplay::dateTime($lead->created_at);

    // エージェント
    BrowserMemory::forget();
    $page->navigate('/login');
    assertLeadJourneyScreen($page, '/login', 'Tulpa', ['ログイン'], tabs: false);
    BrowserActions::enter($page, ['email' => 'agent@tulpa.test', 'password' => DevelopmentUserSeeder::PASSWORD]);
    BrowserActions::press($page, 'main button:text-is("ログイン")');
    $rows = '[...document.querySelectorAll("main tbody tr")].map((tr) => [...tr.cells].map((cell) => cell.textContent.trim()))';
    assertLeadJourneyScreen($page, '/agent', 'ダッシュボード', ['山田 花子']);
    $page->assertSee('初回連絡が未実施の登録者')->assertScript($rows, [['山田 花子', $registeredAt, '未定']]);

    BrowserActions::press($page, 'main a:text-is("山田 花子")');
    $detail = "/agent/engineer-leads/{$lead->id}";
    assertLeadJourneyScreen($page, $detail, '山田 花子', ['担当者を保存する', '初回連絡を記録する', 'エンジニアとして招待する', 'この登録を消す画面へ進む']);
    $page->assertSee('3月から参加できます');
    BrowserActions::enter($page, [], ['assigned_agent_id' => $agentName]);
    BrowserActions::press($page, 'main button:text-is("担当者を保存する")');
    $page->assertSee('担当者を保存しました。');
    assertLeadJourneyScreen($page, $detail, '山田 花子', ['初回連絡を記録する']);
    $page->assertScript('document.querySelector("[name=assigned_agent_id]").selectedOptions[0].textContent.trim()', $agentName);

    BrowserActions::press($page, 'main a:text-is("初回連絡を記録する")');
    assertLeadJourneyScreen($page, "{$detail}/first-contact", '初回連絡の記録', ['保存する']);
    // 日時の欄は、ブラウザの入力の部品が送る形のまま受け取れること
    $contactedAt = CarbonImmutable::now()->subMinutes(5);
    BrowserActions::enter($page, ['contacted_at' => $contactedAt->format('Y-m-d\TH:i')], ['method' => 'メール']);
    BrowserActions::press($page, 'main button:text-is("保存する")');
    $page->assertSee('初回連絡を記録しました。');
    assertLeadJourneyScreen($page, $detail, '山田 花子', ['初回連絡の記録を直す']);
    $page->assertScript('[...document.querySelectorAll("main dd")].slice(0, 2).map((dd) => dd.textContent.trim())', [$contactedAt->format('Y-m-d H:i'), 'メール']);

    BrowserActions::press($page, 'nav:visible :text-is("ダッシュボード")');
    assertLeadJourneyScreen($page, '/agent', 'ダッシュボード', []);
    $page->assertSee('今日は対応不要です')->assertDontSee('山田 花子');
})->with(['明るい表示' => [false], '暗い表示' => [true]]);
