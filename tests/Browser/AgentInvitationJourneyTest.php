<?php

use App\Enums\UserRole;
use App\Models\Invitation;
use App\Models\User;
use Database\Seeders\DevelopmentUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserMemory;
use Tests\Support\NarrowJourney;

use function Pest\Laravel\seed;

// オーナーが、本物のブラウザの狭い画面でエージェントを招待し、招待された本人が、同じ幅の画面でリンクを開いて登録し、ログインする
// （ExecPlan 030 U3。access-control-and-roles.md「6.12」）。規則の細かい場合分けは tests/Feature の AgentInvitationTest・AgentListTest

uses(RefreshDatabase::class);

const AGENT_JOURNEY_PASSWORD = 'himitsu-no-aikotoba';

/** 見出しごとの、カードの氏名とメールアドレス */
const AGENT_JOURNEY_LISTED = <<<'JS'
    [...document.querySelectorAll('main section')].map((section) => [section.querySelector('h2').textContent.trim(),
        [...section.querySelectorAll('.card')].map((card) => [...card.querySelectorAll('dd')].slice(0, 2).map((dd) => dd.textContent.trim()))])
    JS;

/**
 * ヘッダーの中身が、重ならずに画面の幅に収まり、「エージェント」とログアウトが折り返さずに押せるか。
 * 氏名は、入り切らない分を省いて出す
 */
const AGENT_JOURNEY_HEADER_FITS = <<<'JS'
    (() => {
        scrollTo(0, 0);
        const header = document.querySelector('header');
        const boxes = [...header.children].map((child) => child.getBoundingClientRect());
        const actions = [...header.querySelectorAll('a, button')];

        return header.scrollWidth <= header.clientWidth
            && boxes.every((box, index) => box.width > 0 && box.right <= innerWidth && (index === 0 || boxes[index - 1].right <= box.left))
            && actions.map((action) => action.textContent.trim()).join() === 'エージェント,ログアウト'
            && actions.every((action) => {
                const box = action.getBoundingClientRect();
                const text = document.createRange();
                text.selectNodeContents(action);
                const lines = new Set([...text.getClientRects()].filter((rect) => rect.width > 0).map((rect) => Math.round(rect.top)));

                return lines.size === 1 && action.contains(document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2));
            });
    })()
    JS;

/**
 * オーナーが狭い画面でログインし、ヘッダーの「エージェント」から一覧を開く
 */
function openListOnAgentJourney(string $email, bool $dark = false): PendingAwaitablePage
{
    $page = NarrowJourney::open('/login', $dark);
    NarrowJourney::assertScreen($page, '/login', 'Tulpa');
    BrowserActions::enter($page, ['email' => $email, 'password' => DevelopmentUserSeeder::PASSWORD]);
    NarrowJourney::press($page, 'ログイン', tabs: false);
    NarrowJourney::assertScreen($page, '/agent', 'ダッシュボード');
    $page->assertScript(AGENT_JOURNEY_HEADER_FITS);
    BrowserActions::press($page, 'header a:text-is("エージェント")');
    NarrowJourney::assertScreen($page, '/owner/agents', 'エージェント');

    return $page;
}

/**
 * 一覧から招待し、登録リンクを出した画面で終わる。登録リンクを返す
 */
function issueOnAgentJourney(PendingAwaitablePage $page, string $name, string $email): string
{
    NarrowJourney::press($page, 'エージェントを招待する', tabs: true, element: 'a');
    NarrowJourney::assertScreen($page, '/owner/agents/invitations/create', 'エージェントの招待');
    NarrowJourney::assertAction($page, 'main a', 'エージェントの一覧へ戻る', tabs: true);
    BrowserActions::enter($page, ['name' => $name, 'email' => $email]);
    NarrowJourney::press($page, '登録リンクを作る', tabs: true);
    NarrowJourney::assertScreen($page, '/owner/agents/invitations/create', '登録リンクを作りました');
    // 値が枠に収まることは assertScreen() が見る。ここでは、値がそのまま出ていたことを確かめる
    $page->assertScript('[...document.querySelectorAll("main dd")].map((dd) => dd.textContent.trim()).slice(0, 2)', [$name, $email]);
    NarrowJourney::assertAction($page, 'main button', 'リンクを写す', tabs: true);
    $link = $page->script('document.querySelector("main [x-ref=text]").textContent.trim()');
    assert(is_string($link));
    expect(parse_url($link, PHP_URL_PATH))->toMatch('#^/invitations/[A-Za-z0-9]{40}$#');

    return $link;
}

/**
 * ログアウトし、同じ画面の幅で登録リンクを開く
 */
function openLinkOnAgentJourney(PendingAwaitablePage $page, string $link): void
{
    BrowserActions::press($page, 'header button:text-is("ログアウト")');
    NarrowJourney::assertScreen($page, '/login', 'Tulpa');
    BrowserMemory::forget();
    $page->navigate($link);
    NarrowJourney::assertScreen($page, (string) parse_url($link, PHP_URL_PATH), 'Tulpaへの登録');
}

test('[030 U3] オーナーが狭い画面でエージェントを招待して登録リンクを受け取り、ログアウトした後、本人がリンクを開いて登録し、ログインしてエージェントのダッシュボードに着く', function (bool $dark) {
    seed(DevelopmentUserSeeder::class);
    [$name, $email] = ['高橋 三郎', 'saburo@example.com'];
    $seeded = User::query()->where('role', UserRole::Agent)->sole();
    $registered = ['登録済みのエージェント', [[$seeded->name, $seeded->email]]];

    $page = openListOnAgentJourney('owner@tulpa.test', $dark);
    $page->assertScript(AGENT_JOURNEY_LISTED, [['招待中', []], $registered]);
    $link = issueOnAgentJourney($page, $name, $email);
    $page->assertSee('登録した人は、エージェントとして');

    NarrowJourney::press($page, 'エージェントの一覧へ戻る', tabs: true, element: 'a');
    NarrowJourney::assertScreen($page, '/owner/agents', 'エージェント');
    $page->assertScript(AGENT_JOURNEY_LISTED, [['招待中', [[$name, $email]]], $registered]);
    foreach (['再発行する', '取り消す'] as $label) {
        NarrowJourney::assertAction($page, 'main button', $label, tabs: true);
    }

    // ここから、招待された本人
    openLinkOnAgentJourney($page, $link);
    $page->assertValue('[name="name"]', $name)
        ->assertScript('document.querySelector("main input[readonly]").value', $email);
    BrowserActions::enter($page, ['password' => AGENT_JOURNEY_PASSWORD, 'password_confirmation' => AGENT_JOURNEY_PASSWORD]);
    NarrowJourney::press($page, '登録する', tabs: false);
    NarrowJourney::assertScreen($page, '/login', 'Tulpa');
    $page->assertSee('登録が済みました。');
    BrowserActions::enter($page, ['email' => $email, 'password' => AGENT_JOURNEY_PASSWORD]);
    NarrowJourney::press($page, 'ログイン', tabs: false);
    NarrowJourney::assertScreen($page, '/agent', 'ダッシュボード');
    // オーナーだけの画面への入口は出ない
    $page->assertScript('[...document.querySelectorAll("header :is(a, button)")].map((action) => action.textContent.trim())', ['ログアウト']);

    expect(User::query()->where('email', $email)->sole()->role)->toBe(UserRole::Agent)
        ->and(Invitation::query()->count())->toBe(0);
})->with(['明るい表示' => [false], '暗い表示' => [true]]);

test('[030 U3] 空白の無い長い氏名とメールアドレスでも、オーナーのヘッダーと一覧・招待・再発行の画面と、登録の画面が、狭い画面で横にはみ出さない', function () {
    $long = fn (string $letter): array => [
        'name' => $letter.str_repeat('Abc123', 42),
        'email' => $letter.str_repeat('a', 63).'@'.implode('.', array_fill(0, 3, str_repeat('b', 60))).'.test',
    ];
    User::factory()->owner()->createOne(['name' => $long('o')['name'], 'email' => 'owner@example.com', 'password' => DevelopmentUserSeeder::PASSWORD]);
    User::factory()->agent()->createOne($long('r'));
    Invitation::factory()->forAgent()->createOne($long('i'));

    $page = openListOnAgentJourney('owner@example.com');
    $page->assertScript(AGENT_JOURNEY_LISTED, [['招待中', [array_values($long('i'))]], ['登録済みのエージェント', [array_values($long('r'))]]])
        ->assertScript(AGENT_JOURNEY_HEADER_FITS);
    foreach (['再発行する', '取り消す'] as $label) {
        NarrowJourney::assertAction($page, 'main button', $label, tabs: true);
    }
    NarrowJourney::press($page, '再発行する', tabs: true);
    NarrowJourney::assertScreen($page, '/owner/agents/invitations/'.Invitation::query()->sole()->uuid.'/reissue', '登録リンクを作りました');
    NarrowJourney::press($page, 'エージェントの一覧へ戻る', tabs: true, element: 'a');
    NarrowJourney::assertScreen($page, '/owner/agents', 'エージェント');

    $link = issueOnAgentJourney($page, ...array_values($long('n')));
    $page->assertScript(AGENT_JOURNEY_HEADER_FITS);
    openLinkOnAgentJourney($page, $link);
    $page->assertValue('[name="name"]', $long('n')['name']);
    NarrowJourney::assertAction($page, 'main button', '登録する', tabs: false);
});
