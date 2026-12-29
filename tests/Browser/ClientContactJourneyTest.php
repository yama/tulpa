<?php

use App\Actions\AddWorkRecord;
use App\Actions\SubmitWorkReport;
use App\Enums\ContractPartyType;
use App\Enums\WorkReportStatus;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Invitation;
use App\Models\User;
use App\Models\WorkReport;
use App\View\WorkRecordDisplay;
use Carbon\CarbonImmutable;
use Database\Seeders\DevelopmentClientSeeder;
use Database\Seeders\DevelopmentEngineerSeeder;
use Database\Seeders\DevelopmentUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserMemory;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;

use function Pest\Laravel\seed;

// エージェントとクライアント担当者が、それぞれ別のブラウザの狭い画面で、招待・登録・ログイン・報告の確認・無効化を通す
// （ExecPlan 024 U4。access-control-and-roles.md「6.8」）。2つ目は、空白の無い長い氏名とメールアドレス。
// 規則の細かい場合分けは tests/Feature の ClientContactInvitationTest・ClientContactDeactivationTest など

uses(RefreshDatabase::class);

/** 項目の値と登録リンクが、どれも自分の枠（カード）からはみ出していないか */
const CONTACT_JOURNEY_VALUES_FIT = <<<'JS'
    [...document.querySelectorAll('main dd, main [x-ref=text]')].every((value) => value.scrollWidth <= value.clientWidth
        && value.getBoundingClientRect().right <= value.closest('.card').getBoundingClientRect().right)
    JS;

/** 担当者のカードごとの、氏名・メールアドレス・状態 */
const CONTACT_JOURNEY_LISTED = <<<'JS'
    [...document.querySelectorAll('main .card')].map((card) => Object.fromEntries([...card.querySelectorAll('dt')].map((dt) => [dt.textContent.trim(), dt.nextElementSibling.textContent.trim()])))
        .filter((items) => '氏名' in items).map((items) => [items['氏名'], items['メールアドレス'], items['状態']])
    JS;

/**
 * 着いた画面を、見出しとパスで確かめ（どちらも満たすまで待つ）、横にはみ出さず、JavaScript のエラーが無く、読みやすいことを見る
 */
function assertContactJourneyScreen(PendingAwaitablePage $page, string $path, string $heading): void
{
    $page->assertScript('[...document.querySelectorAll("h1")].map((h1) => h1.textContent.trim()).join()', $heading)
        ->assertPathIs($path)
        // CSS の読み込みの前や、取得に失敗した画面を見て、コントラストとはみ出しの検査が空振りしないようにする
        ->assertScript('document.readyState', 'complete')
        ->assertScript('getComputedStyle(document.documentElement).getPropertyValue("--color-base-100").trim() !== ""')
        ->assertScript('[innerWidth, document.documentElement.scrollWidth <= innerWidth]', [390, true])
        // Readability は、送る領域の送りを外すので、その前に見る
        ->assertScript(CONTACT_JOURNEY_VALUES_FIT);
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
}

/**
 * 押す先（$target のセレクタ）が1つだけあり、送れば、下部のタブにも、ほかの要素にも隠れずに押せることを、座標で確かめる。
 * 画面の最後にあるものは、送り切ったところで見ることになる。$tabs は下部のタブのある画面（エージェントのログイン後）か
 */
function assertContactJourneyAction(PendingAwaitablePage $page, string $target, string $label, bool $tabs): void
{
    [$target, $label] = array_map(fn (string $value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), [$target, $label]);
    $page->assertScript(<<<JS
        (() => {
            const actions = [...document.querySelectorAll({$target})].filter((element) => element.textContent.trim() === {$label});
            actions[0]?.scrollIntoView({ block: 'center', behavior: 'instant' });
            const action = actions[0]?.getBoundingClientRect();
            const tabs = document.querySelector('.dock')?.getBoundingClientRect();

            return actions.length === 1 && action.height > 0 && action.top >= 0 && action.left >= 0 && action.right <= innerWidth
                && action.bottom <= (tabs?.top ?? innerHeight)
                && actions[0].contains(document.elementFromPoint(action.left + action.width / 2, action.top + action.height / 2))
                && (tabs ? tabs.height > 0 && tabs.bottom === innerHeight : 'none');
        })()
        JS, $tabs ? true : 'none');
}

/**
 * 主なボタンが隠れずに押せることを確かめてから押す。$tabs は assertContactJourneyAction() と同じ
 */
function pressOnContactJourney(PendingAwaitablePage $page, string $label, bool $tabs, string $element = 'button'): void
{
    assertContactJourneyAction($page, "main {$element}", $label, $tabs);
    BrowserActions::press($page, "main {$element}:text-is(\"{$label}\")");
}

/**
 * 新しいブラウザの狭い画面で $url を開く。前の人のブラウザは、開いたまま残る
 */
function openOnContactJourney(string $url, bool $dark = false): PendingAwaitablePage
{
    BrowserMemory::forget();
    $page = $dark ? visit($url)->inDarkMode() : visit($url)->inLightMode();
    $page->resize(390, 844);

    return $page;
}

/**
 * エージェントが狭い画面でログインし、下部のタブと一覧から、開発用のクライアントの詳細を開く
 */
function openClientOnContactJourney(Client $client, bool $dark = false): PendingAwaitablePage
{
    $page = openOnContactJourney('/login', $dark);
    assertContactJourneyScreen($page, '/login', 'Tulpa');
    BrowserActions::enter($page, ['email' => 'agent@tulpa.test', 'password' => DevelopmentUserSeeder::PASSWORD]);
    pressOnContactJourney($page, 'ログイン', tabs: false);
    assertContactJourneyScreen($page, '/agent', 'ダッシュボード');
    BrowserActions::press($page, 'nav:visible :text-is("クライアント")');
    assertContactJourneyScreen($page, '/agent/clients', 'クライアント');
    BrowserActions::press($page, "main a:text-is(\"{$client->name}\")");
    assertContactJourneyScreen($page, "/agent/clients/{$client->id}", $client->name);

    return $page;
}

/**
 * 開発用のデータを入れ、先月の10日の3時間の記録で、先月分の稼働報告を提出する
 */
function submittedReportOnContactJourney(): WorkReport
{
    seed([DevelopmentUserSeeder::class, DevelopmentEngineerSeeder::class, DevelopmentClientSeeder::class]);
    $engineer = Engineer::query()->sole();
    $month = CarbonImmutable::today()->startOfMonth()->subMonth();
    // 開発用の契約は3か月前の1日に始まり、今月の1日に条件が変わる。先月は、前の契約の期間
    $contract = Contract::query()->where('contract_party_type', ContractPartyType::AgentEngineer)->whereDate('start_date', '<', $month)->sole();
    app(AddWorkRecord::class)->handle($engineer, $contract->id, $month->setDay(10), '09:00', '12:00', CarbonImmutable::now());

    return app(SubmitWorkReport::class)->handle($engineer, $contract->id, $month, SubmitWorkReport::openedKey(SubmitWorkReport::records($contract->id, $month)), CarbonImmutable::now());
}

test('[024 U4] エージェントが狭い画面で担当者を招待し、本人が登録してログインし、報告を確認する。エージェントが無効にすると、本人の開いたままの画面の次の操作でログイン画面へ戻り、ログインし直せない', function (bool $dark) {
    $report = submittedReportOnContactJourney();
    $client = Client::query()->sole();
    [$name, $email, $password] = ['鈴木 一郎', 'ichiro@example.com', 'himitsu-no-aikotoba'];
    $clientPath = "/agent/clients/{$client->id}";
    $seeded = ['開発用のクライアント担当者', DevelopmentClientSeeder::CLIENT_CONTACT_EMAIL, '利用中'];

    // エージェントが招待する
    $agent = openClientOnContactJourney($client, $dark);
    $agent->assertScript(CONTACT_JOURNEY_LISTED, [$seeded]);
    pressOnContactJourney($agent, '担当者を招待する', tabs: true, element: 'a');
    assertContactJourneyScreen($agent, "{$clientPath}/contacts/invitations/create", 'クライアント担当者の招待');
    BrowserActions::enter($agent, ['name' => $name, 'email' => $email]);
    pressOnContactJourney($agent, '登録リンクを作る', tabs: true);
    assertContactJourneyScreen($agent, "{$clientPath}/contacts/invitations/create", '登録リンクを作りました');
    assertContactJourneyAction($agent, 'main button', 'リンクを写す', tabs: true);
    $link = $agent->script('document.querySelector("main [x-ref=text]").textContent.trim()');
    assert(is_string($link));
    $path = (string) parse_url($link, PHP_URL_PATH);
    expect($path)->toMatch('#^/invitations/[A-Za-z0-9]{40}$#');
    pressOnContactJourney($agent, 'クライアントの詳細へ戻る', tabs: true, element: 'a');
    assertContactJourneyScreen($agent, $clientPath, $client->name);
    $agent->assertScript(CONTACT_JOURNEY_LISTED, [$seeded, [$name, $email, '招待中']]);
    foreach (['再発行する', '取り消す', '無効にする'] as $label) {
        assertContactJourneyAction($agent, "main button[aria-label=\"{$label}（{$name}）\"]", $label, tabs: true);
    }

    // 本人が、別のブラウザで、画面に出ていたリンクをそのまま開いて登録し、ログインする
    $contact = openOnContactJourney($link, $dark);
    assertContactJourneyScreen($contact, $path, 'Tulpaへの登録');
    $contact->assertValue('[name="name"]', $name)
        ->assertScript('document.querySelector("main input[readonly]").value', $email);
    BrowserActions::enter($contact, ['password' => $password, 'password_confirmation' => $password]);
    pressOnContactJourney($contact, '登録する', tabs: false);
    assertContactJourneyScreen($contact, '/login', 'Tulpa');
    $contact->assertSee('登録が済みました。');
    BrowserActions::enter($contact, ['email' => $email, 'password' => $password]);
    pressOnContactJourney($contact, 'ログイン', tabs: false);

    // 自社の報告を開いて確認する
    $month = WorkRecordDisplay::month($report->target_month);
    assertContactJourneyScreen($contact, '/client', '稼働報告');
    BrowserActions::press($contact, "main a:text-is(\"{$month}\")");
    assertContactJourneyScreen($contact, "/client/work-reports/{$report->id}", "{$month}の稼働報告");
    assertContactJourneyAction($contact, 'main button', '差し戻す', tabs: false);
    pressOnContactJourney($contact, '確認する', tabs: false);
    $contact->assertSee("{$month}の稼働報告を確認しました");
    assertContactJourneyScreen($contact, "/client/work-reports/{$report->id}", "{$month}の稼働報告");
    expect($report->refresh()->status)->toBe(WorkReportStatus::Confirmed);

    // エージェントが無効にする。本人の画面は、報告を開いたまま
    BrowserActions::press($agent, 'nav:visible :text-is("クライアント")');
    assertContactJourneyScreen($agent, '/agent/clients', 'クライアント');
    BrowserActions::press($agent, "main a:text-is(\"{$client->name}\")");
    assertContactJourneyScreen($agent, $clientPath, $client->name);
    $agent->assertScript(CONTACT_JOURNEY_LISTED, [$seeded, [$name, $email, '利用中']]);
    $deactivate = "main button[aria-label=\"無効にする（{$name}）\"]";
    assertContactJourneyAction($agent, $deactivate, '無効にする', tabs: true);
    BrowserActions::press($agent, $deactivate);
    $agent->assertSee('担当者を無効にしました。');
    assertContactJourneyScreen($agent, $clientPath, $client->name);
    $agent->assertScript(CONTACT_JOURNEY_LISTED, [$seeded, [$name, $email, '無効']]);
    assertContactJourneyAction($agent, "main button[aria-label=\"有効に戻す（{$name}）\"]", '有効に戻す', tabs: true);

    // 本人が、開いたままの画面で次の操作をすると、ログイン画面へ戻る
    $contact->assertPathIs("/client/work-reports/{$report->id}");
    pressOnContactJourney($contact, '稼働報告の一覧へ戻る', tabs: false, element: 'a');
    assertContactJourneyScreen($contact, '/login', 'Tulpa');
    BrowserActions::enter($contact, ['email' => $email, 'password' => $password]);
    pressOnContactJourney($contact, 'ログイン', tabs: false);
    $contact->assertSee('メールアドレスかパスワードが正しくありません。');
    assertContactJourneyScreen($contact, '/login', 'Tulpa');

    // 止めたのは本人だけ。エージェントは、そのまま続けられる
    BrowserActions::press($agent, 'nav:visible :text-is("ダッシュボード")');
    assertContactJourneyScreen($agent, '/agent', 'ダッシュボード');
})->with(['明るい表示' => [false], '暗い表示' => [true]]);

test('[024 U4] 空白の無い長い氏名とメールアドレスの担当者が、未招待・招待中・利用中・無効のどの状態で並んでも、狭い画面の担当者の一覧と招待の画面が、横にはみ出さない', function () {
    seed([DevelopmentUserSeeder::class]);
    $client = Client::factory()->createOne(['name' => '長い氏名の株式会社']);
    $long = fn (string $letter): array => [
        'name' => $letter.str_repeat('Abc123', 42),
        'email' => $letter.str_repeat('a', 63).'@'.implode('.', array_fill(0, 3, str_repeat('b', 60))).'.test',
    ];
    $uninvited = ClientContact::factory()->for($client)->createOne($long('u'));
    $invited = ClientContact::factory()->for($client)->createOne($long('i'));
    Invitation::factory()->forContact($invited)->createOne();
    ClientContact::factory()->for($client)->for(User::factory()->clientContact()->state($long('r')))->createOne($long('r'));
    ClientContact::factory()->for($client)->deactivated()->createOne($long('d'));

    $page = openClientOnContactJourney($client);

    // 値が枠に収まることは assertContactJourneyScreen() が見る。ここでは、長い値がそのまま出ていたことを確かめる
    $page->assertScript(CONTACT_JOURNEY_LISTED, array_map(
        fn (string $letter, string $state): array => [...array_values($long($letter)), $state],
        ['u', 'i', 'r', 'd'], ['未招待', '招待中', '利用中', '無効'],
    ));
    foreach (['i' => ['再発行する', '取り消す', '無効にする'], 'r' => ['無効にする'], 'd' => ['有効に戻す']] as $letter => $labels) {
        foreach ($labels as $label) {
            assertContactJourneyAction($page, "main button[aria-label=\"{$label}（{$long($letter)['name']}）\"]", $label, tabs: true);
        }
    }

    // 折り返したリンクは、中央が文字の無いところになりうるので、送った先で押せることだけを見る
    BrowserActions::press($page, "main a:text-is(\"{$uninvited->name}さんを招待する\")");
    assertContactJourneyScreen($page, "/agent/client-contacts/{$uninvited->id}/invitations/create", 'クライアント担当者の招待');
    $page->assertValue('[name="name"]', $uninvited->name);
    pressOnContactJourney($page, '登録リンクを作る', tabs: true);
    assertContactJourneyScreen($page, "/agent/client-contacts/{$uninvited->id}/invitations/create", '登録リンクを作りました');
});
