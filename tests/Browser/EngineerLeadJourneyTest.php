<?php

use App\Models\EngineerLead;
use App\Models\InterviewNote;
use App\Models\User;
use App\View\EngineerLeadDisplay;
use Carbon\CarbonImmutable;
use Database\Seeders\DevelopmentUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserClock;
use Tests\Support\BrowserMemory;
use Tests\Support\BrowserUploads;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;
use Tests\Support\RegistrationForm;

use function Pest\Laravel\seed;

// 未ログインの人が、本物のブラウザの狭い画面で登録フォームから登録し、エージェントが、同じ幅の画面でログインしてダッシュボードで気づき、
// 担当者を決めて初回連絡を記録する（ExecPlan 028 U5。access-control-and-roles.md「6.10」）。規則の細かい場合分けは tests/Feature の
// EngineerRegistrationTest・EngineerLeadContactTest。空白の無い長い値の画面は EngineerLeadListTest
// 後半は、見込みエンジニアの面談の日程から状態を決めるまで（ExecPlan 029 U4。同「6.11」）。場合分けは EngineerLeadInterviewTest・
// EngineerLeadStatusTest・InterviewNoteTest

uses(RefreshDatabase::class);

// 「今」は 2027-01-05 10:00 に固定する（面談の候補・期日・確定日時の例が、どれもこれから先の日になる）
beforeEach(fn () => BrowserClock::freeze('2027-01-05 10:00'));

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
                // 2行に折れたリンクは、行の間（押せない所）でなく、行ごとに中央を見る
                const lines = [...(actions[0]?.getClientRects() ?? [])];
                const bottom = document.querySelector('.dock')?.getBoundingClientRect().top ?? innerHeight;

                return actions.length === 1 && lines.length > 0 && lines.every((line) => line.height > 0 && line.top >= 0 && line.bottom <= bottom
                    && actions[0].contains(document.elementFromPoint(line.left + line.width / 2, line.top + line.height / 2)));
            })()
            JS);
    }
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
}

test('[028 U5] 狭い画面で、未ログインの人が登録し、エージェントがダッシュボードで気づいて、担当者を決め、初回連絡を記録すると、ダッシュボードから消える', function (bool $dark) {
    // 登録フォームはファイルを含む形で送る（ExecPlan 031 U3）ので、Pest のサーバに本文を読ませる
    BrowserUploads::accept();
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

test('[029 U4-1] 狭い画面で、エージェントが一覧から見込みの詳細を開き、確定日時を入れ、期日を空にし、面談メモを書き、状態を決め、面談メモの本文を消す', function (bool $dark) {
    seed(DevelopmentUserSeeder::class);
    $agentName = User::query()->where('email', 'agent@tulpa.test')->sole()->name;
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com', 'interview_candidates' => '1/12 午後、1/14 10時から', 'next_action_on' => '2027-01-08']);
    $detail = "/agent/engineer-leads/{$lead->id}";
    $rows = '[...document.querySelectorAll("main tbody tr")].map((tr) => [...tr.cells].slice(0, 3).map((cell) => cell.textContent.trim()))';
    // 詳細の1つの見出しの下の値
    $values = fn (string $heading): string => '[...document.querySelectorAll("main section")].filter((section) => section.querySelector("h2")?.textContent.trim() === "'.$heading.'").flatMap((section) => [...section.querySelectorAll("dd")].map((dd) => dd.textContent.trim()))';

    $page = $dark ? visit('/login')->inDarkMode() : visit('/login')->inLightMode();
    $page->resize(375, 800);
    assertLeadJourneyScreen($page, '/login', 'Tulpa', ['ログイン'], tabs: false);
    BrowserActions::enter($page, ['email' => 'agent@tulpa.test', 'password' => DevelopmentUserSeeder::PASSWORD]);
    BrowserActions::press($page, 'main button:text-is("ログイン")');
    assertLeadJourneyScreen($page, '/agent', 'ダッシュボード', ['山田 花子']);

    BrowserActions::press($page, 'nav:visible :text-is("エンジニア")');
    assertLeadJourneyScreen($page, '/agent/engineers', 'エンジニア', ['山田 花子']);
    $page->assertScript($rows, [['山田 花子', '未判断', '2027-01-08']]);
    BrowserActions::press($page, 'main a:text-is("山田 花子")');
    assertLeadJourneyScreen($page, $detail, '山田 花子', ['状態を変える', '面談の日時を記録する', '期日を入れる・変える', '面談メモを書く']);
    $page->assertScript($values('初回面談'), ['1/12 午後、1/14 10時から', '記録なし'])
        ->assertScript($values('次のアクション期日'), ['2027-01-08']);

    // 確定日時。日時の欄は、ブラウザの入力の部品が送る形のまま受け取れること
    BrowserActions::press($page, 'main a:text-is("面談の日時を記録する")');
    assertLeadJourneyScreen($page, "{$detail}/interview", '初回面談の日時', ['保存する']);
    BrowserActions::enter($page, ['interview_scheduled_at' => '2027-01-14T10:00']);
    BrowserActions::press($page, 'main button:text-is("保存する")');
    $page->assertSee('面談の日時を保存しました。');
    assertLeadJourneyScreen($page, $detail, '山田 花子', ['期日を入れる・変える']);
    $page->assertScript($values('初回面談'), ['1/12 午後、1/14 10時から', '2027-01-14 10:00']);

    // 期日を空にする
    BrowserActions::press($page, 'main a:text-is("期日を入れる・変える")');
    assertLeadJourneyScreen($page, "{$detail}/next-action", '次のアクション期日', ['保存する']);
    $page->assertScript('document.querySelector("[name=next_action_on]").value', '2027-01-08');
    BrowserActions::enter($page, ['next_action_on' => '']);
    BrowserActions::press($page, 'main button:text-is("保存する")');
    $page->assertSee('次のアクション期日を空にしました。');
    assertLeadJourneyScreen($page, $detail, '山田 花子', ['面談メモを書く']);
    $page->assertScript($values('次のアクション期日'), ['記録なし']);

    // 面談メモ
    BrowserActions::press($page, 'main a:text-is("面談メモを書く")');
    assertLeadJourneyScreen($page, "{$detail}/interview-notes/create", '面談メモを書く', ['保存する']);
    BrowserActions::enter($page, ['content' => '設計の経験が長い。2月に案件を紹介する']);
    BrowserActions::press($page, 'main button:text-is("保存する")');
    $page->assertSee('面談メモを保存しました。');
    assertLeadJourneyScreen($page, $detail, '山田 花子', ['状態を変える', '本文を消す画面へ進む']);
    $note = InterviewNote::query()->sole();
    $noteValues = [$agentName, EngineerLeadDisplay::dateTime($note->logged_at), '設計の経験が長い。2月に案件を紹介する'];
    $page->assertScript($values('面談メモ'), $noteValues);

    // 状態
    BrowserActions::press($page, 'main a:text-is("状態を変える")');
    assertLeadJourneyScreen($page, "{$detail}/state", '状態の変更', ['保存する']);
    BrowserActions::enter($page, [], ['status' => '継続フォロー']);
    BrowserActions::press($page, 'main button:text-is("保存する")');
    $page->assertSee('状態を保存しました。');
    assertLeadJourneyScreen($page, $detail, '山田 花子', ['本文を消す画面へ進む']);
    $page->assertScript($values('状態'), ['継続フォロー'])
        ->assertScript($values('面談メモ'), $noteValues);

    // 面談メモの本文を消す
    BrowserActions::press($page, 'main a:text-is("本文を消す画面へ進む")');
    assertLeadJourneyScreen($page, "{$detail}/interview-notes/{$note->id}/erasure", '面談メモの本文の削除', ['本文を消す', '消さずに詳細へ戻る']);
    $page->assertSee('設計の経験が長い。2月に案件を紹介する');
    BrowserActions::press($page, 'main button:text-is("本文を消す")');
    $page->assertSee('面談メモの本文を消しました。');
    assertLeadJourneyScreen($page, $detail, '山田 花子', ['面談メモを書く']);
    $page->assertSee($agentName.'が '.EngineerLeadDisplay::dateTime($note->refresh()->erased_at).' に消した')
        ->assertDontSee('設計の経験が長い')
        ->assertScript($values('面談メモ'), []);

    BrowserActions::press($page, 'nav:visible :text-is("エンジニア")');
    assertLeadJourneyScreen($page, '/agent/engineers', 'エンジニア', ['山田 花子']);
    $page->assertScript($rows, [['山田 花子', '継続フォロー', '']]);
})->with(['明るい表示' => [false], '暗い表示' => [true]]);
