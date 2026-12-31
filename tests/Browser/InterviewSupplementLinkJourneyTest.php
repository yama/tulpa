<?php

use App\Enums\EngineerLeadStatus;
use App\Http\Requests\WriteInterviewSupplementRequest;
use App\Models\EngineerLead;
use App\Models\InterviewSupplement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserMemory;
use Tests\Support\NarrowJourney;
use Tests\Support\RegistrationForm;

// 担当者が狭い画面で補足を書くリンクを出して写し、正式登録の前の人が、ログインしていない別のブラウザで開いて送り、担当者が読む
// （ExecPlan 036 U6。access-control-and-roles.md「6.18」）。規則の細かい場合分けは InterviewSupplementLinkTest（Feature）

uses(RefreshDatabase::class);

beforeEach(fn () => RegistrationForm::config());

/** 画面に出ている、補足を書くリンク */
const SUPPLEMENT_JOURNEY_LINK = 'document.querySelector("main [x-ref=text]").textContent.trim()';

/** 詳細の「本人の補足」に出ている、届いた文と、リンクから届いた印の数 */
const SUPPLEMENT_JOURNEY_SHOWN = <<<'JS'
    (() => {
        const section = [...document.querySelectorAll('main section')].find((section) => section.querySelector('h2').textContent === '本人の補足');
        const texts = [...section.querySelectorAll('dl')].filter((list) => [...list.querySelectorAll('dt')].some((term) => term.textContent.trim() === '本文'));

        return [texts.map((list) => [...list.querySelectorAll('dd')].at(-1).innerText), section.innerText.split('リンクから届いた文です。本人が書いたかは確かめていません。').length - 1];
    })()
    JS;

const SUPPLEMENT_JOURNEY_RECEIVED = '/interview-supplements/received';

/**
 * 担当の佐藤が狭い画面でログインし、一覧から花子の詳細を開く
 */
function openLeadOnSupplementJourney(EngineerLead $lead, bool $dark = false): PendingAwaitablePage
{
    BrowserMemory::forget();
    $login = visit('/login', ['permissions' => ['clipboard-read', 'clipboard-write']]);
    $page = $dark ? $login->inDarkMode() : $login->inLightMode();
    $page->resize(390, 844);
    BrowserActions::enter($page, ['email' => (string) $lead->assignedAgent?->email, 'password' => 'password']);
    NarrowJourney::press($page, 'ログイン', tabs: false);
    NarrowJourney::assertScreen($page, '/agent', 'ダッシュボード');
    BrowserActions::press($page, 'nav:visible :text-is("エンジニア")');
    NarrowJourney::assertScreen($page, '/agent/engineers', 'エンジニア');
    NarrowJourney::press($page, $lead->name, tabs: true, element: 'a');
    NarrowJourney::assertScreen($page, "/agent/engineer-leads/{$lead->id}", $lead->name);

    return $page;
}

/**
 * 詳細からリンクを出し、出した画面のリンクを返す
 */
function issueOnSupplementJourney(PendingAwaitablePage $page, EngineerLead $lead): string
{
    $screen = "/agent/engineer-leads/{$lead->id}/supplement-link/create";
    NarrowJourney::press($page, '補足を書くリンクを出す画面へ進む', tabs: true, element: 'a');
    NarrowJourney::assertScreen($page, $screen, '補足を書くリンクを出す');
    NarrowJourney::press($page, 'リンクを出す', tabs: true);
    NarrowJourney::assertScreen($page, $screen, '補足を書くリンクを出しました');
    $link = $page->script(SUPPLEMENT_JOURNEY_LINK);
    assert(is_string($link));
    expect((string) parse_url($link, PHP_URL_PATH))->toMatch('#^/interview-supplements/[A-Za-z0-9]{40}$#');

    return $link;
}

/**
 * 開いてある書く画面で、書いて送る
 */
function sendOnSupplementJourney(PendingAwaitablePage $page, string $link, string $content): void
{
    NarrowJourney::assertScreen($page, (string) parse_url($link, PHP_URL_PATH), '面談の補足');
    // 前に書いた文は出ない
    $page->assertValue('[name="content"]', '');
    BrowserActions::enter($page, ['content' => $content]);
    NarrowJourney::press($page, '送る', tabs: false);
    NarrowJourney::assertScreen($page, SUPPLEMENT_JOURNEY_RECEIVED, '面談の補足が届きました');
    $page->assertDontSee($content);
}

/**
 * ブラウザの「戻る」を押す。Pest の back() は、着いた先がエラーの画面だと、もう1つ前まで戻るので使わない
 */
function backOnSupplementJourney(PendingAwaitablePage $page): void
{
    BrowserMemory::forget();
    $page->script('void setTimeout(() => history.back(), 0)');
    $page->assertScript('performance.getEntriesByType("navigation")[0].type', 'back_forward');
}

/**
 * 担当が佐藤の、保留の花子
 *
 * @param  array<string, mixed>  $attributes
 */
function leadOnSupplementJourney(array $attributes = []): EngineerLead
{
    $sato = User::factory()->agent()->createOne(['name' => '佐藤']);

    return EngineerLead::factory()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com', 'status' => EngineerLeadStatus::OnHold, 'assigned_agent_id' => $sato->id, ...$attributes]);
}

test('[U6-1] 佐藤が狭い画面でリンクを出して写し、ログインしていない別のブラウザで開いて1通送り、もう一度開いて書き足し、佐藤が2通を読んで、状態を「保留」から「継続フォロー」に変える', function (bool $dark) {
    $lead = leadOnSupplementJourney();
    $detail = "/agent/engineer-leads/{$lead->id}";
    $agent = openLeadOnSupplementJourney($lead, $dark);
    $agent->assertSee('本人の補足はまだありません。');
    $link = issueOnSupplementJourney($agent, $lead);
    NarrowJourney::press($agent, 'リンクを写す', tabs: true);
    $agent->assertSee('写しました。')
        ->assertScript('navigator.clipboard.readText().then((copied) => copied === '.SUPPLEMENT_JOURNEY_LINK.')');

    $visitor = NarrowJourney::open($link, $dark);
    // 渡した人の登録内容も、担当者も、ログイン後のタブも出ない
    $visitor->assertDontSee('山田 花子')->assertDontSee('佐藤')->assertScript('document.querySelectorAll(".dock").length', 0);
    sendOnSupplementJourney($visitor, $link, '設計を2年まとめた経験を話せませんでした');
    BrowserMemory::forget();
    $visitor->navigate($link);
    sendOnSupplementJourney($visitor, $link, '週3日からでも参加できます');

    NarrowJourney::press($agent, '見込みエンジニアの詳細へ戻る', tabs: true, element: 'a');
    NarrowJourney::assertScreen($agent, $detail, '山田 花子');
    $agent->assertScript(SUPPLEMENT_JOURNEY_SHOWN, [['週3日からでも参加できます', '設計を2年まとめた経験を話せませんでした'], 2])
        ->assertSee('2通（3通まで）');
    BrowserActions::press($agent, 'nav:visible :text-is("エンジニア")');
    NarrowJourney::assertScreen($agent, '/agent/engineers', 'エンジニア');
    $agent->assertSee('本人の補足 2件（いちばん新しいもの:');
    NarrowJourney::press($agent, '山田 花子', tabs: true, element: 'a');
    NarrowJourney::assertScreen($agent, $detail, '山田 花子');

    NarrowJourney::press($agent, '状態を変える', tabs: true, element: 'a');
    NarrowJourney::assertScreen($agent, "{$detail}/state", '状態の変更');
    // 補足が届いても、状態は変わっていない
    $agent->assertSelected('status', EngineerLeadStatus::OnHold->value);
    BrowserActions::enter($agent, [], ['status' => '継続フォロー']);
    NarrowJourney::press($agent, '保存する', tabs: true);
    NarrowJourney::assertScreen($agent, $detail, '山田 花子');

    expect($lead->fresh()?->status)->toBe(EngineerLeadStatus::FollowUp)
        ->and(InterviewSupplement::query()->count())->toBe(2);
})->with(['明るい表示' => [false], '暗い表示' => [true]]);

test('[U6-2] 空白の無い長い補足・氏名・会社名・問い合わせ先・リンクでも、リンクを出した画面・書く画面・送った後の画面・詳細・本文を消す確認が、狭い画面で横にはみ出さない', function () {
    RegistrationForm::config(['company_name' => str_repeat('Kaisha', 20), 'contact' => str_repeat('c', 60).'@'.str_repeat('d', 60).'.example.com']);
    $lead = leadOnSupplementJourney(['name' => str_repeat('Abc123', 30)]);
    $text = str_repeat('Xyz78', 1000);
    $agent = openLeadOnSupplementJourney($lead);
    $link = issueOnSupplementJourney($agent, $lead);
    // 1行に収まらない長さで、確かめが空振りしていない
    $agent->assertScript('document.querySelector("main [x-ref=text]").getBoundingClientRect().height > 2 * parseFloat(getComputedStyle(document.querySelector("main [x-ref=text]")).lineHeight)');

    sendOnSupplementJourney(NarrowJourney::open($link), $link, $text);

    NarrowJourney::press($agent, '見込みエンジニアの詳細へ戻る', tabs: true, element: 'a');
    NarrowJourney::assertScreen($agent, "/agent/engineer-leads/{$lead->id}", $lead->name);
    $agent->assertScript(SUPPLEMENT_JOURNEY_SHOWN, [[$text], 1]);
    NarrowJourney::press($agent, '本文を消す画面へ進む', tabs: true, element: 'a');
    NarrowJourney::assertScreen($agent, "/agent/engineer-leads/{$lead->id}/interview-supplements/".InterviewSupplement::query()->sole()->id.'/erasure', 'リンクから届いた文の本文の削除');
    $agent->assertSee($text);
    NarrowJourney::assertAction($agent, 'main button', '本文を消す', tabs: true);
});

test('[U6-3] 送った後に「戻る」を押すと、書く画面が空の欄で出て、書いた文はどこにも出ない。入力の誤りで直してから送っても、同じ', function (bool $isCorrected) {
    $lead = leadOnSupplementJourney();
    $agent = openLeadOnSupplementJourney($lead);
    $link = issueOnSupplementJourney($agent, $lead);
    $path = (string) parse_url($link, PHP_URL_PATH);
    $text = '設計を2年まとめた経験を話せませんでした';
    $page = NarrowJourney::open($link);
    if ($isCorrected) {
        BrowserActions::enter($page, ['content' => $text.str_repeat('あ', WriteInterviewSupplementRequest::CONTENT_MAX)]);
        NarrowJourney::press($page, '送る', tabs: false);
        $page->assertVisible('#error-content');
        NarrowJourney::assertScreen($page, $path, '面談の補足');
        // 誤りのときは、書いた文が残る
        $page->assertScript('document.querySelector("[name=content]").value.startsWith("設計を2年")');
        BrowserActions::enter($page, ['content' => $text]);
        NarrowJourney::press($page, '送る', tabs: false);
        NarrowJourney::assertScreen($page, SUPPLEMENT_JOURNEY_RECEIVED, '面談の補足が届きました');
    } else {
        sendOnSupplementJourney($page, $link, $text);
    }

    backOnSupplementJourney($page);
    NarrowJourney::assertScreen($page, $path, '面談の補足');
    $page->assertValue('[name="content"]', '')
        ->assertScript('document.documentElement.outerHTML.includes("設計を2年")', false);

    // 戻った画面からも送れて、前の文は送り直されない
    sendOnSupplementJourney($page, $link, '週3日からでも参加できます');
    expect(InterviewSupplement::query()->orderBy('id')->pluck('content')->all())->toBe([$text, '週3日からでも参加できます']);
})->with(['そのまま送る' => [false], '誤りを直して送る' => [true]]);
