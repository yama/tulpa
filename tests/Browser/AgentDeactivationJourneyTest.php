<?php

use App\Models\Client;
use App\Models\ClientContact;
use App\Models\EngineerLead;
use App\Models\Invitation;
use App\Models\User;
use App\View\EngineerLeadDisplay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BrowserActions;
use Tests\Support\NarrowJourney;

// オーナーがエージェントを無効にし、本人が止まり、別のエージェントが担当を選び直し、オーナーが有効に戻すまでを、本物のブラウザの狭い画面で通す
// （ExecPlan 032 U3。access-control-and-roles.md「6.14」）。規則の細かい場合分けは tests/Feature の AgentDeactivationTest・AgentDeactivationLeadTest

uses(RefreshDatabase::class);

/** 担当者の選択肢の表記と、選ばれているもの */
const DEACTIVATION_JOURNEY_OPTIONS = <<<'JS'
    (() => {
        const select = document.querySelector('[name=assigned_agent_id]');

        return [[...select.options].map((option) => option.textContent.trim()), select.selectedOptions[0].textContent.trim()];
    })()
    JS;

/** ダッシュボードの、初回連絡が未実施の人の、氏名と担当者 */
const DEACTIVATION_JOURNEY_LEADS = '[...document.querySelectorAll("main tbody tr")].map((row) => [row.cells[0].textContent.trim(), row.cells[2].textContent.trim()])';

/**
 * 新しいブラウザの狭い画面でログインし、ダッシュボードに着く
 */
function loginOnDeactivationJourney(string $email, bool $dark = false): PendingAwaitablePage
{
    $page = NarrowJourney::open('/login', $dark);
    NarrowJourney::assertScreen($page, '/login', 'Tulpa');
    submitLoginOnDeactivationJourney($page, $email);
    NarrowJourney::assertScreen($page, '/agent', 'ダッシュボード');

    return $page;
}

function submitLoginOnDeactivationJourney(PendingAwaitablePage $page, string $email): void
{
    BrowserActions::enter($page, ['email' => $email, 'password' => 'password']);
    NarrowJourney::press($page, 'ログイン', tabs: false);
}

/**
 * オーナーのヘッダーから、エージェントの一覧を開く
 */
function openListOnDeactivationJourney(PendingAwaitablePage $page): void
{
    BrowserActions::press($page, 'header a:text-is("エージェント")');
    NarrowJourney::assertScreen($page, '/owner/agents', 'エージェント');
}

/**
 * 一覧の、そのエージェントのボタン（無効にする・有効に戻す）を押し、一覧に戻る
 */
function pressOnDeactivationJourney(PendingAwaitablePage $page, User $agent, string $label, string $notice): void
{
    $button = "main form[action$=\"/{$agent->id}/deactivation\"] button";
    NarrowJourney::assertAction($page, $button, $label, tabs: true);
    BrowserActions::press($page, $button);
    $page->assertSee($notice);
    NarrowJourney::assertScreen($page, '/owner/agents', 'エージェント');
}

test('[032 U3] 狭い画面で、オーナーが A を無効にすると、A は次の操作でログイン画面へ戻って入れず、B が担当を選び直し、オーナーが有効に戻すと A がまたログインできる', function (bool $dark) {
    User::factory()->owner()->createOne(['name' => 'オーナーの人', 'email' => 'owner@example.com']);
    $a = User::factory()->agent()->createOne(['name' => '高橋 三郎', 'email' => 'saburo@example.com']);
    $b = User::factory()->agent()->createOne(['name' => '小林 四郎', 'email' => 'shiro@example.com']);
    $lead = EngineerLead::factory()->createOne(['name' => '田中 五月', 'assigned_agent_id' => $a->id]);
    $detail = "/agent/engineer-leads/{$lead->id}";

    // A が画面を開いたままにする
    $ofA = loginOnDeactivationJourney('saburo@example.com', $dark);
    $ofA->assertScript(DEACTIVATION_JOURNEY_LEADS, [['田中 五月', '高橋 三郎']]);

    // オーナー
    $ofOwner = loginOnDeactivationJourney('owner@example.com', $dark);
    openListOnDeactivationJourney($ofOwner);
    $ofOwner->assertDontSee('担当のままの見込みエンジニア');
    pressOnDeactivationJourney($ofOwner, $a, '無効にする', 'エージェントを無効にしました。');
    $ofOwner->assertSee('担当のままの見込みエンジニア');
    NarrowJourney::assertAction($ofOwner, 'main a', '田中 五月', tabs: true);
    NarrowJourney::assertAction($ofOwner, 'main a', 'エンジニアの一覧', tabs: true);

    // A の次の操作と、ログインのし直し
    NarrowJourney::press($ofA, '田中 五月', tabs: true, element: 'a');
    NarrowJourney::assertScreen($ofA, '/login', 'Tulpa');
    submitLoginOnDeactivationJourney($ofA, 'saburo@example.com');
    $ofA->assertSee('メールアドレスかパスワードが正しくありません。');
    NarrowJourney::assertScreen($ofA, '/login', 'Tulpa');

    // B が担当を選び直す
    $ofB = loginOnDeactivationJourney('shiro@example.com', $dark);
    $ofB->assertScript(DEACTIVATION_JOURNEY_LEADS, [['田中 五月', '高橋 三郎（無効）']]);
    NarrowJourney::press($ofB, '田中 五月', tabs: true, element: 'a');
    NarrowJourney::assertScreen($ofB, $detail, '田中 五月');
    $ofB->assertScript(DEACTIVATION_JOURNEY_OPTIONS, [[EngineerLeadDisplay::UNASSIGNED, 'オーナーの人', '高橋 三郎（無効）', '小林 四郎'], '高橋 三郎（無効）']);
    BrowserActions::enter($ofB, [], ['assigned_agent_id' => (string) $b->id]);
    NarrowJourney::press($ofB, '担当者を保存する', tabs: true);
    $ofB->assertScript(DEACTIVATION_JOURNEY_OPTIONS, [[EngineerLeadDisplay::UNASSIGNED, 'オーナーの人', '小林 四郎'], '小林 四郎']);
    NarrowJourney::assertScreen($ofB, $detail, '田中 五月');
    expect($lead->refresh()->assigned_agent_id)->toBe($b->id);

    // オーナーが有効に戻す
    openListOnDeactivationJourney($ofOwner);
    $ofOwner->assertDontSee('田中 五月');
    pressOnDeactivationJourney($ofOwner, $a, '有効に戻す', 'エージェントを有効に戻しました。');

    submitLoginOnDeactivationJourney($ofA, 'saburo@example.com');
    NarrowJourney::assertScreen($ofA, '/agent', 'ダッシュボード');
    $ofA->assertScript(DEACTIVATION_JOURNEY_LEADS, [['田中 五月', '小林 四郎']]);
})->with(['明るい表示' => [false], '暗い表示' => [true]]);

test('[032 U3] 空白の無い長い氏名・会社名・メールアドレスでも、オーナーの一覧と見込みの詳細が、狭い画面で横にはみ出さない', function () {
    $name = fn (string $letter): string => $letter.str_repeat('Abc123', 42);
    $a = User::factory()->agent()->createOne(['name' => $name('a'), 'email' => 'a'.str_repeat('a', 63).'@'.implode('.', array_fill(0, 3, str_repeat('b', 60))).'.test']);
    User::factory()->owner()->createOne(['email' => 'owner@example.com']);
    $lead = EngineerLead::factory()->createOne(['name' => $name('l'), 'assigned_agent_id' => $a->id]);
    $contact = ClientContact::factory()->for(Client::factory()->state(['name' => $name('c')]))->createOne(['name' => $name('p')]);
    Invitation::factory()->forContact($contact)->createOne();

    $page = loginOnDeactivationJourney('owner@example.com');
    openListOnDeactivationJourney($page);
    pressOnDeactivationJourney($page, $a, '無効にする', 'エージェントを無効にしました。');
    $page->assertSee($name('p'))->assertSee($name('l'));
    NarrowJourney::press($page, $name('l'), tabs: true, element: 'a');
    NarrowJourney::assertScreen($page, "/agent/engineer-leads/{$lead->id}", $name('l'));
    $page->assertScript(DEACTIVATION_JOURNEY_OPTIONS.'[1]', "{$name('a')}（無効）");
    NarrowJourney::assertAction($page, 'main button', '担当者を保存する', tabs: true);
});
