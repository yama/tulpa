<?php

use App\Actions\SubmitWorkReport;
use App\Actions\WorkRecordRules;
use App\Actions\WorkReportRules;
use App\Enums\ContractPartyType;
use App\Enums\WorkReportEventType;
use App\Enums\WorkReportStatus;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use App\Models\WorkReportEvent;
use App\View\Notice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\NarrowSelect;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\followingRedirects;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;
use function Pest\Laravel\travelTo;

// 差し戻された月に、エンジニアがホームで気づき、直して再提出する（ExecPlan 017 U2。work-record-and-report-design.md「5.3」「5.5」、
// open-questions.md「2.3」「7.18」）。テストの名前の先頭の [U2-n] は、ExecPlan の受け入れ条件の [U2] の n 行目。
// [U2-6] は EngineerWorkReportScreenTest・WorkReportFixedMonthTest・EngineerHomeMonthTimesTest がそのまま通ることで確かめる。
// 「今」は断らなければ2027年2月10日（水）10時0分（日本時間）。契約 A は、会社 X の案件の agent_engineer で1月1日〜4月30日

uses(RefreshDatabase::class);

/** 差し戻した・確認したクライアント担当者の氏名（エンジニアのどの画面にも出してはいけない） */
const RESUBMIT_CONTACT_NAME = '担当者Pの氏名';

/** 出してはいけない催促・警告の語（015 の [U1] と同じ） */
const RESUBMIT_FORBIDDEN_WORDS = ['遅刻', '早退', '残業', '未記録', '未入力', '押し忘れ'];

beforeEach(fn () => resubmitTravel('2027-02-10 10:00:00'));

function resubmitTravel(string $time): void
{
    travelTo(CarbonImmutable::parse($time, 'Asia/Tokyo'));
}

function resubmitLogin(): Engineer
{
    $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly())->createOne();
    actingAs($engineer->user()->sole());

    return $engineer;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function resubmitContract(Engineer $engineer, string $title = '案件A', array $attributes = []): Contract
{
    return Contract::factory()
        ->for(Project::factory()->for(Client::factory()->state(['name' => $title.'の会社']))->state(['title' => $title]))
        ->for($engineer)
        ->createOne(['contract_party_type' => ContractPartyType::AgentEngineer, 'start_date' => '2027-01-01', 'end_date' => '2027-04-30', ...$attributes]);
}

function resubmitRecord(Contract $contract, string $date, string $start = '09:00:00', ?string $end = '12:00:00'): WorkRecord
{
    return WorkRecord::factory()->for($contract)->createOne(['work_date' => $date, 'start_time' => $start, 'end_time' => $end]);
}

/**
 * 契約の会社のクライアント担当者のユーザー
 */
function resubmitContact(Contract $contract): User
{
    $user = User::factory()->clientContact()->createOne(['name' => RESUBMIT_CONTACT_NAME]);
    ClientContact::factory()->for($contract->project()->sole()->client()->sole())->for($user)->createOne(['name' => RESUBMIT_CONTACT_NAME]);

    return $user;
}

/**
 * 操作を通さずに、差戻しの報告を、提出と差戻しの履歴と一緒に置く
 */
function resubmitReturned(Contract $contract, string $month = '2027-01-01'): WorkReport
{
    $report = WorkReport::factory()->for($contract)->createOne(['target_month' => $month, 'status' => WorkReportStatus::Returned]);
    WorkReportEvent::factory()->for($report)->createOne();
    WorkReportEvent::factory()->for($report)->createOne([
        'type' => WorkReportEventType::Returned, 'acted_by_user_id' => resubmitContact($contract)->id, 'comment' => '差戻しの理由',
    ]);

    return $report;
}

function resubmitUrl(Contract $contract, string $month = '2027-01'): string
{
    return route('engineer.contracts.work-reports.show', [$contract, $month]);
}

/**
 * 画面を開いた HTML。どの画面でも、クライアント担当者の氏名と催促・警告の語が出ないことを一緒に確かめる
 */
function resubmitHtml(string $url): string
{
    return resubmitAssertHidden((string) get($url)->assertOk()->getContent());
}

function resubmitAssertHidden(string $html): string
{
    foreach ([RESUBMIT_CONTACT_NAME, ...RESUBMIT_FORBIDDEN_WORDS] as $value) {
        expect($html)->not->toContain($value);
    }

    return $html;
}

/**
 * 差戻しに触れる文が、画面のどこにも無い
 */
function resubmitAssertNoReturnWords(string $html): void
{
    foreach (['差戻', '差し戻'] as $word) {
        expect($html)->not->toContain($word);
    }
}

/**
 * 本文の枠の中で、XPath に当たる要素の文字（空白の並びは1つにまとめる）
 *
 * @return list<string>
 */
function resubmitTexts(string $html, string $xpath): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query('//main'.$xpath) ?: [] as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $node->nodeValue));
    }

    return $texts;
}

function resubmitItem(string $html, string $term): ?string
{
    return resubmitTexts($html, "//dt[.=\"{$term}\"]/following-sibling::dd[1]")[0] ?? null;
}

/**
 * ホームの、差し戻された稼働報告の行
 *
 * @return list<string>
 */
function resubmitHomeRows(string $html): array
{
    return resubmitTexts($html, '//section[h2="差し戻された稼働報告"]/p');
}

function resubmitOpenedKey(string $html): string
{
    return resubmitTexts($html, '//form//input[@name="opened_records"]/@value')[0] ?? '';
}

/**
 * 提出を送り、移り先の HTML を返す
 */
function resubmitSend(Contract $contract, string $openedKey): string
{
    return resubmitAssertHidden((string) followingRedirects()->post(resubmitUrl($contract), ['opened_records' => $openedKey])->assertOk()->getContent());
}

/**
 * @return list<string>
 */
function resubmitErrors(string $html): array
{
    return resubmitTexts($html, '//*[@role="alert"]');
}

/**
 * 保存された報告と履歴の行（変わっていないことを比べる）
 *
 * @return array{list<list<mixed>>, list<list<mixed>>}
 */
function resubmitRows(): array
{
    return [
        array_values(DB::table('work_reports')->orderBy('id')->get(['id', 'contract_id', 'target_month', 'status', 'total_minutes', 'submitted_at'])->map(fn (object $row): array => array_values((array) $row))->all()),
        array_values(DB::table('work_report_events')->orderBy('id')->get(['type', 'acted_by_user_id', 'total_minutes', 'comment', 'occurred_at'])->map(fn (object $row): array => array_values((array) $row))->all()),
    ];
}

test('[U2-1][U2-5] 差し戻された月がホームに出て、コメントを見て記録を直し、再提出すると、報告は1件のまま合計と提出日時が変わり、履歴が3件になり、ホームから消える', function () {
    resubmitTravel('2027-02-01 09:30:00');
    $engineer = resubmitLogin();
    $e = $engineer->user()->sole();
    $a = resubmitContract($engineer, '案件 <b>A</b>');
    $record = resubmitRecord($a, '2027-01-29', '09:00:00', '18:00:00');
    resubmitRecord($a, '2027-01-31', '10:00:00', '12:00:00');
    resubmitSend($a, resubmitOpenedKey(resubmitHtml(resubmitUrl($a))));
    $report = WorkReport::query()->sole();

    // 提出しただけのホームには、差戻しに触れる文が無い
    resubmitAssertNoReturnWords(resubmitHtml('/engineer'));

    resubmitTravel('2027-02-10 10:00:00');
    $p = resubmitContact($a);
    actingAs($p);
    $opened = (string) get(route('client.work-reports.show', $report))->assertOk()->getContent();
    post(route('client.work-reports.return', $report), ['opened_report' => resubmitTexts($opened, '//form//input[@name="opened_report"]/@value')[0] ?? '', 'comment' => "記録を1件\n<b>確かめて</b>ください"])
        ->assertSessionHas(Notice::SESSION_KEY);

    actingAs($e->refresh());
    resubmitTravel('2027-02-11 11:00:00');
    $home = resubmitHtml('/engineer');
    expect(resubmitHomeRows($home))->toBe(['2027年1月の稼働報告 2027年1月1日〜2027年4月30日 案件 <b>A</b>（案件 <b>A</b>の会社）'])
        ->and($home)->not->toContain('<b>')
        ->and(resubmitTexts($home, '//section[h2="差し戻された稼働報告"]//a/@href'))->toBe([resubmitUrl($a)]);

    $html = resubmitHtml(resubmitUrl($a));
    expect(resubmitItem($html, '状態'))->toBe('差戻し')
        ->and(resubmitItem($html, '差戻し日時'))->toBe('2027年2月10日（水） 10:00')
        ->and(resubmitItem($html, '差戻しのコメント'))->toBe('記録を1件 <b>確かめて</b>ください')
        ->and($html)->not->toContain('<b>')
        ->and($html)->not->toContain('契約の期間外')
        ->and(resubmitTexts($html, '//form//button'))->toBe(['提出する']);

    $edit = resubmitHtml(route('engineer.work-records.edit', $record));
    put(route('engineer.work-records.update', $record), [
        'opened_values' => resubmitTexts($edit, '//input[@name="opened_values"]/@value')[0] ?? '',
        'contract_id' => (string) $a->id, 'work_date' => '2027-01-29', 'start_time' => '09:00', 'end_time' => '19:00', 'reason' => '入力の誤り',
    ])->assertSessionHas(Notice::SESSION_KEY);

    $submitted = resubmitSend($a, resubmitOpenedKey(resubmitHtml(resubmitUrl($a))));
    expect(resubmitErrors($submitted))->toBe([])
        ->and(resubmitTexts($submitted, '//*[@role="'.Notice::ROLE.'"]'))->toBe(['2027年1月の稼働報告を提出しました'])
        ->and(resubmitItem($submitted, '状態'))->toBe('提出済み')
        ->and(resubmitItem($submitted, '月の合計'))->toBe('12時間0分')
        ->and(resubmitItem($submitted, '提出日時'))->toBe('2027年2月11日（木） 11:00')
        ->and(resubmitItem($submitted, '差戻しのコメント'))->toBeNull()
        ->and(resubmitTexts($submitted, '//form//button'))->toBe([])
        ->and(resubmitRows())->toBe([
            [[$report->id, $a->id, '2027-01-01', 'submitted', 720, '2027-02-11 11:00:00']],
            [
                ['submitted', $e->id, 660, null, '2027-02-01 09:30:00'],
                ['returned', $p->id, 660, "記録を1件\n<b>確かめて</b>ください", '2027-02-10 10:00:00'],
                ['submitted', $e->id, 720, null, '2027-02-11 11:00:00'],
            ],
        ]);
    resubmitAssertNoReturnWords(resubmitHtml('/engineer'));
});

test('[U2-1] コメントは、書いた人によらず最新の差戻しのものが出る。ほかの報告のコメントは出ない', function () {
    $a = resubmitContract(resubmitLogin());
    resubmitRecord($a, '2027-01-29');
    $report = resubmitReturned($a);
    $agent = User::factory()->agent()->createOne(['name' => 'エージェントの氏名']);
    WorkReportEvent::factory()->for($report)->createOne(['type' => WorkReportEventType::Returned, 'acted_by_user_id' => $agent->id, 'comment' => '2回目の理由', 'occurred_at' => '2027-02-05 09:00:00']);
    $other = WorkReport::factory()->for($a)->createOne(['target_month' => '2027-02-01']);
    WorkReportEvent::factory()->for($other)->createOne(['type' => WorkReportEventType::Returned, 'comment' => 'ほかの月の理由']);

    $html = resubmitHtml(resubmitUrl($a));
    expect(resubmitItem($html, '差戻しのコメント'))->toBe('2回目の理由')
        ->and(resubmitItem($html, '差戻し日時'))->toBe('2027年2月5日（金） 9:00')
        ->and($html)->not->toContain('ほかの月の理由')
        ->and($html)->not->toContain('エージェントの氏名');
});

test('[U2-1] 履歴の無い差戻しの報告でも、ホームと報告の画面が開けて、再提出できる', function () {
    $a = resubmitContract(resubmitLogin());
    resubmitRecord($a, '2027-01-29');
    WorkReport::factory()->for($a)->createOne(['status' => WorkReportStatus::Returned]);

    expect(resubmitHomeRows(resubmitHtml('/engineer')))->toHaveCount(1);
    $html = resubmitHtml(resubmitUrl($a));
    expect(resubmitItem($html, '差戻し日時'))->toBeNull()
        ->and(resubmitItem($html, '差戻しのコメント'))->toBeNull()
        ->and(resubmitErrors(resubmitSend($a, resubmitOpenedKey($html))))->toBe([])
        ->and(resubmitRows()[0][0][3] ?? null)->toBe('submitted');
});

test('[U2-2] 差戻しの月に作業終了の無い記録が残るか、記録が1件も無いと、初めの提出と同じ文で拒否され、報告も履歴も変わらない', function (?string $date, string $error) {
    $a = resubmitContract(resubmitLogin());
    $open = $date === null ? null : resubmitRecord($a, $date, '13:00:00', null);
    resubmitReturned($a);
    $before = resubmitRows();

    $html = resubmitHtml(resubmitUrl($a));
    expect(resubmitTexts($html, '//form//button'))->toBe([])
        ->and(resubmitTexts($html, '//p[not(@role) and .="'.$error.'"]'))->toHaveCount(1)
        ->and(resubmitTexts($html, '//p[.="'.$error.'"]/following-sibling::p/a/@href'))->toBe($open === null ? [] : [route('engineer.work-records.close.edit', $open)]);

    // ボタンが無くても、今の値に合う値を直に送られたら操作が拒否する
    $month = CarbonImmutable::parse('2027-01-01');
    $openedKey = SubmitWorkReport::openedKey(SubmitWorkReport::records($a->id, $month), SubmitWorkReport::report($a->id, $month));
    expect(resubmitErrors(resubmitSend($a, $openedKey)))->toBe([$error])
        ->and(resubmitRows())->toBe($before);
})->with([
    '作業終了が無い' => ['2027-01-29', SubmitWorkReport::NOT_ENDED],
    '記録が無い' => [null, SubmitWorkReport::NO_RECORDS],
]);

test('[U2-2] 画面を開いた後に記録が変わると再提出は拒否され、開き直せば提出できる', function () {
    $a = resubmitContract(resubmitLogin());
    resubmitRecord($a, '2027-01-29');
    resubmitReturned($a);
    $openedKey = resubmitOpenedKey(resubmitHtml(resubmitUrl($a)));
    resubmitRecord($a, '2027-01-30');
    $before = resubmitRows();

    $html = resubmitSend($a, $openedKey);
    expect(resubmitErrors($html))->toBe([SubmitWorkReport::STALE])
        ->and(resubmitRows())->toBe($before)
        ->and(resubmitErrors(resubmitSend($a, resubmitOpenedKey($html))))->toBe([])
        ->and(resubmitRows()[0][0][4] ?? null)->toBe(360);
});

test('[U2-2] 画面を開いた後に、記録は同じまま別の画面で提出され、差し戻されていたら、古い画面からの提出は拒否される', function (bool $openedAsDraft) {
    $a = resubmitContract(resubmitLogin());
    resubmitRecord($a, '2027-01-29');
    if ($openedAsDraft) {
        $openedKey = resubmitOpenedKey(resubmitHtml(resubmitUrl($a)));
        resubmitReturned($a);
    } else {
        $report = resubmitReturned($a);
        $openedKey = resubmitOpenedKey(resubmitHtml(resubmitUrl($a)));
        WorkReportEvent::factory()->for($report)->createOne();
        WorkReportEvent::factory()->for($report)->createOne(['type' => WorkReportEventType::Returned, 'comment' => '2回目の理由']);
    }
    $before = resubmitRows();

    $html = resubmitSend($a, $openedKey);
    expect(resubmitErrors($html))->toBe([WorkReportRules::STALE])
        ->and(resubmitRows())->toBe($before)
        ->and(resubmitErrors(resubmitSend($a, resubmitOpenedKey($html))))->toBe([]);
})->with(['下書きの画面' => [true], '前の差戻しの画面' => [false]]);

test('[U2-2] 記録を直さない再提出は通る。2回続けて送ると2回目は拒否され、履歴は1件しか増えない。その間に確認されていても拒否される', function (WorkReportStatus $status) {
    $a = resubmitContract(resubmitLogin());
    resubmitRecord($a, '2027-01-29');
    $report = resubmitReturned($a);
    $openedKey = resubmitOpenedKey(resubmitHtml(resubmitUrl($a)));

    expect(resubmitErrors(resubmitSend($a, $openedKey)))->toBe([]);
    $report->refresh()->forceFill(['status' => $status])->save();
    $before = resubmitRows();
    expect($before[0])->toBe([[$report->id, $a->id, '2027-01-01', $status->value, 180, '2027-02-10 10:00:00']])
        ->and($before[1])->toHaveCount(3)
        ->and(resubmitErrors(resubmitSend($a, $openedKey)))->toBe([SubmitWorkReport::ALREADY_SUBMITTED])
        ->and(resubmitRows())->toBe($before);
})->with([WorkReportStatus::Submitted, WorkReportStatus::Confirmed]);

test('[U2-2] 再提出も、エンジニアの行のロック、契約・記録・報告の読み直し、報告の更新と履歴の追加の順に行う', function () {
    $engineer = resubmitLogin();
    $a = resubmitContract($engineer);
    resubmitRecord($a, '2027-01-29');
    resubmitReturned($a);
    $openedKey = resubmitOpenedKey(resubmitHtml(resubmitUrl($a)));
    $begun = 0;
    $sql = [];
    Event::listen(TransactionBeginning::class, function () use (&$begun, &$sql): void {
        $begun++;
        $sql = [];
    });
    DB::listen(function (QueryExecuted $query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    post(resubmitUrl($a), ['opened_records' => $openedKey])->assertSessionHas(Notice::SESSION_KEY);

    expect($begun)->toBe(1)
        ->and($sql)->toHaveCount(6)
        ->and($sql[0] ?? '')->toContain('from `engineers`')->toContain('for update')
        ->and($sql[1] ?? '')->toStartWith('select')->toContain('from `contracts`')
        ->and($sql[2] ?? '')->toStartWith('select')->toContain('from `work_records`')
        ->and($sql[3] ?? '')->toStartWith('select')->toContain('from `work_reports`')
        ->and($sql[4] ?? '')->toStartWith('update `work_reports`')
        ->and($sql[5] ?? '')->toStartWith('insert into `work_report_events`');
});

test('[U2-3] 終わった契約の差戻しも、稼働中の契約が無くても、対象月の古い順にホームへ出る。その月の記録がすべて外へ移ると消える', function () {
    $engineer = resubmitLogin();
    $a = resubmitContract($engineer, '案件A', ['end_date' => '2027-01-31']);
    $b = resubmitContract($engineer, '案件B', ['start_date' => '2026-12-01', 'end_date' => '2027-01-31']);
    // 月の初日と末日の記録も、その月に数える
    $record = resubmitRecord($a, '2027-01-31');
    resubmitRecord($b, '2026-12-01');
    resubmitReturned($a);
    resubmitReturned($b, '2026-12-01');

    $home = resubmitHtml('/engineer');
    expect(resubmitHomeRows($home))->toBe([
        '2026年12月の稼働報告 2026年12月1日〜2027年1月31日 案件B（案件Bの会社）',
        '2027年1月の稼働報告 2027年1月1日〜2027年1月31日 案件A（案件Aの会社）',
    ])->and($home)->toContain('稼働中の契約がありません。');

    // 同じ契約のほかの月・同じ月のほかの契約の記録は数えない
    $record->forceFill(['work_date' => '2027-02-01'])->save();
    resubmitRecord($a, '2026-12-31');
    resubmitRecord($b, '2027-01-15');
    expect(resubmitHomeRows(resubmitHtml('/engineer')))->toBe(['2026年12月の稼働報告 2026年12月1日〜2027年1月31日 案件B（案件Bの会社）']);
});

test('[U2-3] 差戻しでない報告・ほかのエンジニアの差戻し・本人の agent_client の契約の差戻しは、ホームに出ない', function (bool $hasEngineer) {
    $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly())->createOne();
    $contracts = [
        [resubmitContract($engineer), WorkReportStatus::Submitted],
        [resubmitContract($engineer), WorkReportStatus::Confirmed],
        [resubmitContract($engineer), WorkReportStatus::Draft],
        [resubmitContract($engineer, '当事者でない案件', ['contract_party_type' => ContractPartyType::AgentClient]), WorkReportStatus::Returned],
        [resubmitContract(Engineer::factory()->createOne(), 'ほかの人の案件'), WorkReportStatus::Returned],
    ];
    foreach ($contracts as [$contract, $status]) {
        resubmitRecord($contract, '2027-01-29');
        WorkReport::factory()->for($contract)->createOne(['status' => $status]);
    }
    actingAs($hasEngineer ? $engineer->user()->sole() : User::factory()->engineerRoleOnly()->createOne());

    resubmitAssertNoReturnWords(resubmitHtml('/engineer'));
})->with(['エンジニア' => [true], 'Engineer の無いユーザー' => [false]]);

test('[U2-3] 今月が提出済みか確認済みのホームで、差戻しに触れるのは、記録を変えられない理由の1文だけ', function (WorkReportStatus $status) {
    $a = resubmitContract(resubmitLogin());
    resubmitRecord($a, '2027-02-01');
    $report = WorkReport::factory()->for($a)->createOne(['target_month' => '2027-02-01', 'status' => $status]);

    $home = resubmitHtml('/engineer');
    $reason = WorkRecordRules::fixedReason($report);
    expect($reason)->toContain('差し戻')
        ->and(resubmitTexts($home, '//h2'))->not->toContain('差し戻された稼働報告')
        ->and(substr_count($home, $reason))->toBe(1);
    resubmitAssertNoReturnWords(str_replace($reason, '', $home));
})->with([WorkReportStatus::Submitted, WorkReportStatus::Confirmed]);

test('[U2-3][U2-4] 契約のエンジニアが替わると、差戻しは前のエンジニアのホームに出ず、報告の画面は 404 になる', function () {
    $engineer = resubmitLogin();
    $a = resubmitContract($engineer);
    resubmitRecord($a, '2027-01-29');
    resubmitReturned($a);
    expect(resubmitHomeRows(resubmitHtml('/engineer')))->toHaveCount(1);
    get(resubmitUrl($a))->assertOk();
    $before = resubmitRows();

    $a->forceFill(['engineer_id' => Engineer::factory()->createOne()->id])->save();

    resubmitAssertNoReturnWords(resubmitHtml('/engineer'));
    get(resubmitUrl($a))->assertNotFound();
    post(resubmitUrl($a), ['opened_records' => 'x'])->assertNotFound();
    expect(resubmitRows())->toBe($before);
});

test('[U2-4] 期間外の記録がある差戻しの月には、どの記録が期間外かと、直す画面へのリンクが出る。ほかのエンジニアには 404', function () {
    $a = resubmitContract(resubmitLogin());
    resubmitRecord($a, '2027-01-20');
    $ended = resubmitRecord($a, '2027-01-29');
    $open = resubmitRecord($a, '2027-01-30', '13:00:00', null);
    $a->forceFill(['end_date' => '2027-01-20'])->save();
    resubmitReturned($a);

    $html = resubmitHtml(resubmitUrl($a));
    $section = '//section[h2="契約の期間外の稼働記録"]/p';
    expect(array_slice(resubmitTexts($html, $section), 1))->toBe(['1月29日（金） 9:00〜12:00 記録を直す', '1月30日（土） 13:00〜（作業終了なし） 作業終了を入れる'])
        ->and(resubmitTexts($html, $section)[0] ?? '')->toContain('2027年1月1日〜2027年1月20日')
        ->and(resubmitTexts($html, $section.'/a/@href'))->toBe([route('engineer.work-records.edit', $ended), route('engineer.work-records.close.edit', $open)]);
    foreach (resubmitTexts($html, $section.'/a/@href') as $url) {
        get($url)->assertOk();
    }

    resubmitLogin();
    get(resubmitUrl($a))->assertNotFound();
    post(resubmitUrl($a), ['opened_records' => 'x'])->assertNotFound();
});

test('[U2-5] 確認された報告の画面とホームにも、確認したクライアント担当者の氏名が出ない', function () {
    $a = resubmitContract(resubmitLogin());
    resubmitRecord($a, '2027-02-01');
    $report = resubmitReturned($a, '2027-02-01');
    WorkReportEvent::factory()->for($report)->createOne(['type' => WorkReportEventType::Confirmed, 'acted_by_user_id' => resubmitContact($a)->id]);
    $report->forceFill(['status' => WorkReportStatus::Confirmed])->save();

    // 氏名が無いことは、resubmitHtml がどの画面でも確かめる
    expect(resubmitItem(resubmitHtml(resubmitUrl($a, '2027-02')), '状態'))->toBe('確認済み')
        ->and(resubmitHomeRows(resubmitHtml('/engineer')))->toBe([]);
});

test('[017] ホームと差戻しの報告の画面は、差戻しと記録が増えても問い合わせの数が変わらず、全列で読まない', function (string $screen) {
    $engineer = resubmitLogin();
    $a = resubmitContract($engineer, '案件A', ['end_date' => '2027-01-20']);
    $report = resubmitReturned($a);
    $counts = [];
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    foreach ([1, 3] as $added) {
        for ($i = 0; $i < $added; $i++) {
            resubmitRecord($a, '2027-01-29');
            WorkReportEvent::factory()->for($report)->createOne(['type' => WorkReportEventType::Returned, 'comment' => '理由']);
            $contract = resubmitContract($engineer, '案件B');
            resubmitRecord($contract, '2027-01-29');
            resubmitReturned($contract);
        }
        // 前の要求で読んだ関連を持ち越さないよう、ユーザーを読み直す
        actingAs($engineer->user()->sole());
        $count = 0;
        NarrowSelect::assertNarrow(
            fn () => resubmitHtml($screen === 'ホーム' ? '/engineer' : resubmitUrl($a)),
            ['work_reports', 'contracts', 'projects', 'clients', 'work_records', ...($screen === 'ホーム' ? [] : ['work_report_events'])],
        );
        $counts[] = $count;
    }
    expect($counts[1])->toBe($counts[0]);
})->with(['ホーム', '報告']);

test('[017] 差戻しの報告の画面は、契約・記録・報告・コメントを1つのトランザクションの中で読む', function () {
    $a = resubmitContract(resubmitLogin());
    resubmitRecord($a, '2027-01-29');
    resubmitReturned($a);
    $outside = DB::transactionLevel();
    $began = 0;
    $levels = [];
    Event::listen(function (TransactionBeginning $event) use (&$began): void {
        $began++;
    });
    DB::listen(function (QueryExecuted $query) use (&$levels): void {
        // 報告の問い合わせの中の、最後の履歴の id の副問い合わせは数えない（履歴は、コメントを読む問い合わせだけを見る）
        if (preg_match('/^select [^(]* from `(contracts|work_records|work_report_events)` /', $query->sql, $table) === 1
            || preg_match('/from `(work_reports)` /', $query->sql, $table) === 1
            || preg_match('/from `(work_records)` /', $query->sql, $table) === 1) {
            $levels[$table[1]][] = DB::transactionLevel();
        }
    });

    get(resubmitUrl($a))->assertOk();

    expect($began)->toBe(1)
        ->and(array_map(fn (array $found): array => array_values(array_unique($found)), $levels))->toEqual([
            'contracts' => [$outside + 1], 'work_records' => [$outside + 1], 'work_reports' => [$outside + 1], 'work_report_events' => [$outside + 1],
        ]);
});
