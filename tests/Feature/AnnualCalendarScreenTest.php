<?php

use App\Enums\ContractPartyType;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkRecord;
use App\Services\JapaneseHolidays;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\NarrowSelect;
use Tests\Support\PageHeading;
use Tests\Support\Terminology;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\travelTo;

// 年間カレンダー（ExecPlan 019 U1・U2。work-record-and-report-design.md「6.3」、open-questions.md「2.5」）。
// 「今」は断らなければ2027年2月10日 10時0分（日本時間）。祝日は、断らなければ同梱の一覧（2026年と2027年の行は、年ごとの更新でも残る）

uses(RefreshDatabase::class);

/** 画面に出さない語（ExecPlan 019「Terminology Check」と、015 の催促・警告の語）。AGENTS.md の使わない言葉はテストの中で足す */
const CALENDAR_FORBIDDEN_WORDS = ['所定', '勤務日', 'ノルマ', '不足', '未記録', '遅刻', '早退', '残業', '未入力'];

const CALENDAR_NOT_REFLECTED = '未反映';

beforeEach(fn () => calendarTravel('2027-02-10 10:00:00'));

function calendarTravel(string $time): void
{
    travelTo(CarbonImmutable::parse($time, 'Asia/Tokyo'));
}

/**
 * エンジニア E（契約 A と、同じ案件の agent_client の契約 B がある）を作ってログインする
 */
function calendarLogin(): Engineer
{
    $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly())->createOne();
    $project = Project::factory()->for(Client::factory())->createOne();
    foreach ([ContractPartyType::AgentEngineer, ContractPartyType::AgentClient] as $type) {
        Contract::factory()->for($project)->for($engineer)->createOne([
            'contract_party_type' => $type,
            'start_date' => '2027-01-16',
            'end_date' => '2027-04-30',
        ]);
    }
    actingAs($engineer->user()->sole());

    return $engineer;
}

/**
 * 2027年までを収録したテスト用の一覧に差し替える（同梱の一覧の最後の年に依存しないため）
 */
function calendarUseListUntil2027(): void
{
    app()->instance(JapaneseHolidays::class, new JapaneseHolidays(base_path('tests/Fixtures/holidays/until-2027.csv')));
}

function calendarHtml(?int $year = null): string
{
    return (string) get(route('engineer.work-records.calendar', $year === null ? [] : ['year' => $year]))->assertOk()->getContent();
}

/**
 * 本文の枠の中で、XPath に当たる要素の文字（空白の並びは1つにまとめる）
 *
 * @return list<string>
 */
function calendarTexts(string $html, string $xpath): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query('//main'.$xpath) ?: [] as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $node->nodeValue));
    }

    return $texts;
}

/**
 * $month 月の枠の中の、$xpath に当たる要素の文字
 *
 * @return list<string>
 */
function calendarMonthTexts(string $html, int $month, string $xpath): array
{
    return calendarTexts($html, "//h3[normalize-space()='{$month}月']/..".$xpath);
}

/**
 * $month 月の [営業日数, 標準稼働時間]
 *
 * @return list<string>
 */
function calendarNumbers(string $html, int $month): array
{
    return calendarMonthTexts($html, $month, '//dl//dd');
}

test('[U1] 「稼働」から年間カレンダーを開くと、今年の12か月が順に、営業日数と標準稼働時間とともに出る', function () {
    calendarLogin();

    $index = (string) get(route('engineer.work-records.index'))->assertOk()->getContent();
    expect(calendarTexts($index, "//a[@href='".route('engineer.work-records.calendar')."']"))->toBe(['年間カレンダー']);

    $html = calendarHtml();
    PageHeading::assertOne($html, '年間カレンダー');
    expect(calendarTexts($html, '//h2'))->toBe(['2027年'])
        ->and(calendarTexts($html, '//h3'))->toBe(array_map(fn (int $month): string => "{$month}月", range(1, 12)))
        ->and(calendarMonthTexts($html, 1, '//dl//dt'))->toBe(['営業日数', '標準稼働時間（目安）'])
        ->and(calendarNumbers($html, 1))->toBe(['19日', '152時間'])
        ->and(calendarNumbers($html, 2))->toBe(['18日', '144時間'])
        ->and(calendarNumbers($html, 12))->toBe(['23日', '184時間']);
});

test('[U1] 日は月曜から始まる週に並び、土日は列の見出し、祝日は「祝」と名前で分かる', function () {
    calendarLogin();

    $html = calendarHtml(2027);
    $week = fn (int $row): array => calendarMonthTexts($html, 1, "//tbody/tr[{$row}]/td");

    // 2027年1月1日は金曜
    expect(calendarMonthTexts($html, 1, '//thead//th'))->toBe(['月', '火', '水', '木', '金', '土', '日'])
        ->and($week(1))->toBe(['', '', '', '', '1 祝 元日', '2', '3'])
        ->and($week(3))->toBe(['11 祝 成人の日', '12', '13', '14', '15', '16', '17'])
        ->and($week(5))->toBe(['25', '26', '27', '28', '29', '30', '31'])
        ->and(calendarMonthTexts($html, 1, '//li'))->toBe(['1月1日（金） 元日', '1月11日（月） 成人の日'])
        // 祝日の無い月には、祝日の見出しも出さない
        ->and(calendarMonthTexts($html, 6, '//li'))->toBe([])
        ->and(implode(calendarMonthTexts($html, 6, '')))->not->toContain('祝');
});

test('[U1] 前の年と次の年へ進める', function () {
    calendarLogin();

    $html = calendarHtml();
    foreach (['前の年（2026年）' => 2026, '次の年（2028年）' => 2028] as $label => $year) {
        $url = route('engineer.work-records.calendar', ['year' => $year]);
        expect(calendarTexts($html, "//a[@href='{$url}']"))->toBe([$label])
            ->and(calendarTexts((string) get($url)->assertOk()->getContent(), '//h2'))->toBe(["{$year}年"]);
    }
});

test('[U1] 4桁で表せない年へのリンクは出さない', function (int $year, string $link) {
    calendarLogin();

    expect(calendarTexts(calendarHtml($year), '//a[contains(., "の年（")]'))->toBe([$link]);
})->with([[1000, '次の年（1001年）'], [9999, '前の年（9998年）']]);

test('[U1] 振替休日は祝日・休日として引かれ、日曜の祝日は二重に引かれない', function () {
    calendarLogin();

    $html = calendarHtml(2027);
    expect(calendarNumbers($html, 3))->toBe(['22日', '176時間'])
        ->and(calendarMonthTexts($html, 3, '//li'))->toBe(['3月21日（日） 春分の日', '3月22日（月） 休日'])
        ->and(calendarMonthTexts($html, 3, '//td[contains(., "祝")]'))->toBe(['21 祝 春分の日', '22 祝 休日']);
});

test('[U1] 国民の休日は祝日・休日として引かれる', function () {
    calendarLogin();

    $html = calendarHtml(2026);
    expect(calendarNumbers($html, 9))->toBe(['19日', '152時間'])
        ->and(calendarMonthTexts($html, 9, '//li'))->toBe(['9月21日（月） 敬老の日', '9月22日（火） 休日', '9月23日（水） 秋分の日']);
});

test('[U1] 年を指定せずに開くと、日本時間の今年が出る', function (string $now, string $year) {
    calendarLogin();
    calendarTravel($now);

    expect(calendarTexts(calendarHtml(), '//h2'))->toBe([$year]);
})->with([
    ['2026-12-31 23:59:00', '2026年'],
    ['2027-01-01 00:00:00', '2027年'],
]);

test('[U1] 12月に、次の年の元日を数えない', function () {
    calendarLogin();

    // 2026年12月の月曜から金曜は23日で、祝日は無い
    $html = calendarHtml(2026);
    expect(calendarNumbers($html, 12))->toBe(['23日', '184時間'])
        ->and(calendarMonthTexts($html, 12, '//li'))->toBe([])
        ->and(array_values(array_filter(calendarMonthTexts($html, 12, '//td'))))->toBe(array_map(strval(...), range(1, 31)));
});

test('[U1] うるう年の2月には29日が出る', function (int $year, int $lastDay) {
    calendarLogin();
    calendarUseListUntil2027();

    expect(array_values(array_filter(calendarMonthTexts(calendarHtml($year), 2, '//td'))))->toBe(array_map(strval(...), range(1, $lastDay)));
})->with([[2028, 29], [2027, 28]]);

test('[U1] 一覧に行の無い年は、祝日が未反映で土日だけを除いた数字だと出る', function () {
    calendarLogin();
    calendarUseListUntil2027();

    $html = calendarHtml(2028);
    expect(calendarTexts($html, '//p'))->toContain('ただし、2028年の祝日は未反映です。この年の営業日数と標準稼働時間は、土日だけを除いた数字で、祝日・休日は引いていません。')
        ->and(calendarNumbers($html, 2))->toBe(['21日（祝日は未反映）', '168時間（祝日は未反映）'])
        ->and(calendarTexts($html, '//li'))->toBe([])
        // 収録のある年には出ない
        ->and(calendarHtml(2027))->not->toContain(CALENDAR_NOT_REFLECTED);
});

test('[U1] 同梱の一覧に載っている年には、未反映の文が出ない', function (int $year) {
    calendarLogin();

    expect(calendarHtml($year))->not->toContain(CALENDAR_NOT_REFLECTED);
})->with([2026, 2027]);

test('[U1] 契約の途中の月も、契約の無いエンジニアも、月全体の数字が出る', function (Closure $login) {
    $login();

    $html = calendarHtml(2027);
    expect(calendarNumbers($html, 1))->toBe(['19日', '152時間'])
        ->and(calendarTexts($html, '//p'))->toContain('どちらも、契約の期間によらない月全体の数字です。');
})->with([
    '1月16日に始まる契約がある' => [fn () => calendarLogin()],
    '契約が無い' => [fn () => actingAs(Engineer::factory()->for(User::factory()->engineerRoleOnly())->createOne()->user()->sole())],
    'Engineer が無い' => [fn () => actingAs(User::factory()->engineerRoleOnly()->createOne())],
]);

test('[U1] 数字が目安で稼働を決めるものでないことと、祝日の出典が出て、使わない語は出ない', function (int $year) {
    calendarLogin();
    calendarUseListUntil2027();

    $html = calendarHtml($year);
    expect(calendarTexts($html, '//p'))
        ->toContain('営業日数は、月曜から金曜のうち、祝日・休日（振替休日と国民の休日を含む）を除いた日数です。年末年始や会社の休業日は引いていません。')
        ->toContain('標準稼働時間は、営業日数×8時間で計算した目安です。契約の条件ではなく、稼働する日や時間を決めるものでもありません。')
        ->toContain('祝日の出典: 「国民の祝日について」（内閣府） PDL1.0')
        ->toContain('公開されている祝日の一覧の文字コードと改行を、Tulpa が変えて使っています。')
        ->and(calendarTexts($html, "//a[@href='https://www8.cao.go.jp/chosei/shukujitsu/gaiyou.html']"))->toBe(['「国民の祝日について」（内閣府）']);
    foreach ([...CALENDAR_FORBIDDEN_WORDS, ...Terminology::forbiddenTerms((string) file_get_contents(base_path('AGENTS.md')))] as $word) {
        expect($html)->not->toContain($word);
    }
})->with(['収録のある年' => 2027, '収録外の年' => 2028]);

test('[U1] 年の形でない値は 404', function (string $query) {
    calendarLogin();

    get(route('engineer.work-records.calendar').'?'.$query)->assertNotFound();
})->with(['year=', 'year[]=2027', 'year=abcd', 'year=0000', 'year=0999', 'year=20270', 'year=202', 'year=-2027', 'year=２０２７']);

test('[U1] エンジニアのほかのロールは 403', function (UserRole $role) {
    actingAs(User::factory()->createOne(['role' => $role]));

    get(route('engineer.work-records.calendar'))->assertForbidden();
})->with([UserRole::Owner, UserRole::Agent, UserRole::ClientContact]);

test('[U1] 未ログインは /login へ送る', function () {
    get(route('engineer.work-records.calendar'))->assertRedirect(route('login'));
});

/**
 * $engineer の契約（agent_engineer の契約 A か、agent_client の契約 B）
 */
function calendarContract(Engineer $engineer, ContractPartyType $type = ContractPartyType::AgentEngineer): Contract
{
    return Contract::query()->where('engineer_id', $engineer->id)->where('contract_party_type', $type)->sole();
}

/**
 * 記録を直接作る
 *
 * @param  array<string, mixed>  $attributes
 */
function calendarRecord(Contract $contract, string $date, array $attributes = []): void
{
    WorkRecord::factory()->for($contract)->createOne(['work_date' => $date, ...$attributes]);
}

/**
 * 印の付いたマスの文字（例: ['1月' => ['20 記録']]。印の無い月は含めない）
 *
 * @return array<string, list<string>>
 */
function calendarMarks(string $html): array
{
    $marks = [];
    foreach (range(1, 12) as $month) {
        $marks["{$month}月"] = calendarMonthTexts($html, $month, '//td[contains(., "記録")]');
    }

    return array_filter($marks);
}

test('[U2] 記録のある日に印が1つ付き、記録の無い日には何も書かれない。月の見出しから「稼働」のその月へ進める', function () {
    $contract = calendarContract(calendarLogin());
    calendarRecord($contract, '2027-01-20');
    calendarRecord($contract, '2027-01-20', ['start_time' => '13:00:00', 'end_time' => '18:00:00']);

    $html = calendarHtml(2027);
    expect(calendarMarks($html))->toBe(['1月' => ['20 記録']])
        ->and(calendarMonthTexts($html, 1, '//tbody/tr[4]/td'))->toBe(['18', '19', '20 記録', '21', '22', '23', '24'])
        ->and(calendarTexts($html, '//p'))->toContain('表の「記録」は、稼働記録のある日です。月の見出しを押すと、その月の稼働記録へ進めます。')
        // 記録した時間（3時間と5時間）も、標準稼働時間との差も出ない
        ->and(calendarNumbers($html, 1))->toBe(['19日', '152時間'])
        ->and(calendarMonthTexts($html, 1, '//dl//dt'))->toBe(['営業日数', '標準稼働時間（目安）'])
        ->and(implode(' ', calendarMonthTexts($html, 1, '')))->not->toMatch('/(?<!\d)(3|5|8|144)時間|差|残り|達成/u');

    foreach (range(1, 12) as $month) {
        expect(calendarTexts($html, "//h3/a[normalize-space()='{$month}月']/@href"))
            ->toBe([route('engineer.work-records.index', ['month' => sprintf('2027-%02d', $month)])]);
    }
    $january = (string) get(calendarTexts($html, '//h3/a/@href')[0])->assertOk()->getContent();
    expect(calendarTexts($january, '//h2'))->toBe(['2027年1月の稼働記録']);
});

test('[U2] 年の境目の記録は、それぞれの年のカレンダーにだけ印が付く', function () {
    $contract = calendarContract(calendarLogin());
    calendarRecord($contract, '2026-12-31');
    calendarRecord($contract, '2027-01-01');

    expect(calendarMarks(calendarHtml(2026)))->toBe(['12月' => ['31 記録']])
        ->and(calendarMarks(calendarHtml(2027)))->toBe(['1月' => ['1 祝 元日 記録']])
        ->and(calendarMarks(calendarHtml(2025)))->toBe([])
        ->and(calendarMarks(calendarHtml(2028)))->toBe([]);
});

test('[U2] 土曜・祝日・終わった契約・契約の期間外・作業終了の無い記録にも印が付き、数字は変わらない', function () {
    $engineer = calendarLogin();
    $before = calendarHtml(2027);
    $contract = calendarContract($engineer);
    calendarRecord($contract, '2027-01-23');
    calendarRecord($contract, '2027-02-11');
    // 途中終了で契約の期間外になった日
    $contract->forceFill(['end_date' => '2027-03-10'])->save();
    calendarRecord($contract, '2027-03-15');
    calendarRecord($contract, '2027-02-09', ['end_time' => null]);
    $ended = Contract::factory()->for($engineer)->createOne([
        'contract_party_type' => ContractPartyType::AgentEngineer,
        'start_date' => '2027-01-01',
        'end_date' => '2027-01-10',
    ]);
    calendarRecord($ended, '2027-01-05');

    $html = calendarHtml(2027);
    expect(calendarMarks($html))->toBe(['1月' => ['5 記録', '23 記録'], '2月' => ['9 記録', '11 祝 建国記念の日 記録'], '3月' => ['15 記録']])
        ->and(calendarTexts($html, '//dl//dd'))->toBe(calendarTexts($before, '//dl//dd'));
});

test('[U2] 0分の区間しか無い日には印が付かず、ほかの区間もある日には付く', function () {
    $contract = calendarContract(calendarLogin());
    $zero = ['start_time' => '09:00:00', 'end_time' => '09:00:00'];
    calendarRecord($contract, '2027-01-20', $zero);
    calendarRecord($contract, '2027-01-21', $zero);
    calendarRecord($contract, '2027-01-21', ['start_time' => '10:00:00', 'end_time' => '10:01:00']);
    calendarRecord($contract, '2027-01-22', $zero);
    calendarRecord($contract, '2027-01-22', ['start_time' => '10:00:00', 'end_time' => null]);

    expect(calendarMarks(calendarHtml(2027)))->toBe(['1月' => ['21 記録', '22 記録']]);
});

test('[U2] ほかのエンジニアの記録と agent_client の契約の記録は、印にも HTML にも出ない', function () {
    $other = calendarLogin();
    $engineer = calendarLogin();
    // 本文の枠の HTML（属性を含む）をそのまま比べる
    $html = fn (): string => preg_match('#<main.*</main>#s', calendarHtml(2027), $main) === 1 ? $main[0] : throw new RuntimeException('main が無い');
    $before = $html();
    calendarRecord(calendarContract($other), '2027-01-20');
    calendarRecord(calendarContract($engineer, ContractPartyType::AgentClient), '2027-01-21');

    expect(calendarMarks($before))->toBe([])
        ->and($html())->toBe($before);
});

test('[U2] Engineer の無いエンジニアのロールのユーザーには、印の無いカレンダーが出る', function () {
    calendarRecord(calendarContract(calendarLogin()), '2027-01-20');
    actingAs(User::factory()->engineerRoleOnly()->createOne());

    $html = calendarHtml(2027);
    expect(calendarTexts($html, '//h3'))->toHaveCount(12)
        ->and(calendarMarks($html))->toBe([]);
});

test('[U2] 契約と記録が増えても問い合わせの数が変わらず、全列で読まない', function () {
    $engineer = calendarLogin();
    $counts = [];
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    foreach ([1, 3] as $contracts) {
        for ($i = 0; $i < $contracts; $i++) {
            $contract = Contract::factory()->for($engineer)->createOne(['contract_party_type' => ContractPartyType::AgentEngineer]);
            foreach (['2027-01-20', '2027-02-10', '2027-03-10'] as $date) {
                calendarRecord($contract, $date);
            }
        }
        // 前の要求で読んだ関連を持ち越さないよう、ユーザーを読み直す
        actingAs($engineer->user()->sole());
        $count = 0;
        $html = NarrowSelect::assertNarrow(fn (): string => calendarHtml(2027), ['work_records', 'contracts']);
        $counts[] = $count;
        expect(calendarMarks($html))->toBe(['1月' => ['20 記録'], '2月' => ['10 記録'], '3月' => ['10 記録']]);
    }
    expect($counts[1])->toBe($counts[0]);
});
