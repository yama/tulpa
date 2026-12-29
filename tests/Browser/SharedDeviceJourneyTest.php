<?php

use App\Enums\ContractPartyType;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserMemory;
use Tests\Support\PageSmoke;

use function Pest\Laravel\travelTo;

// 1台の端末を続けて使う2人のエンジニアで、ログアウトの後の「戻る」に前の人の画面が出ないこと（ExecPlan 027 U2。ui-and-screen-design.md「5.4」）。
// Playwright は Chromium を --disable-back-forward-cache で起動するので、ここで確かめるのは、「戻る」で通常のキャッシュ（HTTP キャッシュ）の
// 画面が出ずサーバへ読み直すことだけ。画面を丸ごと保持する仕組み（bfcache）と iPhone の動きは、実際の端末で見る（open-questions.md「2.13」）

uses(RefreshDatabase::class);

/**
 * 画面の HTML（見えない所も含む）にある語
 *
 * @param  list<string>  $words
 */
function sharedDeviceWords(array $words): string
{
    return json_encode($words, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).'.filter((word) => document.documentElement.outerHTML.includes(word))';
}

function loginOnSharedDevice(PendingAwaitablePage $page, string $email): void
{
    BrowserActions::enter($page, ['email' => $email, 'password' => 'password']);
    BrowserActions::press($page, 'ログイン');
    $page->assertPathIs('/engineer')->assertScript('document.querySelector("h1")?.textContent.trim()', 'ホーム');
}

test('作業開始を記録して契約を見た人がログアウトした後に「戻る」を押すと、ログイン画面になり、氏名も案件名も出ない。次にログインした人の画面にも出ない', function () {
    // 固定する日を今より後にする理由は WorkRecordJourneyTest の startWorkRecordJourneyDay() と同じ
    travelTo(CarbonImmutable::create(CarbonImmutable::now('Asia/Tokyo')->year + 1, 1, 15, 9, 0, 0, 'Asia/Tokyo'));
    [$yamada, $sato, $title] = ['山田 花子', '佐藤 次郎', '架空の在庫管理の案件'];
    $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['name' => $yamada, 'email' => 'yamada@example.com']))->createOne();
    User::factory()->engineer()->createOne(['name' => $sato, 'email' => 'sato@example.com']);
    Contract::factory()->for(Project::factory()->for(Client::factory())->state(['title' => $title]))->for($engineer)->createOne([
        'contract_party_type' => ContractPartyType::AgentEngineer,
        'start_date' => CarbonImmutable::today()->startOfMonth()->toDateString(),
        'end_date' => CarbonImmutable::today()->endOfMonth()->toDateString(),
    ]);
    $words = sharedDeviceWords([$yamada, $sato, $title]);

    $page = visit('/login');
    $page->resize(390, 844);
    loginOnSharedDevice($page, 'yamada@example.com');
    BrowserActions::press($page, 'main button:text-is("作業開始")');
    $page->assertSee('作業開始を記録しました（9:00）');
    BrowserActions::press($page, 'nav:visible :text-is("契約")');
    $page->assertPathIs('/engineer/contracts')->assertScript($words, [$yamada, $title]);

    BrowserActions::press($page, 'ログアウト');
    $page->assertPathIs('/login')->assertScript($words, []);

    // 1回目は「契約」、2回目は「ホーム」へ戻ろうとする
    foreach (['契約', 'ホーム'] as $screen) {
        BrowserMemory::forget();
        $page->back();
        $page->assertScript('performance.getEntriesByType("navigation")[0].type', 'back_forward')
            ->assertPathIs('/login')
            ->assertVisible('input[name="email"]')
            ->assertScript($words, []);
        PageSmoke::assertClean($page);
    }

    loginOnSharedDevice($page, 'sato@example.com');
    $page->assertScript($words, [$sato]);
    PageSmoke::assertClean($page);
});

// 静的なファイルはサーバが直に返し、Laravel を通らない（ここでは Pest のサーバ）。ルートの指定が届く場所へ移ると落ちる
test('生成物の CSS とアイコンは、残させない指定の対象にならない', function () {
    $page = visit('/login');

    $page->assertScript(<<<'JS'
        (async () => {
            const links = [...document.querySelectorAll('link[rel=stylesheet], link[rel=icon], link[rel=apple-touch-icon]')];
            const responses = await Promise.all(links.map((link) => fetch(link.href)));

            return responses.map((response, index) => `${links[index].rel} ${response.status} ${(response.headers.get('Cache-Control') ?? '').includes('no-store')}`).sort();
        })()
        JS, ['apple-touch-icon 200 false', 'icon 200 false', 'stylesheet 200 false']);
});
