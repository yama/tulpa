<?php

use App\Models\ClientContact;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\InterviewSupplement;
use App\Models\Invitation;
use App\Models\User;
use App\View\DashboardTasks;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\DashboardStates;
use Tests\Support\RegistrationForm;
use Tests\Support\RepositoryFiles;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\travelTo;

// エージェントとオーナーのダッシュボードの、対応の種類の一覧・まとめ・件数（ExecPlan 039 U1。open-questions.md「2.26」）。
// テストの名前の先頭の [039 U1-n] は、受け入れ条件の [U1] の n 行目。種類ごとの中身は、それぞれのテスト（TodayInterviewsTest など）

uses(RefreshDatabase::class);

beforeEach(function () {
    RegistrationForm::config();
    travelTo(CarbonImmutable::parse(DashboardStates::NOW, 'Asia/Tokyo'));
    actingAs(User::factory()->agent()->createOne(['name' => '佐藤']));
    // 何も無い環境では「はじめに」も出る（FirstStepsTest）。対応の無い見込みを1人置く
    DashboardStates::contacted();
});

/** まとめ（名前の付いた、リンクの並び） */
const DASHBOARD_SUMMARY = '//main//nav[@aria-label="今日の対応"]//li/a';

/**
 * ダッシュボードの中の文字（XPath ごと。続く空白は1つにする）
 *
 * @return list<string>
 */
function dashboardTexts(string $path): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.get('/agent')->assertOk()->getContent(), LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query($path) ?: [] as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $node->nodeValue));
    }

    return $texts;
}

/** 対応が1つも無いときの、画面の中の全部 */
const DASHBOARD_NOTHING = ['ダッシュボード', '今日は対応不要です'];

test('[039 U1-1] いちばん上のまとめに、種類の名前と件数が出て、同じ画面の中身へのリンクになる。初回連絡は20人と、全部で21人であることと、一覧へのリンクが出る', function (Closure $user) {
    /** @var User $viewer */
    $viewer = $user();
    actingAs($viewer);
    DashboardStates::reports(3);
    DashboardStates::leads(21);

    expect(dashboardTexts('//main/*[2]/@aria-label'))->toBe(['今日の対応'])
        ->and(dashboardTexts(DASHBOARD_SUMMARY))->toBe(['確認待ちの稼働報告 3件', '初回連絡が未実施の登録者 21人'])
        ->and(dashboardTexts(DASHBOARD_SUMMARY.'/@href'))->toBe(['#waiting-reports', '#first-contacts'])
        ->and(dashboardTexts('//section[@id="waiting-reports"]/h2 | //section[@id="first-contacts"]/h2'))->toBe(['確認待ちの稼働報告', '初回連絡が未実施の登録者'])
        ->and(dashboardTexts('//section[@id="waiting-reports"]/p'))->toBe(['全部で3件です。'])
        ->and(dashboardTexts('//section[@id="waiting-reports"]//tbody/tr'))->toHaveCount(3)
        ->and(dashboardTexts('//section[@id="first-contacts"]/p'))->toBe(['全部で21人です。登録の古い順に20人を出しています。エンジニアの一覧を見る'])
        ->and(dashboardTexts('//section[@id="first-contacts"]//tbody/tr'))->toHaveCount(20);
})->with([
    'エージェントの佐藤' => [fn () => User::factory()->agent()->createOne(['name' => '佐藤'])],
    'オーナーの高橋' => [fn () => User::factory()->owner()->createOne(['name' => '高橋'])],
]);

test('[039 U1-2] 種類が1つだけなら、まとめは出ず、中身と件数だけが出る', function () {
    DashboardStates::reports(1);

    expect(dashboardTexts('//main//nav'))->toBe([])
        ->and(dashboardTexts('//main//h2'))->toBe(['確認待ちの稼働報告'])
        ->and(dashboardTexts('//section[h2="確認待ちの稼働報告"]/h2/following-sibling::*[1]'))->toBe(['全部で1件です。']);
});

test('[039 U1-3] 確認待ちが30件あっても、全件が提出の古い順に並ぶ', function () {
    DashboardStates::reports(30);

    expect(dashboardTexts('//section[h2="確認待ちの稼働報告"]//tbody/tr/td[2]'))->toBe(array_map(fn (int $number): string => "案件{$number}", range(30, 1)))
        ->and(dashboardTexts('//section[h2="確認待ちの稼働報告"]/p'))->toBe(['全部で30件です。']);
});

test('[039 U1-4] 種類を1つずつだけある状態にすると、どれでも、その中身だけが出て、「今日は対応不要です」は出ない。種類の一覧に足したら、状態と中身のビューも要る', function () {
    $states = DashboardStates::only();
    expect(array_keys($states))->toBe(array_keys(DashboardTasks::HEADINGS))
        ->and(array_map(fn (string $file): string => basename($file, '.blade.php'), RepositoryFiles::files('resources/views/agent/dashboard')))->toEqualCanonicalizing(array_keys(DashboardTasks::HEADINGS))
        ->and(dashboardTexts('//main/*'))->toBe(DASHBOARD_NOTHING);

    foreach ($states as $key => $make) {
        DB::beginTransaction();
        $make();
        expect(dashboardTexts('//main//section/@id'))->toBe([$key])
            ->and(dashboardTexts('//main//h2'))->toBe([DashboardTasks::HEADINGS[$key] ?? null])
            ->and(dashboardTexts('//main//nav'))->toBe([])
            ->and(dashboardTexts('//main//*[contains(., "今日は対応不要です")]'))->toBe([]);
        DB::rollBack();
        expect(dashboardTexts('//main/*'))->toBe(DASHBOARD_NOTHING);
    }
});

test('[039 U1-5][039 U1-6] 全部の種類があると、まとめと中身が、停止と失敗の知らせ・今日の面談・確認待ち・初回連絡の順に出る。数の無い種類は名前だけになる', function () {
    // 作る順は、出る順と逆にする
    foreach (array_reverse(DashboardStates::only()) as $make) {
        $make();
    }

    expect(dashboardTexts(DASHBOARD_SUMMARY))->toBe([
        '登録フォームの受付', '登録フォームのファイル', '新規登録の通知', '今日の面談 1人', '確認待ちの稼働報告 1件', '初回連絡が未実施の登録者 1人',
    ])
        ->and(dashboardTexts('//main//h2'))->toBe(array_values(DashboardTasks::HEADINGS))
        ->and(dashboardTexts(DASHBOARD_SUMMARY.'/@href'))->toBe(array_map(fn (string $id): string => "#{$id}", dashboardTexts('//main//section/@id')));
});

test('[039 U1-5] 登録フォームを閉じている間は、停止と失敗の知らせは、まとめにも中身にも出ない', function () {
    foreach (DashboardStates::only() as $make) {
        $make();
    }
    RegistrationForm::config(['enabled' => false]);

    expect(dashboardTexts(DASHBOARD_SUMMARY))->toBe(['今日の面談 1人', '確認待ちの稼働報告 1件', '初回連絡が未実施の登録者 1人'])
        ->and(dashboardTexts('//main//h2'))->toBe(['今日の面談', '確認待ちの稼働報告', '初回連絡が未実施の登録者']);
});

test('[039 U1-7] 面談が今日の人が21人いると、まとめに全員の数、中身に20人までが出て、時刻を過ぎてもその日の終わりまで変わらない。翌日の人は数えない', function () {
    DashboardStates::interviews(21);
    EngineerLead::factory()->createOne([...DashboardStates::CONTACTED, 'interview_scheduled_at' => '2027-02-13 00:00:00']);
    DashboardStates::reports(1);
    $shown = fn (): array => [dashboardTexts(DASHBOARD_SUMMARY), dashboardTexts('//section[h2="今日の面談"]/p'), dashboardTexts('//section[h2="今日の面談"]//td')];

    $before = $shown();
    expect($before[0])->toBe(['今日の面談 21人', '確認待ちの稼働報告 1件'])
        ->and($before[1])->toBe(['全部で21人です。時刻の早い順に20人を出しています。'])
        ->and($before[2])->toHaveCount(80);
    expect(array_slice($before[2], 2, 2))->toBe(['未定', 'まだ送っていません'])->and($before[2][0])->toBe('15:00');

    foreach (['2027-02-12 15:01:00', '2027-02-12 23:59:59'] as $time) {
        travelTo(CarbonImmutable::parse($time, 'Asia/Tokyo'));
        expect($shown())->toBe($before);
    }
    travelTo(CarbonImmutable::parse('2027-02-13 00:00:00', 'Asia/Tokyo'));
    expect(dashboardTexts(DASHBOARD_SUMMARY))->toBe(['今日の面談 1人', '確認待ちの稼働報告 1件']);
});

/**
 * ダッシュボードを1回開く間の、問い合わせの数
 */
function dashboardQueryCount(): int
{
    // 前の要求で読んだ関連を持ち越さないよう、ユーザーを読み直す
    actingAs(User::query()->where('name', '佐藤')->firstOrFail());
    DB::flushQueryLog();
    DB::enableQueryLog();
    get('/agent')->assertOk();
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

test('[039 U1-8] 件数のある種類を1件から24件に増やしても、問い合わせの数は変わらない', function (Closure $make) {
    $make(1);
    $first = dashboardQueryCount();
    $make(23);

    expect($first)->toBeGreaterThan(0)->and(dashboardQueryCount())->toBe($first);
})->with([
    '今日の面談' => [DashboardStates::interviews(...)],
    '確認待ちの稼働報告' => [DashboardStates::reports(...)],
    '初回連絡が未実施の登録者' => [DashboardStates::leads(...)],
]);

test('[039 U1-8] 対応が何も無いときの問い合わせは、種類ごとに決まった数で済み、対応の無い記録が増えても変わらない', function () {
    // 受付・ファイル・通知・確認待ちが1つずつ、今日の面談と初回連絡が、人と全員の数の2つずつ。「はじめに」を出すかで、クライアント・エンジニア・見込みの有無が最大3つ（U2）。上の帯で、デモ中かを1つ（ExecPlan 040 U1）
    expect(dashboardTexts('//main/*'))->toBe(DASHBOARD_NOTHING)->and(dashboardQueryCount())->toBe(8 + 3 + 1);

    EngineerLead::factory()->count(24)->create(DashboardStates::CONTACTED);
    expect(dashboardTexts('//main/*'))->toBe(DASHBOARD_NOTHING)->and(dashboardQueryCount())->toBe(8 + 3 + 1);
});

test('[039 U1-9] 今日が次のアクション期日の人・期限の切れた招待・リンクから届いた補足があっても、どれも出ず、「今日は対応不要です」になる', function () {
    $lead = EngineerLead::factory()->createOne([...DashboardStates::CONTACTED, 'next_action_on' => '2027-02-12']);
    InterviewSupplement::factory()->for($lead)->fromLink()->createOne(['logged_at' => '2027-02-12 09:00:00']);
    Invitation::factory()->createOne(['engineer_lead_id' => $lead->id, 'expires_at' => '2027-02-11 10:00:00']);
    Invitation::factory()->createOne(['expires_at' => '2027-02-11 10:00:00']);
    Invitation::factory()->forContact(ClientContact::factory()->createOne())->createOne(['expires_at' => '2027-02-11 10:00:00']);

    expect(dashboardTexts('//main/*'))->toBe(DASHBOARD_NOTHING);
});

test('[039 U1-10] 初回連絡を記録していない人は、招待中は出ず、招待が期限切れになると、中身とまとめの人数に入る', function () {
    DashboardStates::reports(1);
    DashboardStates::leads(1);
    $lead = EngineerLead::query()->where('name', '鈴木 次郎')->sole();
    Invitation::factory()->createOne(['engineer_lead_id' => $lead->id, 'expires_at' => '2027-02-12 10:00:01']);
    expect(dashboardTexts('//main//h2'))->toBe(['確認待ちの稼働報告']);

    travelTo(CarbonImmutable::parse('2027-02-12 10:00:01', 'Asia/Tokyo'));
    expect(dashboardTexts(DASHBOARD_SUMMARY))->toBe(['確認待ちの稼働報告 1件', '初回連絡が未実施の登録者 1人'])
        ->and(dashboardTexts('//section[h2="初回連絡が未実施の登録者"]//td'))->toBe(['鈴木 次郎', '2027-02-10 09:15', '未定']);
});

test('[039 U1-12] エンジニアとクライアント担当者は 403、未ログインは /login へ送る', function () {
    DashboardStates::leads(1);
    foreach ([Engineer::factory()->createOne()->user()->sole(), ClientContact::factory()->for(User::factory()->clientContact())->createOne()->user()->sole()] as $user) {
        actingAs($user);
        get('/agent')->assertForbidden()->assertDontSee('鈴木 次郎');
    }
    auth()->logout();
    get('/agent')->assertRedirect('/login');
});

test('[039 U1 の推奨] 並べる人を読んだ後に、その人たちが対象から外れても、全員の数は、出ている行の数を下回らない', function (Closure $make, array $moved, string $heading) {
    /** @var array<string, string> $moved */
    $make(3);
    $isMoved = false;
    DB::listen(function (QueryExecuted $query) use (&$isMoved, $moved): void {
        if (! $isMoved && str_contains($query->sql, 'from `engineer_leads`') && str_ends_with($query->sql, 'limit 20')
            && str_contains($query->sql, array_key_first($moved) === 'interview_scheduled_at' ? '`interview_scheduled_at` >=' : '`first_contacted_at` is null')) {
            $isMoved = true;
            DB::table('engineer_leads')->update($moved);
        }
    });

    $texts = dashboardTexts("//section[h2=\"{$heading}\"]/p | //section[h2=\"{$heading}\"]//tbody/tr/td[1]");
    expect($isMoved)->toBeTrue()->and($texts)->toHaveCount(4)->and($texts[0])->toStartWith('全部で3人です。')
        ->and(str_contains($texts[0], '人を出しています'))->toBeFalse();
})->with([
    '今日の面談' => [DashboardStates::interviews(...), ['interview_scheduled_at' => '2027-02-20 15:00:00'], '今日の面談'],
    '初回連絡が未実施の登録者' => [DashboardStates::leads(...), DashboardStates::CONTACTED, '初回連絡が未実施の登録者'],
]);
