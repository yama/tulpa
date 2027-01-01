<?php

use App\Enums\ContractPartyType;
use App\Enums\WorkReportStatus;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\AssertionFailedError;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\travelTo;

// エンジニアのホームの組み方（ExecPlan 039 U3。ui-and-screen-design.md「3.1」、open-questions.md「2.26」）。
// テストの名前の先頭の [039 U3-n] は、受け入れ条件の [U3] の n 行目。「今」は2027年2月12日（金）20時0分（日本時間）。
// 今日の記録と選ぶ画面の細かい場合分けは EngineerHomeScreenTest、累計と見込みの求め方と、問い合わせの数・読む列（[U3] の5行目）は
// EngineerHomeMonthTimesTest

uses(RefreshDatabase::class);

beforeEach(function () {
    travelTo(CarbonImmutable::parse('2027-02-12 20:00:00', 'Asia/Tokyo'));
});

/** 今日の稼働記録に添える説明と、「稼働」へのリンク */
const HOME_OVERVIEW_NOTES = '時刻は精算の明細です。作業する時間帯を指定するものではありません。 記録は後からまとめて入れてもかまいません。 「稼働」で過去の日の記録を入れる';

/** 見込みの求め方の説明 */
const HOME_OVERVIEW_EXPLANATION = '月末見込みは、最後に記録した日までのペースが月末まで続くとみなした時間です。平日は、契約の期間内の月曜から金曜を、祝日も含めて数えます。作業終了の無い区間は、累計にも見込みにも入りません。';

/** 契約が無い人に出す文 */
const HOME_OVERVIEW_EMPTY = 'ホーム 稼働中の契約がありません。 契約の期間に入ると、ここで作業開始と作業終了を記録できます。 契約は「契約」、過去の日の記録は「稼働」、スキルシートは「プロフィール」で開けます。';

/** エンジニアの花子でログインする（スキルシートは未登録） */
function homeOverviewLogin(): Engineer
{
    $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['name' => '花子']))->createOne();
    actingAs($engineer->user()->sole());

    return $engineer;
}

function homeOverviewContract(Engineer $engineer, string $title = '案件A', string $start = '2027-01-01', string $end = '2027-03-31', ContractPartyType $party = ContractPartyType::AgentEngineer): Contract
{
    return Contract::factory()
        ->for(Project::factory()->for(Client::factory()->state(['name' => '株式会社見本']))->state(['title' => $title]))
        ->for($engineer)
        ->createOne([
            'contract_party_type' => $party, 'start_date' => $start, 'end_date' => $end,
            'rate' => 700000, 'settlement_min' => 140, 'settlement_max' => 180, 'payment_terms_days' => 30,
        ]);
}

/**
 * 2月1日〜12日の平日のうち6日に、9時から17時までを記録する（計48時間。最後は12日。9日の記録は無い）
 */
function homeOverviewRecordSixDays(Contract $contract): void
{
    foreach (['01', '03', '05', '08', '10', '12'] as $day) {
        WorkRecord::factory()->for($contract)->createOne(['work_date' => "2027-02-{$day}", 'start_time' => '09:00:00', 'end_time' => '17:00:00']);
    }
}

/** $month（例: 2027-01）の記録と、差し戻された報告を1つずつ作る（記録の無い月の差戻しは、ホームに出ない） */
function homeOverviewReturned(Contract $contract, string $month): void
{
    WorkRecord::factory()->for($contract)->createOne(['work_date' => "{$month}-15", 'start_time' => '09:00:00', 'end_time' => '17:00:00']);
    WorkReport::factory()->for($contract)->createOne(['target_month' => "{$month}-01", 'status' => WorkReportStatus::Returned]);
}

/**
 * 本文の枠の中の、XPath に当たる要素の文字。文字の間の空白は1つにする（隣り合う要素の文字も、空白で分かれる）
 *
 * @return list<string>
 */
function homeOverviewTexts(string $html, string $path): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query('//main'.$path) ?: [] as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $node->nodeValue));
    }

    return $texts;
}

function homeOverviewHtml(string $route = 'engineer.dashboard'): string
{
    return (string) get(route($route))->assertOk()->getContent();
}

/** 契約の詳細を開いた HTML */
function homeOverviewShow(Contract $contract): string
{
    return (string) get(route('engineer.contracts.show', $contract))->assertOk()->getContent();
}

test('[039 U3-1] 「今日の稼働記録」に案件名と今日の記録と作業開始、その下の「2027年2月の稼働状況」に累計と月末見込みが出て、案件名から、条件の読める契約の詳細へ進める', function () {
    $a = homeOverviewContract(homeOverviewLogin());
    homeOverviewRecordSixDays($a);

    $html = homeOverviewHtml();
    expect(homeOverviewTexts($html, '//section'))->toBe([
        '今日の稼働記録 案件 案件A クライアント 株式会社見本 作業開始〜作業終了 9:00〜17:00 合計 8時間0分 作業開始 '.HOME_OVERVIEW_NOTES,
        '2027年2月の稼働状況 2027年2月の累計 48時間0分 月末見込み 96時間0分 '.HOME_OVERVIEW_EXPLANATION,
    ])->and(homeOverviewTexts($html, '//a[.="案件A"]/@href'))->toBe([route('engineer.contracts.show', $a)]);

    $show = implode(' ', homeOverviewTexts(homeOverviewShow($a), '//dl[1]'));
    foreach (['期間', '2027年3月31日', '単価（月額・税抜）', '700,000', '精算幅', '140', '180', '支払いサイト', '30日'] as $text) {
        expect($show)->toContain($text);
    }
});

test('[039 U3-1] 契約の期間が昨日で終わっていても、今日の作業中の区間がある間は、案件名のリンクが出て、契約の詳細が開く', function () {
    $ended = homeOverviewContract(homeOverviewLogin(), end: '2027-02-11');
    WorkRecord::factory()->for($ended)->inProgress()->createOne(['work_date' => '2027-02-12', 'start_time' => '19:00:00']);

    expect(homeOverviewTexts(homeOverviewHtml(), '//dl//a/@href'))->toBe([route('engineer.contracts.show', $ended)])
        ->and(homeOverviewShow($ended))->toContain('2027年2月11日');
});

test('[039 U3-2] 契約が2件なら、「稼働状況」に契約ごとの案件名と累計と見込みが並び、求め方は1回だけ、作業開始へのリンクは記録の上に1つだけ出る', function () {
    $engineer = homeOverviewLogin();
    homeOverviewRecordSixDays(homeOverviewContract($engineer));
    WorkRecord::factory()->for(homeOverviewContract($engineer, '案件B'))->createOne(['work_date' => '2027-02-12', 'start_time' => '18:00:00', 'end_time' => '19:00:00']);

    $html = homeOverviewHtml();
    expect(homeOverviewTexts($html, '//section[2]'))->toBe([
        '2027年2月の稼働状況 案件A 2027年2月の累計 48時間0分 月末見込み 96時間0分 案件B 2027年2月の累計 1時間0分 月末見込み 2時間0分 '.HOME_OVERVIEW_EXPLANATION,
    ])
        ->and(homeOverviewTexts($html, '//*[self::a or self::button][.="作業開始"]'))->toHaveCount(1)
        ->and(homeOverviewTexts($html, '//section[1]/preceding::a[.="作業開始"][ancestor::main]/@href'))->toBe([route('engineer.work-records.start.create')]);
});

test('[039 U3-3] 2月の報告が提出済みなら、「稼働状況」は合計だけで、見込みも求め方も出ない。作業開始の代わりの理由は「今日の稼働記録」に残る', function () {
    $a = homeOverviewContract(homeOverviewLogin());
    homeOverviewRecordSixDays($a);
    WorkReport::factory()->for($a)->createOne(['target_month' => '2027-02-01', 'status' => WorkReportStatus::Submitted, 'total_minutes' => 2880]);

    expect(homeOverviewTexts(homeOverviewHtml(), '//section'))->toBe([
        '今日の稼働記録 案件 案件A クライアント 株式会社見本 作業開始〜作業終了 9:00〜17:00 合計 8時間0分 '
            .'この契約の2027年2月の稼働報告は提出済みなので、差し戻されるまで、この月の記録は足すことも変えることもできません。 '.HOME_OVERVIEW_NOTES,
        '2027年2月の稼働状況 2027年2月の合計 48時間0分',
    ]);
});

/** 差戻し・今日の記録とボタン・今月の稼働状況の3つだけが出ていて、ほかの文字が1つも無いこと */
function homeOverviewAssertOnlyThree(string $html): void
{
    expect(homeOverviewTexts($html, ''))->toBe([
        'ホーム 差し戻された稼働報告 2026年12月の稼働報告 2026年12月1日〜2026年12月31日 終わった案件（株式会社見本） '
        .'今日の稼働記録 案件 案件A クライアント 株式会社見本 作業開始〜作業終了 9:00〜17:00 合計 8時間0分 作業開始 '.HOME_OVERVIEW_NOTES
        .' 2027年2月の稼働状況 2027年2月の累計 48時間0分 月末見込み 96時間0分 '.HOME_OVERVIEW_EXPLANATION,
    ]);
}

test('[039 U3-4] 未提出の月・作業終了の無い前日の区間・記録の無い日・未登録のスキルシートがあっても、差戻しと今日の記録と今月の稼働状況のほかは何も出ない。1つでも出せば落ちる', function () {
    $engineer = homeOverviewLogin();
    $a = homeOverviewContract($engineer);
    homeOverviewRecordSixDays($a);
    // 1月は記録があり、報告が無い。2月11日は作業終了が無い
    WorkRecord::factory()->for($a)->createOne(['work_date' => '2027-01-15', 'start_time' => '09:00:00', 'end_time' => '17:00:00']);
    WorkRecord::factory()->for($a)->inProgress()->createOne(['work_date' => '2027-02-11', 'start_time' => '09:34:00']);
    homeOverviewReturned(homeOverviewContract($engineer, '終わった案件', '2026-12-01', '2026-12-31'), '2026-12');

    $html = homeOverviewHtml();
    homeOverviewAssertOnlyThree($html);

    foreach (['2027年1月の稼働報告は未提出です', '2027年2月11日 9:34〜', '2027年2月9日の記録がありません', 'スキルシートが未登録です', '700,000円', '140〜180時間', '2027年3月31日'] as $leak) {
        expect(fn () => homeOverviewAssertOnlyThree(str_replace('</main>', "<p>{$leak}</p></main>", $html)))->toThrow(AssertionFailedError::class);
    }
});

test('[039 U3-6] 花子が当事者でない agent_client の契約と、ほかのエンジニアの契約は、ホームに名前もリンクも出ない', function () {
    $engineer = homeOverviewLogin();
    $a = homeOverviewContract($engineer);
    $hidden = [
        homeOverviewContract($engineer, 'クライアントとの案件', party: ContractPartyType::AgentClient),
        homeOverviewContract(Engineer::factory()->createOne(), 'ほかの人の案件'),
    ];
    foreach ($hidden as $contract) {
        WorkRecord::factory()->for($contract)->inProgress()->createOne(['work_date' => '2027-02-12', 'start_time' => '09:00:00']);
    }

    $html = homeOverviewHtml();
    expect(homeOverviewTexts($html, '//a/@href'))->toBe([route('engineer.contracts.show', $a), route('engineer.work-records.index')])
        ->and($html)->not->toContain('クライアントとの案件')
        ->and($html)->not->toContain('ほかの人の案件');
});

test('[039 U3-7] 契約を選ぶ画面には、今月の稼働状況も、案件名のリンクも出ない', function (string $route) {
    $engineer = homeOverviewLogin();
    $a = homeOverviewContract($engineer);
    homeOverviewRecordSixDays($a);
    WorkRecord::factory()->for($a)->inProgress()->createOne(['work_date' => '2027-02-12', 'start_time' => '19:00:00']);
    homeOverviewContract($engineer, '案件B');

    $html = homeOverviewHtml($route);
    expect(homeOverviewTexts($html, '//h2'))->toBe(['今日の稼働記録'])
        ->and(homeOverviewTexts($html, '//a/@href'))->toBe([route('engineer.work-records.index'), route('engineer.dashboard')])
        ->and(homeOverviewTexts($html, '//dd[1]'))->toContain('案件A')
        ->and(homeOverviewTexts($html, '//*[contains(., "2月の累計") or contains(., "月末見込み")]'))->toBe([]);
})->with(['作業開始' => ['engineer.work-records.start.create'], '作業終了' => ['engineer.work-records.end.create']]);

test('[039 U3-8] 稼働中の契約が無い人には、ここでできることと、ほかのタブで見られる物だけが出て、その3つのタブも開ける', function (?string $start, ?string $end, bool $hasEngineer) {
    if ($hasEngineer) {
        $engineer = homeOverviewLogin();
        if ($start !== null && $end !== null) {
            homeOverviewContract($engineer, start: $start, end: $end);
        }
    } else {
        actingAs(User::factory()->engineerRoleOnly()->createOne());
    }

    // 本文の全部を見るので、登録や記録を求める文が足されても落ちる
    expect(homeOverviewTexts(homeOverviewHtml(), ''))->toBe([HOME_OVERVIEW_EMPTY]);
    foreach (['engineer.contracts.index', 'engineer.work-records.index', 'engineer.profile.index'] as $tab) {
        get(route($tab))->assertOk();
    }
})->with([
    '契約がまだ無い' => [null, null, true],
    '2027-03-01 に始まる' => ['2027-03-01', '2027-05-31', true],
    '2027-02-11 に終わった' => ['2026-12-01', '2027-02-11', true],
    'Engineer の無い人' => [null, null, false],
]);

test('[039 U3-9] 終わった契約の1月の報告が差し戻されていれば、契約が無い人のホームにも、いちばん上に出る', function () {
    $ended = homeOverviewContract(homeOverviewLogin(), end: '2027-01-31');
    homeOverviewReturned($ended, '2027-01');

    $html = homeOverviewHtml();
    expect(homeOverviewTexts($html, ''))->toBe([
        'ホーム 差し戻された稼働報告 2027年1月の稼働報告 2027年1月1日〜2027年1月31日 案件A（株式会社見本）'.substr(HOME_OVERVIEW_EMPTY, strlen('ホーム')),
    ])->and(homeOverviewTexts($html, '//a/@href'))->toBe([route('engineer.contracts.work-reports.show', [$ended, '2027-01'])]);
});
