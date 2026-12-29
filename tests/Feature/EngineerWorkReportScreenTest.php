<?php

use App\Actions\SubmitWorkReport;
use App\Actions\WorkRecordRules;
use App\Enums\ContractPartyType;
use App\Enums\UserRole;
use App\Enums\WorkReportStatus;
use App\Exceptions\WorkRecordRuleViolationException;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use App\Policies\WorkReportPolicy;
use App\View\Notice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\Support\NarrowSelect;
use Tests\Support\PageHeading;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\followingRedirects;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;
use function Pest\Laravel\travelTo;

// 月次稼働報告の画面と提出（ExecPlan 016 U1。work-record-and-report-design.md「5.2」〜「5.4」「6.1」、open-questions.md「2.2」「7.17」）。
// テストの名前の先頭の [U1-n] は、ExecPlan の受け入れ条件の [U1] の n 行目。[U1-9] の適用と取り消しは MigrationRollbackTest、
// 状態の列の制約は EnumCheckGateTest と EnumCheckConstraintTest も見る。
// 「今」は断らなければ2027年2月10日（水）10時0分（日本時間）。契約 A と B は、本人の別の案件の agent_engineer で1月1日〜4月30日

uses(RefreshDatabase::class);

/** 出してはいけない催促・警告の語（015 の [U1] と同じ） */
const WORK_REPORT_FORBIDDEN_WORDS = ['遅刻', '早退', '残業', '未記録', '未入力', '押し忘れ'];

beforeEach(fn () => workReportTravel('2027-02-10 10:00:00'));

function workReportTravel(string $time): void
{
    travelTo(CarbonImmutable::parse($time, 'Asia/Tokyo'));
}

function workReportLogin(): Engineer
{
    $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly())->createOne();
    actingAs($engineer->user()->sole());

    return $engineer;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function workReportContract(Engineer $engineer, string $title = '案件A', array $attributes = []): Contract
{
    return Contract::factory()
        ->for(Project::factory()->for(Client::factory()->state(['name' => $title.'の会社']))->state(['title' => $title]))
        ->for($engineer)
        ->createOne([
            'contract_party_type' => ContractPartyType::AgentEngineer,
            'start_date' => '2027-01-01',
            'end_date' => '2027-04-30',
            ...$attributes,
        ]);
}

function workReportRecord(Contract $contract, string $date, string $start = '09:00:00', ?string $end = '12:00:00'): WorkRecord
{
    return WorkRecord::factory()->for($contract)->createOne(['work_date' => $date, 'start_time' => $start, 'end_time' => $end]);
}

/**
 * 報告の画面の URL（提出の送り先も同じ）
 */
function workReportUrl(Contract|int $contract, string $month): string
{
    return route('engineer.contracts.work-reports.show', [$contract, $month]);
}

function workReportHtml(string $url): string
{
    return (string) get($url)->assertOk()->getContent();
}

/**
 * 本文の枠の中で、XPath に当たる要素の文字（空白の並びは1つにまとめる）
 *
 * @return list<string>
 */
function workReportTexts(string $html, string $xpath): array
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
 * 項目の値（報告の画面の「状態」「月の合計」「提出日時」など）。項目が無ければ null
 */
function workReportItem(string $html, string $term): ?string
{
    return workReportTexts($html, "//dt[.=\"{$term}\"]/following-sibling::dd[1]")[0] ?? null;
}

/**
 * 週ごとの合計の行
 *
 * @return list<string>
 */
function workReportWeeks(string $html): array
{
    return workReportTexts($html, '//p[contains(., "の週の合計")]');
}

/**
 * 画面に出ている、画面を開いた時点の記録（提出のフォームが無ければ空文字）
 */
function workReportOpenedKey(string $html): string
{
    return workReportTexts($html, '//form//input[@name="opened_records"]/@value')[0] ?? '';
}

/**
 * 提出のボタン
 *
 * @return list<string>
 */
function workReportButtons(string $html): array
{
    return workReportTexts($html, '//form//button');
}

/**
 * 提出を送り、移り先の HTML を返す
 */
function workReportSubmit(Contract $contract, string $month, string $openedKey): string
{
    return (string) followingRedirects()->post(workReportUrl($contract, $month), ['opened_records' => $openedKey])->assertOk()->getContent();
}

/**
 * 画面を開いて、そのまま提出し、移り先の HTML を返す
 */
function workReportOpenAndSubmit(Contract $contract, string $month): string
{
    return workReportSubmit($contract, $month, workReportOpenedKey(workReportHtml(workReportUrl($contract, $month))));
}

/**
 * @return list<string>
 */
function workReportErrors(string $html): array
{
    return workReportTexts($html, '//*[@role="alert"]');
}

/**
 * DB に保存された報告（契約・対象月・状態・合計・提出日時。id の順）
 *
 * @return list<list<int|string>>
 */
function workReportRows(): array
{
    return array_values(DB::table('work_reports')->orderBy('id')->get(['contract_id', 'target_month', 'status', 'total_minutes', 'submitted_at'])
        ->map(function (object $row): array {
            /** @var object{contract_id: int, target_month: string, status: string, total_minutes: int, submitted_at: string} $row */
            return [$row->contract_id, $row->target_month, $row->status, $row->total_minutes, $row->submitted_at];
        })
        ->all());
}

test('[U1-1] 契約の詳細から1月の報告を開くと下書きと合計が出て、提出すると提出済みになり、合計の分と提出日時が残る。詳細の一覧にも出る', function () {
    $a = workReportContract(workReportLogin(), '案件 <b>A</b>');
    workReportRecord($a, '2027-01-29', '09:00:00', '18:00:00');
    workReportRecord($a, '2027-01-31', '10:00:00', '12:00:00');
    workReportRecord($a, '2027-02-01');

    $detail = workReportHtml(route('engineer.contracts.show', $a));
    expect(workReportTexts($detail, '//table//tbody//td'))->toBe(['2027年2月', '下書き', '3時間0分', '2027年1月', '下書き', '11時間0分'])
        ->and(workReportTexts($detail, '//table//a/@href'))->toBe([workReportUrl($a, '2027-02'), workReportUrl($a, '2027-01')]);

    $html = workReportHtml(workReportUrl($a, '2027-01'));
    PageHeading::assertOne($html, '2027年1月の稼働報告');
    expect($html)->not->toContain('<b>')
        ->and(workReportItem($html, '案件'))->toBe('案件 <b>A</b>')
        ->and(workReportItem($html, 'クライアント'))->toBe('案件 <b>A</b>の会社')
        ->and(workReportItem($html, '状態'))->toBe('下書き')
        ->and(workReportItem($html, '月の合計'))->toBe('11時間0分')
        ->and(workReportItem($html, '提出日時'))->toBeNull()
        ->and(workReportItem($html, '1月29日（金）'))->toBe('9:00〜18:00 合計 9時間0分')
        ->and(workReportItem($html, '1月31日（日）'))->toBe('10:00〜12:00 合計 2時間0分')
        ->and(workReportWeeks($html))->toBe(['1月25日〜1月31日の週の合計 11時間0分'])
        ->and(workReportButtons($html))->toBe(['提出する'])
        ->and(implode(' ', workReportTexts($html, '//form')))->toContain('提出すると、差し戻されるまで、この契約の2027年1月の記録を足すことも変えることもできません。');

    $submitted = workReportSubmit($a, '2027-01', workReportOpenedKey($html));
    expect(workReportTexts($submitted, '//*[@role="'.Notice::ROLE.'"]'))->toBe(['2027年1月の稼働報告を提出しました'])
        ->and(workReportErrors($submitted))->toBe([])
        ->and(workReportItem($submitted, '状態'))->toBe('提出済み')
        ->and(workReportItem($submitted, '月の合計'))->toBe('11時間0分')
        ->and(workReportItem($submitted, '提出日時'))->toBe('2027年2月10日（水） 10:00')
        ->and(workReportButtons($submitted))->toBe([])
        ->and(workReportRows())->toBe([[$a->id, '2027-01-01', 'submitted', 660, '2027-02-10 10:00:00']])
        ->and(DB::table('work_report_events')->get(['type', 'acted_by_user_id', 'total_minutes', 'comment', 'occurred_at'])->map(fn (object $row): array => array_values((array) $row))->all())
        ->toBe([['submitted', $a->engineer()->sole()->user_id, 660, null, '2027-02-10 10:00:00']])
        ->and(workReportTexts(workReportHtml(route('engineer.contracts.show', $a)), '//table//tbody//td'))
        ->toBe(['2027年2月', '下書き', '3時間0分', '2027年1月', '提出済み', '11時間0分']);
});

test('[U1-1] 「稼働」の月の画面から、契約ごとの報告へ進め、契約ごとに週の合計が出る', function () {
    $engineer = workReportLogin();
    $a = workReportContract($engineer);
    $b = workReportContract($engineer, '案件B');
    // 日曜と月曜で週が分かれる
    workReportRecord($a, '2027-01-24');
    workReportRecord($a, '2027-01-25', '09:00:00', '10:00:00');
    workReportRecord($a, '2027-01-31', '10:00:00', '10:30:00');
    workReportRecord($b, '2027-01-01', '09:00:00', '10:10:00');

    $html = workReportHtml(route('engineer.work-records.index', ['month' => '2027-01']));
    expect(workReportTexts($html, '//a[.="2027年1月の稼働報告"]/@href'))->toBe([workReportUrl($a, '2027-01'), workReportUrl($b, '2027-01')])
        ->and(workReportWeeks($html))->toBe([
            '1月18日〜1月24日の週の合計 3時間0分',
            '1月25日〜1月31日の週の合計 1時間30分',
            '1月1日〜1月3日の週の合計 1時間10分',
        ]);
});

test('[U1-1] 詳細の一覧は、記録の無くなった月の報告も出し、固まった月は提出で残した合計を、差し戻された月は今の記録の和を出す', function (WorkReportStatus $status, string $label, string $total, array $buttons) {
    $a = workReportContract(workReportLogin());
    workReportRecord($a, '2027-01-15');
    WorkReport::factory()->for($a)->createOne(['status' => $status, 'total_minutes' => 61]);
    WorkReport::factory()->for($a)->createOne(['target_month' => '2026-12-01', 'total_minutes' => 125]);

    expect(workReportTexts(workReportHtml(route('engineer.contracts.show', $a)), '//table//tbody//td'))
        ->toBe(['2027年1月', $label, $total, '2026年12月', '提出済み', '2時間5分']);
    $html = workReportHtml(workReportUrl($a, '2027-01'));
    expect(workReportItem($html, '状態'))->toBe($label)
        ->and(workReportItem($html, '月の合計'))->toBe($total)
        ->and(workReportButtons($html))->toBe($buttons);
})->with([
    '提出済み' => [WorkReportStatus::Submitted, '提出済み', '1時間1分', []],
    '確認済み' => [WorkReportStatus::Confirmed, '確認済み', '1時間1分', []],
    '差戻し' => [WorkReportStatus::Returned, '差戻し', '3時間0分', ['提出する']],
]);

test('[U1-2] 月をまたぐ週は、報告の画面でも「稼働」でも、その月の日だけを足す', function () {
    workReportTravel('2027-04-02 10:00:00');
    $a = workReportContract(workReportLogin());
    workReportRecord($a, '2027-03-31', '09:00:00', '12:00:00');
    workReportRecord($a, '2027-04-01', '09:00:00', '14:00:00');

    foreach (['2027-03' => '3月29日〜3月31日の週の合計 3時間0分', '2027-04' => '4月1日〜4月4日の週の合計 5時間0分'] as $month => $week) {
        expect(workReportWeeks(workReportHtml(workReportUrl($a, $month))))->toBe([$week])
            ->and(workReportWeeks(workReportHtml(route('engineer.work-records.index', ['month' => $month]))))->toBe([$week]);
    }
});

test('[U1-3] 作業終了の無い記録が残る月は提出が拒否され、どの記録かが閉じる画面へのリンクと一緒に出る。作業終了を入れると提出できる', function () {
    $a = workReportContract(workReportLogin());
    workReportRecord($a, '2027-01-28');
    $open = workReportRecord($a, '2027-01-29', '13:00:00', null);

    $html = workReportHtml(workReportUrl($a, '2027-01'));
    $reason = '//p[not(@role) and .="'.SubmitWorkReport::NOT_ENDED.'"]/following-sibling::p';
    expect(workReportButtons($html))->toBe([])
        ->and(workReportItem($html, '月の合計'))->toBe('3時間0分（作業終了の無い区間は含みません）')
        ->and(workReportTexts($html, $reason))->toBe(['1月29日（金） 13:00〜（作業終了なし） 作業終了を入れる'])
        ->and(workReportTexts($html, $reason.'/a/@href'))->toBe([route('engineer.work-records.close.edit', $open)]);

    // ボタンが無くても、今の記録に合う値を直に送られたら操作が拒否する
    $rejected = workReportSubmit($a, '2027-01', SubmitWorkReport::openedKey(SubmitWorkReport::records($a->id, CarbonImmutable::parse('2027-01-01'))));
    expect(workReportErrors($rejected))->toBe([SubmitWorkReport::NOT_ENDED])
        ->and(workReportTexts($rejected, $reason))->toHaveCount(1)
        ->and(workReportRows())->toBe([]);

    put(route('engineer.work-records.close.update', $open), ['end_time' => '14:30'])->assertSessionHas(Notice::SESSION_KEY);
    expect(workReportItem(workReportOpenAndSubmit($a, '2027-01'), '状態'))->toBe('提出済み')
        ->and(workReportRows())->toBe([[$a->id, '2027-01-01', 'submitted', 270, '2027-02-10 10:00:00']]);
});

test('[U1-3] 記録の無い月は、過去の月も未来の月も、空の画面に理由が出て提出できない', function (string $month) {
    $a = workReportContract(workReportLogin());
    workReportRecord($a, '2027-02-01');

    $html = workReportHtml(workReportUrl($a, $month));
    expect(workReportItem($html, '状態'))->toBe('下書き')
        ->and(workReportItem($html, '月の合計'))->toBe('0時間0分')
        ->and(workReportButtons($html))->toBe([])
        ->and($html)->toContain(SubmitWorkReport::NO_RECORDS)
        ->and($html)->toContain('この月の稼働記録はありません。')
        ->and(workReportErrors(workReportSubmit($a, $month, SubmitWorkReport::openedKey(SubmitWorkReport::records($a->id, CarbonImmutable::parse($month.'-01'))))))->toBe([SubmitWorkReport::NO_RECORDS])
        ->and(workReportRows())->toBe([]);
})->with(['2027-01', '2027-03', '2030-01']);

test('[U1-4] 月の途中でもその月の報告を提出でき、同じ月のほかの契約の報告は下書きのまま', function () {
    $engineer = workReportLogin();
    $a = workReportContract($engineer);
    $b = workReportContract($engineer, '案件B');
    workReportRecord($a, '2027-02-01');
    workReportRecord($a, '2027-01-31');
    workReportRecord($b, '2027-02-01', '09:00:00', '10:00:00');

    workReportOpenAndSubmit($a, '2027-02');

    expect(workReportRows())->toBe([[$a->id, '2027-02-01', 'submitted', 180, '2027-02-10 10:00:00']])
        ->and(workReportItem(workReportHtml(workReportUrl($b, '2027-02')), '状態'))->toBe('下書き')
        ->and(workReportButtons(workReportHtml(workReportUrl($b, '2027-02'))))->toBe(['提出する'])
        ->and(workReportTexts(workReportHtml(route('engineer.contracts.show', $b)), '//table//tbody//td'))->toBe(['2027年2月', '下書き', '1時間0分'])
        ->and(workReportItem(workReportHtml(workReportUrl($a, '2027-01')), '状態'))->toBe('下書き');
});

test('[U1-4] 途中終了などで契約の期間外になった記録があっても提出でき、合計に入る', function () {
    $a = workReportContract(workReportLogin());
    workReportRecord($a, '2027-01-15');
    workReportRecord($a, '2027-01-29');
    $a->forceFill(['end_date' => '2027-01-15'])->save();

    expect(workReportErrors(workReportOpenAndSubmit($a, '2027-01')))->toBe([])
        ->and(workReportRows())->toBe([[$a->id, '2027-01-01', 'submitted', 360, '2027-02-10 10:00:00']]);
});

test('[U1-5] 報告の画面を開いた後に、別の画面で記録を足す・直す・直して元へ戻す・ほかの月へ移すと、古い画面からの提出は拒否される。開き直せば提出できる', function (string $change) {
    $a = workReportContract(workReportLogin());
    $record = workReportRecord($a, '2027-01-28');
    workReportRecord($a, '2027-01-29');
    $openedKey = workReportOpenedKey(workReportHtml(workReportUrl($a, '2027-01')));
    $correct = function (array $changes) use ($a, $record): void {
        $form = workReportHtml(route('engineer.work-records.edit', $record));
        put(route('engineer.work-records.update', $record), [
            'opened_values' => workReportTexts($form, '//input[@name="opened_values"]/@value')[0] ?? '',
            'contract_id' => (string) $a->id, 'work_date' => '2027-01-28', 'start_time' => '09:00', 'end_time' => '12:00', 'reason' => '入力の誤り',
            ...$changes,
        ])->assertSessionHas(Notice::SESSION_KEY);
    };

    $changes = [
        '足す' => fn () => post(route('engineer.work-records.store'), ['contract_id' => (string) $a->id, 'work_date' => '2027-01-30', 'start_time' => '09:00', 'end_time' => '10:00'])->assertSessionHas(Notice::SESSION_KEY),
        // 合計が同じでも、中身が違えば拒否する
        '直す' => fn () => $correct(['start_time' => '10:00', 'end_time' => '13:00']),
        '直して元へ戻す' => function () use ($correct): void {
            $correct(['end_time' => '11:00']);
            $correct([]);
        },
        'ほかの月へ移す' => fn () => $correct(['work_date' => '2027-02-01']),
    ];
    $changes[$change]();
    $html = workReportSubmit($a, '2027-01', $openedKey);

    expect(workReportErrors($html))->toBe([SubmitWorkReport::STALE])
        ->and(workReportItem($html, '状態'))->toBe('下書き')
        ->and(workReportRows())->toBe([]);

    // 移り先は今の内容の画面なので、そのまま提出できる
    expect(workReportErrors(workReportSubmit($a, '2027-01', workReportOpenedKey($html))))->toBe([])
        ->and(workReportRows())->toHaveCount(1);
})->with(['足す', '直す', '直して元へ戻す', 'ほかの月へ移す']);

test('[U1-5] 画面を開いた時点の記録が無い・配列・空なら、例外で落ちずに拒否される', function (array $input) {
    $a = workReportContract(workReportLogin());
    workReportRecord($a, '2027-01-28');

    $html = (string) followingRedirects()->post(workReportUrl($a, '2027-01'), $input)->assertOk()->getContent();
    expect(workReportErrors($html))->toBe([SubmitWorkReport::STALE])
        ->and(workReportRows())->toBe([]);
})->with(['無い' => [[]], '配列' => [['opened_records' => ['x']]], '空' => [['opened_records' => '']]]);

test('[U1-5] 2回続けて提出しても報告は1件で、2回目は拒否され、合計と提出日時は変わらない。その間に記録が変わっていても同じ', function (bool $recordChanged) {
    $a = workReportContract(workReportLogin());
    workReportRecord($a, '2027-01-28');
    $openedKey = workReportOpenedKey(workReportHtml(workReportUrl($a, '2027-01')));

    workReportSubmit($a, '2027-01', $openedKey);
    workReportTravel('2027-02-10 10:05:00');
    if ($recordChanged) {
        workReportRecord($a, '2027-01-29');
    }
    $html = workReportSubmit($a, '2027-01', $openedKey);

    expect(workReportErrors($html))->toBe([SubmitWorkReport::ALREADY_SUBMITTED])
        ->and(workReportItem($html, '状態'))->toBe('提出済み')
        ->and(workReportRows())->toBe([[$a->id, '2027-01-01', 'submitted', 180, '2027-02-10 10:00:00']]);
})->with(['そのまま' => [false], '記録が変わった' => [true]]);

test('[U1-5] 確認済みの報告がある月への提出も拒否され、報告は変わらない（差戻しの月の再提出は EngineerResubmitWorkReportTest）', function () {
    $a = workReportContract(workReportLogin());
    workReportRecord($a, '2027-01-28');
    $openedKey = workReportOpenedKey(workReportHtml(workReportUrl($a, '2027-01')));
    WorkReport::factory()->for($a)->createOne(['status' => WorkReportStatus::Confirmed]);
    $before = workReportRows();

    expect(workReportErrors(workReportSubmit($a, '2027-01', $openedKey)))->toBe([SubmitWorkReport::ALREADY_SUBMITTED])
        ->and(workReportRows())->toBe($before);
});

test('[U1-6] 他人の契約・本人の agent_client の契約・無い契約の報告は、見るのも提出するのも 404 で、報告は増えない', function (bool $hasEngineer) {
    $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly())->createOne();
    $agentClient = workReportContract($engineer, '当事者でない案件', ['contract_party_type' => ContractPartyType::AgentClient]);
    $others = workReportContract(Engineer::factory()->createOne(), 'ほかの人の案件');
    actingAs($hasEngineer ? $engineer->user()->sole() : User::factory()->engineerRoleOnly()->createOne());

    foreach ([$agentClient, $others] as $contract) {
        workReportRecord($contract, '2027-01-28');
        $openedKey = SubmitWorkReport::openedKey(SubmitWorkReport::records($contract->id, CarbonImmutable::parse('2027-01-01')));
        get(workReportUrl($contract, '2027-01'))->assertNotFound();
        post(workReportUrl($contract, '2027-01'), ['opened_records' => $openedKey])->assertNotFound();
    }
    get(workReportUrl($others->id + 1000, '2027-01'))->assertNotFound();
    post(workReportUrl($others->id + 1000, '2027-01'))->assertNotFound();
    get("/engineer/contracts/{$agentClient->id}x/work-reports/2027-01")->assertNotFound();
    expect(workReportRows())->toBe([]);
})->with(['エンジニア' => [true], 'Engineer の無いユーザー' => [false]]);

test('[U1-6] 本人の client_engineer_direct の契約の報告は提出できる', function () {
    $direct = workReportContract(workReportLogin(), '案件C', ['contract_party_type' => ContractPartyType::ClientEngineerDirect]);
    workReportRecord($direct, '2027-01-28');

    expect(workReportErrors(workReportOpenAndSubmit($direct, '2027-01')))->toBe([])
        ->and(workReportRows())->toHaveCount(1);
});

test('[U1-6] 月が年月の形でなければ、見るのも提出するのも 404', function (string $month) {
    $a = workReportContract(workReportLogin());
    workReportRecord($a, '2027-01-28');
    $url = "/engineer/contracts/{$a->id}/work-reports/{$month}";

    get($url)->assertNotFound();
    post($url)->assertNotFound();
    expect(workReportRows())->toBe([]);
})->with(['2027', '2027-13', '2027-00', '2027-1', '2027-01-01', '0000-01', 'abc', '2027-01%0A']);

test('[U1-6] 報告の画面と提出は、エンジニアのほかのロールには 403、未ログインならログイン画面へ送られ、報告は増えない。Policy は、見ることだけをエージェントとオーナーに許し、提出はほかのロールに許さない', function () {
    $contract = workReportContract(Engineer::factory()->createOne());
    workReportRecord($contract, '2027-01-28');
    $input = ['opened_records' => SubmitWorkReport::openedKey(SubmitWorkReport::records($contract->id, CarbonImmutable::parse('2027-01-01')))];

    get(workReportUrl($contract, '2027-01'))->assertRedirect('/login');
    post(workReportUrl($contract, '2027-01'), $input)->assertRedirect('/login');

    foreach ([UserRole::Owner, UserRole::Agent, UserRole::ClientContact] as $role) {
        $user = User::factory()->createOne(['role' => $role]);
        actingAs($user);
        foreach ([workReportUrl($contract, '2027-01'), workReportUrl($contract->id + 1000, '2027-01')] as $url) {
            get($url)->assertForbidden();
            post($url, $input)->assertForbidden();
        }
        // 見ることは、エージェントとオーナーにも許す（ExecPlan 017 U3）。開けるのはエージェント用の画面だけ
        expect((new WorkReportPolicy)->view($user, $contract)->allowed())->toBe($role !== UserRole::ClientContact)
            ->and((new WorkReportPolicy)->submit($user, $contract)->status())->toBe(404);
    }
    expect(workReportRows())->toBe([]);
});

test('[U1-6] 契約のエンジニアは、渡された値でなく、ロックの中で読み直した値で決める', function () {
    $engineer = workReportLogin();
    $a = workReportContract($engineer);
    workReportRecord($a, '2027-01-28');
    $month = CarbonImmutable::parse('2027-01-01');
    $openedKey = SubmitWorkReport::openedKey(SubmitWorkReport::records($a->id, $month));
    $a->forceFill(['engineer_id' => Engineer::factory()->createOne()->id])->save();

    expect(fn () => app(SubmitWorkReport::class)->handle($engineer, $a->id, $month, $openedKey, CarbonImmutable::now()))
        ->toThrow(WorkRecordRuleViolationException::class, WorkRecordRules::NOT_OWN)
        ->and(workReportRows())->toBe([]);
});

test('[U1-7] 提出は、自分のトランザクションだけを始め、エンジニアの行のロック、契約・記録・報告の読み直し、報告と履歴（ExecPlan 017 U1）の保存の順に行う', function () {
    $engineer = workReportLogin();
    $a = workReportContract($engineer);
    workReportRecord($a, '2027-01-28');
    $openedKey = workReportOpenedKey(workReportHtml(workReportUrl($a, '2027-01')));
    $begun = 0;
    $queries = [];
    Event::listen(TransactionBeginning::class, function () use (&$begun, &$queries): void {
        $begun++;
        // 見るのは、操作のトランザクションの中の問い合わせだけ（本人の契約かの判定は、その前に読む）
        $queries = [];
    });
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = [$query->sql, $query->bindings];
    });

    post(workReportUrl($a, '2027-01'), ['opened_records' => $openedKey])->assertSessionHas(Notice::SESSION_KEY);

    $sql = array_column($queries, 0);
    expect($begun)->toBe(1)
        ->and($sql)->toHaveCount(6)
        ->and($sql[0] ?? '')->toContain('from `engineers`')->toContain('for update')
        ->and($queries[0][1] ?? null)->toBe([$engineer->id])
        ->and($sql[1] ?? '')->toStartWith('select')->toContain('from `contracts`')
        ->and($sql[2] ?? '')->toStartWith('select')->toContain('from `work_records`')
        ->and($sql[3] ?? '')->toStartWith('select')->toContain('from `work_reports`')
        ->and($sql[4] ?? '')->toStartWith('insert into `work_reports`')
        ->and($sql[5] ?? '')->toStartWith('insert into `work_report_events`')
        ->and(array_filter($sql, fn (string $query): bool => str_contains($query, 'for update')))->toHaveCount(1);
});

test('[U1-7] 同じ契約と対象月の報告は、DB でも1件に限られる。ほかの月とほかの契約の報告は置ける', function () {
    $report = WorkReport::factory()->createOne();
    WorkReport::factory()->createOne(['contract_id' => $report->contract_id, 'target_month' => '2027-02-01']);
    WorkReport::factory()->createOne();

    expect(fn () => WorkReport::factory()->createOne(['contract_id' => $report->contract_id]))->toThrow(UniqueConstraintViolationException::class)
        ->and(workReportRows())->toHaveCount(3);
});

test('[U1-8] 報告の画面と契約の詳細は、記録と月が増えても問い合わせの数が変わらず、全列で読まない', function (string $route) {
    $engineer = workReportLogin();
    $a = workReportContract($engineer);
    $counts = [];
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    foreach ([['2027-02-01'], ['2027-02-02', '2027-02-03', '2027-03-01', '2027-04-01']] as $dates) {
        foreach ($dates as $date) {
            workReportRecord($a, $date);
            workReportRecord($a, $date, '13:00:00', null);
        }
        WorkReport::factory()->for($a)->createOne(['target_month' => $dates[0] === '2027-02-01' ? '2026-12-01' : '2026-11-01']);
        // 前の要求で読んだ関連を持ち越さないよう、ユーザーを読み直す
        actingAs($engineer->user()->sole());
        $count = 0;
        NarrowSelect::assertNarrow(
            fn () => get($route === '報告' ? workReportUrl($a, '2027-02') : route('engineer.contracts.show', $a))->assertOk(),
            ['contracts', 'projects', 'clients', 'work_records', 'work_reports'],
        );
        $counts[] = $count;
    }
    expect($counts[1])->toBe($counts[0]);
})->with(['報告', '契約の詳細']);

test('[U1-8] 報告の画面は、下書き・提出できない月・提出済み・差戻しのどれでも、契約の条件と催促・警告の語を出さない', function (?WorkReportStatus $status, bool $ended) {
    $a = workReportContract(workReportLogin(), '案件A', ['rate' => 7654321, 'settlement_min' => 143, 'settlement_max' => 187, 'payment_terms_days' => 47]);
    workReportRecord($a, '2027-01-28', '09:00:00', $ended ? '12:00:00' : null);
    if ($status !== null) {
        WorkReport::factory()->for($a)->createOne(['status' => $status]);
    }

    $text = implode(' ', workReportTexts(workReportHtml(workReportUrl($a, '2027-01')), ''));
    expect($text)->toContain('案件Aの会社');
    foreach ([...WORK_REPORT_FORBIDDEN_WORDS, '7,654,321', '7654321', '143', '187', '47', '単価', '精算幅', '支払いサイト'] as $value) {
        expect($text)->not->toContain($value);
    }
})->with([
    '下書き' => [null, true],
    '提出できない月' => [null, false],
    '提出済み' => [WorkReportStatus::Submitted, true],
    '差戻し' => [WorkReportStatus::Returned, true],
]);

test('[016] 報告の画面と契約の詳細は、契約の判定・記録・報告を1つのトランザクションの中で読む（途中の提出や担当の変更で、別の時点の値を並べない）', function (string $route) {
    $contract = workReportContract(workReportLogin());
    workReportRecord($contract, '2027-01-29');
    $outside = DB::transactionLevel();
    $began = 0;
    $levels = [];
    Event::listen(function (TransactionBeginning $event) use (&$began): void {
        $began++;
    });
    DB::listen(function (QueryExecuted $query) use (&$levels): void {
        if (preg_match('/from `(contracts|work_records|work_reports)`/', $query->sql, $table) === 1 && ! isset($levels[$table[1]])) {
            $levels[$table[1]] = DB::transactionLevel();
        }
    });

    get($route === 'report' ? workReportUrl($contract, '2027-01') : route('engineer.contracts.show', $contract))->assertOk();

    expect($began)->toBe(1)
        ->and($levels)->toEqual(['contracts' => $outside + 1, 'work_records' => $outside + 1, 'work_reports' => $outside + 1]);
})->with(['報告の画面' => ['report'], '契約の詳細' => ['contract']]);

test('[U1-9] work_reports の列は、この計画で書く値だけで、作成と更新の日時と、現場指定のファイル（ExecPlan 022）のほかはすべて必須', function () {
    $columns = array_column(Schema::getColumns('work_reports'), 'nullable', 'name');

    expect(array_keys($columns, false, true))->toEqualCanonicalizing(['id', 'contract_id', 'target_month', 'status', 'total_minutes', 'submitted_at'])
        ->and(array_keys($columns, true, true))->toEqualCanonicalizing(['created_at', 'updated_at', 'work_report_file_id']);
});

test('[U1-9] 報告を後から更新しても提出日時は変わらず、報告のある契約は消せず、報告の列は一括代入できない', function () {
    $report = WorkReport::factory()->createOne()->refresh();

    DB::table('work_reports')->where('id', $report->id)->update(['status' => 'returned']);
    expect($report->refresh()->submitted_at->format('Y-m-d H:i:s'))->toBe('2027-02-01 09:00:00')
        ->and($report->target_month->toDateString())->toBe('2027-01-01')
        ->and($report->status)->toBe(WorkReportStatus::Returned)
        ->and($report->contract?->id)->toBe($report->contract_id)
        ->and(fn () => DB::table('contracts')->where('id', $report->contract_id)->delete())->toThrow(QueryException::class, 'work_reports');
    foreach (array_keys($report->getAttributes()) as $column) {
        expect(fn () => $report->fill([$column => 'x']))->toThrow(MassAssignmentException::class);
    }
});
