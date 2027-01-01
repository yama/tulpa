<?php

use App\Actions\ConfirmWorkReport;
use App\Actions\EndContractEarly;
use App\Actions\ReturnWorkReport;
use App\Actions\SubmitWorkReport;
use App\Actions\SubmitWorkReportWithFile;
use App\Actions\WorkReportFileLimit;
use App\Actions\WorkReportRules;
use App\Enums\ContractPartyType;
use App\Enums\UserRole;
use App\Enums\WorkReportStatus;
use App\Exceptions\WorkRecordRuleViolationException;
use App\Exceptions\WorkReportFileNotStoredException;
use App\Http\Requests\WorkReportFileRequest;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use App\Models\WorkReportFile;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\NarrowSelect;
use Tests\Support\OpenedRows;
use Tests\Support\WorkReportUploads;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\followingRedirects;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;
use function Pest\Laravel\withoutExceptionHandling;

// 現場指定のファイルで出した月の差戻しと出し直し、契約の期間の外になった月の確認（ExecPlan 022 U4。work-record-and-report-design.md「5.5」「7」）。
// テストの名前の先頭の [U4-n] は、ExecPlan の受け入れ条件の [U4] の n 行目。
// 「今」は断らなければ2027年2月10日（水）10時0分（日本時間）。エンジニア E に、同じ会社の案件の agent_engineer の契約 A と C（1月1日〜4月30日）があり、
// A の1月の記録は28日の 9:00〜17:30 と29日の 9:00〜12:00（和は690分）。C に記録は無い

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake(WorkReportFile::DISK);
    // 上限は PHP の設定で変わる（初めの値は 2M）。動かす場所によらず Tulpa の上限（5MB）で見るため、十分に大きい設定を渡す
    app()->instance(WorkReportFileLimit::class, new WorkReportFileLimit('100M', '100M'));
    travelTo(CarbonImmutable::parse('2027-02-10 10:00:00', 'Asia/Tokyo'));
});

/**
 * E でログインし、契約 A と C を作る
 *
 * @return array{Contract, Contract}
 */
function refileWorld(): array
{
    $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly())->createOne();
    $client = Client::factory()->createOne(['name' => '会社X']);
    $make = fn (string $title): Contract => Contract::factory()->for(Project::factory()->for($client)->state(['title' => $title]))->for($engineer)
        ->createOne(['contract_party_type' => ContractPartyType::AgentEngineer, 'start_date' => '2027-01-01', 'end_date' => '2027-04-30']);
    [$a, $c] = [$make('案件A'), $make('案件C')];
    refileRecord($a, '2027-01-28', '09:00:00', '17:30:00');
    refileRecord($a, '2027-01-29', '09:00:00', '12:00:00');
    refileLogin($a);

    return [$a, $c];
}

function refileRecord(Contract $contract, string $date, string $start, string $end): WorkRecord
{
    return WorkRecord::factory()->for($contract)->createOne(['work_date' => $date, 'start_time' => $start, 'end_time' => $end]);
}

/** 契約のエンジニア E でログインする */
function refileLogin(Contract $contract): void
{
    actingAs($contract->engineer()->sole()->user()->sole());
}

function refileLoginAgent(): void
{
    actingAs(User::factory()->createOne(['role' => UserRole::Agent]));
}

/** 案件の会社の担当者 P でログインする */
function refileLoginContact(Contract $contract): void
{
    $user = User::factory()->clientContact()->createOne();
    ClientContact::factory()->for($contract->project()->sole()->client()->sole())->for($user)->createOne();
    actingAs($user);
}

function refileFormUrl(Contract $contract, string $month = '2027-01'): string
{
    return route('engineer.contracts.work-report-files.create', [$contract, $month]);
}

function refileReportUrl(Contract $contract, string $month = '2027-01'): string
{
    return route('engineer.contracts.work-reports.show', [$contract, $month]);
}

function refileAgentUrl(Contract $contract, string $month = '2027-01'): string
{
    return route('agent.clients.contracts.work-reports.show', [$contract, $month]);
}

function refileHtml(string $url): string
{
    return (string) get($url)->assertOk()->getContent();
}

/**
 * 本文の枠の中で、XPath に当たる要素の文字
 *
 * @return list<string>
 */
function refileTexts(string $html, string $xpath): array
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
 * 項目の名前に続く値（無ければ null）
 */
function refileItem(string $html, string $term): ?string
{
    return refileTexts($html, '//dt[.="'.$term.'"]/following-sibling::dd[1]')[0] ?? null;
}

/**
 * 誤りの文（role が alert）
 *
 * @return list<string>
 */
function refileErrors(string $html): array
{
    return refileTexts($html, '//*[@role="alert"]');
}

function refileKey(Contract $contract, string $month = '2027-01'): string
{
    $target = CarbonImmutable::parse($month.'-01');

    return SubmitWorkReport::openedKey(SubmitWorkReport::records($contract->id, $target), SubmitWorkReport::report($contract->id, $target));
}

/**
 * E が、ファイルでの提出を直接送り、移り先の HTML を返す。$file を null にすると、ファイルを選ばない
 */
function refileSend(Contract $contract, ?string $file, string $hours, string $minutes, string $month = '2027-01', ?string $key = null, ?string $content = null): string
{
    refileLogin($contract);

    return (string) followingRedirects()->post(refileFormUrl($contract, $month), [
        'opened_records' => $key ?? refileKey($contract, $month),
        'hours' => $hours,
        'minutes' => $minutes,
        ...($file === null ? [] : ['file' => WorkReportUploads::upload($file, $content ?? refileContent($file))]),
    ])->assertOk()->getContent();
}

/** ファイルごとに違う、PDF の中身 */
function refileContent(string $name): string
{
    return WorkReportUploads::pdf()."% {$name}\n";
}

/**
 * E が、稼働記録の和での提出を直接送り、移り先の HTML を返す
 */
function refileSendRecords(Contract $contract, string $month = '2027-01'): string
{
    refileLogin($contract);

    return (string) followingRedirects()->post(route('engineer.contracts.work-reports.store', [$contract, $month]), ['opened_records' => refileKey($contract, $month)])->assertOk()->getContent();
}

function refileReport(Contract $contract, string $month = '2027-01'): WorkReport
{
    return WorkReport::query()->withLatestEventId()->addSelect('work_reports.work_report_file_id')->whereBelongsTo($contract)->where('target_month', $month.'-01')->sole();
}

/**
 * エージェントが、操作で差し戻す
 */
function refileReturn(Contract $contract, string $month = '2027-01', string $comment = '合計を確かめてください'): void
{
    $report = refileReport($contract, $month);
    app(ReturnWorkReport::class)->handle(User::factory()->createOne(['role' => UserRole::Agent]), $report, WorkReportRules::openedKey($report), $comment, CarbonImmutable::now());
}

/**
 * ログインしている人の画面の値で、確認か差戻しを送る
 */
function refileReview(string $prefix, Contract $contract, string $action, string $month = '2027-01'): string
{
    $report = refileReport($contract, $month);

    return (string) followingRedirects()->post(route("{$prefix}.{$action}", $report), ['opened_report' => WorkReportRules::openedKey($report), 'comment' => '見直してください'])->assertOk()->getContent();
}

/**
 * 契約の月の報告の、状態・合計・今のファイルの名前・履歴（種類・合計・使ったファイルの名前）
 *
 * @return array{string, int, string|null, list<array{string, int, string|null}>}
 */
function refileState(Contract $contract, string $month = '2027-01'): array
{
    $report = refileReport($contract, $month);
    $events = [];
    foreach ($report->events()->with('file')->orderBy('id')->get() as $event) {
        $events[] = [$event->type->value, $event->total_minutes, $event->file?->name];
    }

    return [$report->status->value, $report->total_minutes, $report->file?->name, $events];
}

/**
 * 保存されたファイルの数と、ファイルの行の数
 *
 * @return array{int, int}
 */
function refileFiles(): array
{
    return [count(Storage::disk(WorkReportFile::DISK)->allFiles()), DB::table('work_report_files')->count()];
}

/**
 * ホームの、差し戻された稼働報告の行
 *
 * @return list<string>
 */
function refileHome(Contract $contract): array
{
    refileLogin($contract);

    return refileTexts(refileHtml(route('engineer.dashboard')), '//section[h2="差し戻された稼働報告"]/p');
}

function refileEnd(Contract $contract, string $date): void
{
    app(EndContractEarly::class)->handle($contract->refresh(), OpenedRows::key($contract), CarbonImmutable::parse($date));
}

test('[U4-1] 差し戻された月の画面には前の合計とファイルの名前が入っていて、合計だけを直すと、前のファイルのまま出し直せる', function () {
    [$a] = refileWorld();
    refileSend($a, '1.pdf', '160', '30');
    refileReturn($a);
    refileLogin($a);

    $detail = refileHtml(refileReportUrl($a));
    expect(refileItem($detail, '差戻しのコメント'))->toBe('合計を確かめてください');
    $form = refileHtml(refileTexts($detail, '//a[.="ファイルの差し替えか、報告の合計だけを直して提出する"]/@href')[0] ?? '');
    expect(refileTexts($form, '//input[@name="hours"]/@value'))->toBe(['160'])
        ->and(refileTexts($form, '//input[@name="minutes"]/@value'))->toBe(['30'])
        ->and(refileItem($form, '前の提出のファイル'))->toBe('1.pdf')
        ->and(refileTexts($form, '//input[@name="file"]/@required'))->toBe([])
        ->and(refileTexts($form, '//*[@id="hint-file"]')[0] ?? '')->toContain('選ばなければ、前の提出のファイルをそのまま使います。')
        ->and(refileTexts($form, '//form/@autocomplete'))->toBe(['off']);

    $html = (string) followingRedirects()->post(refileTexts($form, '//form/@action')[0] ?? '', [
        'opened_records' => refileTexts($form, '//input[@name="opened_records"]/@value')[0] ?? '',
        'hours' => '158',
        'minutes' => '0',
    ])->assertOk()->getContent();

    expect(refileErrors($html))->toBe([])
        ->and(refileItem($html, '報告の合計'))->toBe('158時間0分')
        ->and(refileState($a))->toBe(['submitted', 9480, '1.pdf', [['submitted', 9630, '1.pdf'], ['returned', 9630, null], ['submitted', 9480, '1.pdf']]])
        ->and(refileFiles())->toBe([1, 1]);
});

test('[U4-1] 前の提出のファイルを使う出し直しで、誤りがあれば入れた合計が残り、行を書けなくても、前のファイルは消えない', function () {
    [$a] = refileWorld();
    refileSend($a, '1.pdf', '160', '30');
    refileReturn($a);

    $html = refileSend($a, null, '158', '60');
    expect(refileErrors($html))->toHaveCount(1)
        ->and(refileTexts($html, '//input[@name="hours"]/@value'))->toBe(['158'])
        ->and(refileTexts($html, '//*[@id="hint-file"]')[0] ?? '')->toContain('差し替えるときは、もう一度選んでください。選ばなければ、前の提出のファイルをそのまま使います。');

    $key = refileKey($a);
    $before = refileState($a);
    DB::beforeExecuting(function (string $sql): void {
        if (str_starts_with($sql, 'insert into `work_report_events`')) {
            throw new RuntimeException('履歴を書けない');
        }
    });
    withoutExceptionHandling();
    expect(fn () => post(refileFormUrl($a), ['opened_records' => $key, 'hours' => '158', 'minutes' => '0']))->toThrow(RuntimeException::class, '履歴を書けない')
        ->and(refileState($a))->toBe($before)
        ->and(refileFiles())->toBe([1, 1])
        ->and(get(route('engineer.contracts.work-reports.file', [$a, '2027-01']))->assertOk()->streamedContent())->toBe(refileContent('1.pdf'));
});

test('[U4-2][U4-3] ファイルの差し替えと、稼働記録の和への切り替えができる。前のファイルは残り、エージェントは履歴から取り出せて、本人は今の提出のものだけを取り出せる', function () {
    [$a] = refileWorld();
    $ownUrl = route('engineer.contracts.work-reports.file', [$a, '2027-01']);
    refileSend($a, '1.pdf', '160', '30');
    refileReturn($a);
    expect(refileErrors(refileSend($a, '2.pdf', '158', '0')))->toBe([])
        ->and(refileState($a)[2])->toBe('2.pdf')
        ->and(refileFiles())->toBe([2, 2]);
    $first = WorkReportFile::query()->where('name', '1.pdf')->sole();

    expect(get($ownUrl)->assertOk()->streamedContent())->toBe(refileContent('2.pdf'));
    get($ownUrl.'/'.$first->id)->assertNotFound();
    expect(get($ownUrl.'?file='.$first->id)->assertOk()->streamedContent())->toBe(refileContent('2.pdf'));

    // エージェントが、履歴の1回目の提出（いちばん下）から取り出す
    $history = function () use ($a): array {
        refileLoginAgent();
        $contents = [];
        foreach (refileTexts(refileHtml(refileAgentUrl($a)), '//section[h2="履歴"]//a/@href') as $url) {
            $contents[] = get($url)->assertOk()->streamedContent();
        }

        return $contents;
    };
    expect($history())->toBe([refileContent('2.pdf'), refileContent('1.pdf')]);

    // 稼働記録の和へ切り替える
    refileReturn($a);
    refileLogin($a);
    expect(implode(' ', refileTexts(refileHtml(refileReportUrl($a)), '//form')))->toContain('現場指定のファイルでなく、稼働記録の合計（11時間30分）で提出します。');
    expect(refileErrors(refileSendRecords($a)))->toBe([])
        ->and(array_slice(refileState($a), 0, 3))->toBe(['submitted', 690, null])
        ->and(refileFiles())->toBe([2, 2]);
    get($ownUrl)->assertNotFound();
    expect($history())->toBe([refileContent('2.pdf'), refileContent('1.pdf')]);

    // 次の差戻しでは、前の提出がファイルでないので、選ばずには出せない
    refileReturn($a);
    refileLogin($a);
    $form = refileHtml(refileFormUrl($a));
    expect(refileItem($form, '前の提出のファイル'))->toBeNull()
        ->and(refileTexts($form, '//input[@name="hours"]/@value'))->toBe([''])
        ->and(refileTexts($form, '//input[@name="file"]/@required'))->toHaveCount(1);
    $before = refileState($a);
    $rejected = refileSend($a, null, '40', '0');
    expect(refileErrors($rejected))->toBe([SubmitWorkReportWithFile::NO_FILE])
        // ファイルの欄の誤りとして出す
        ->and(refileTexts($rejected, '//input[@name="file"]/@aria-invalid'))->toBe(['true'])
        ->and(refileState($a))->toBe($before);
});

test('[U4-3] 初めから稼働記録の和で出した報告が差し戻されたときも、ファイルを選ばずにファイルの提出はできない。操作を直接呼んでも同じ', function () {
    [$a] = refileWorld();
    refileSendRecords($a);
    refileReturn($a);
    $before = refileState($a);

    expect(refileErrors(refileSend($a, null, '40', '0')))->toBe([SubmitWorkReportWithFile::NO_FILE])
        ->and(fn () => app(SubmitWorkReportWithFile::class)->handle($a->engineer()->sole(), $a->id, CarbonImmutable::parse('2027-01-01'), null, 2400, refileKey($a), CarbonImmutable::now()))
        ->toThrow(WorkRecordRuleViolationException::class, SubmitWorkReportWithFile::NO_FILE)
        ->and(refileState($a))->toBe($before);
});

test('[U4-4] 記録の無いファイルの報告は、差し戻されるとホームに出て、前の提出の合計が出る。稼働記録の和では出せず、ファイルなら出せて、ホームから消える', function () {
    [$a, $c] = refileWorld();
    refileSend($c, '1.pdf', '152', '30');
    refileReturn($c);
    expect(refileHome($c))->toBe(['2027年1月の稼働報告 2027年1月1日〜2027年4月30日 案件C（会社X）']);
    $html = refileHtml(refileReportUrl($c));
    expect(refileItem($html, '報告の合計'))->toBe('152時間30分')
        ->and(implode(' ', refileTexts($html, '')))->not->toContain('0時間0分')
        // 出し直せる月に、出せない理由を出さない
        ->and(refileTexts($html, '//p[.="'.SubmitWorkReport::NO_RECORDS.'"]'))->toBe([]);

    $rows = fn (string $route, Contract $contract): array => refileTexts(refileHtml(route($route, $contract)), '//section[h2="稼働報告"]//tbody//td');
    expect($rows('engineer.contracts.show', $c))->toBe(['2027年1月', '差戻し', '152時間30分']);
    refileSend($a, 'A.pdf', '160', '30');
    refileReturn($a);
    refileLogin($a);
    expect($rows('engineer.contracts.show', $a))->toBe(['2027年1月', '差戻し', '160時間30分']);
    refileLoginAgent();
    expect($rows('agent.clients.contracts.show', $c))->toBe(['2027年1月', '差戻し', '152時間30分'])
        ->and($rows('agent.clients.contracts.show', $a))->toBe(['2027年1月', '差戻し', '160時間30分']);

    expect(refileErrors(refileSendRecords($c)))->toBe([SubmitWorkReport::NO_RECORDS])
        ->and(refileState($c)[0])->toBe('returned')
        ->and(refileErrors(refileSend($c, null, '150', '0')))->toBe([])
        ->and(refileHome($c))->toBe(['2027年1月の稼働報告 2027年1月1日〜2027年4月30日 案件A（会社X）']);
});

test('[U4-4] 稼働記録の和で出した報告が差し戻され、その月の記録がすべて外へ移ったときは、ホームに出ず、合計は今の記録の和のまま', function () {
    [$a, $c] = refileWorld();
    refileSendRecords($a);
    refileReturn($a);
    expect(refileHome($a))->toHaveCount(1);
    $a->workRecords()->update(['contract_id' => $c->id]);

    expect(refileHome($a))->toBe([])
        ->and(refileItem(refileHtml(refileReportUrl($a)), '月の合計'))->toBe('0時間0分');
});

test('[U4-5] 提出済みと確認済みの月は、合計もファイルも変えられない。確認済みが差し戻されると、また出し直せる', function () {
    [, $c] = refileWorld();
    refileSend($c, '1.pdf', '152', '30');
    $rejected = function () use ($c): void {
        $before = refileState($c);
        foreach ([null, '2.pdf'] as $file) {
            expect(refileErrors(refileSend($c, $file, '100', '0')))->toBe([SubmitWorkReport::ALREADY_SUBMITTED]);
        }
        expect(refileErrors(refileSendRecords($c)))->toBe([SubmitWorkReport::ALREADY_SUBMITTED])
            ->and(refileState($c))->toBe($before)
            ->and(refileFiles())->toBe([1, 1])
            ->and(refileTexts(refileHtml(refileFormUrl($c)), '//form'))->toBe([]);
    };
    $rejected();
    refileLoginAgent();
    expect(refileErrors(refileReview('agent.clients.work-reports', $c, 'confirm')))->toBe([])
        ->and(refileState($c)[0])->toBe('confirmed');
    $rejected();

    refileLoginAgent();
    refileReview('agent.clients.work-reports', $c, 'return');
    expect(refileErrors(refileSend($c, null, '100', '0')))->toBe([])
        ->and(array_slice(refileState($c), 0, 3))->toBe(['submitted', 6000, '1.pdf']);
});

test('[U4-6] 古い画面からの送信と、受け付けないファイルでの差し替えは拒否され、前の提出のファイルと合計が残る', function (?string $file) {
    [$a] = refileWorld();
    refileSend($a, '1.pdf', '160', '30');
    refileReturn($a);
    $key = refileTexts(refileHtml(refileFormUrl($a)), '//input[@name="opened_records"]/@value')[0] ?? '';
    // もう1つの画面で、同じ内容のまま出し直し、また差し戻される
    refileSend($a, null, '160', '30');
    refileReturn($a);
    $before = refileState($a);

    expect(refileErrors(refileSend($a, $file, '100', '0', key: $key)))->toBe([WorkReportRules::STALE])
        ->and(refileErrors(refileSend($a, '報告.pdf', '100', '0', content: '<!DOCTYPE html><html><body>x</body></html>')))->toBe([WorkReportFileRequest::UNSUPPORTED])
        ->and(refileState($a))->toBe($before)
        ->and(array_slice($before, 0, 3))->toBe(['returned', 9630, '1.pdf'])
        ->and(refileFiles())->toBe([1, 1])
        ->and(get(route('engineer.contracts.work-reports.file', [$a, '2027-01']))->assertOk()->streamedContent())->toBe(refileContent('1.pdf'));
})->with(['ファイルを選ぶ' => ['2.pdf'], 'ファイルを選ばない' => [null]]);

test('[U4-6] 受け取りに失敗した差し替えと、ほかの名前の欄に付けたファイルは、前のファイルで通さずに拒否し、前の提出のファイルと合計が残る', function (string $field, int $error, string $message) {
    [$a] = refileWorld();
    refileSend($a, '1.pdf', '160', '30');
    refileReturn($a);
    refileLogin($a);
    $before = refileState($a);
    $file = $error === UPLOAD_ERR_OK ? WorkReportUploads::upload('2.pdf', refileContent('2.pdf')) : new UploadedFile('', '2.pdf', null, $error, true);

    $html = (string) followingRedirects()->post(refileFormUrl($a), ['opened_records' => refileKey($a), 'hours' => '100', 'minutes' => '0', $field => $file])->assertOk()->getContent();

    expect(refileErrors($html))->toBe([$message])
        ->and(refileTexts($html, '//input[@name="hours"]/@value'))->toBe(['100'])
        ->and(refileState($a))->toBe($before)
        ->and(refileFiles())->toBe([1, 1])
        ->and(get(route('engineer.contracts.work-reports.file', [$a, '2027-01']))->assertOk()->streamedContent())->toBe(refileContent('1.pdf'));
})->with([
    '大きすぎる' => ['file', UPLOAD_ERR_INI_SIZE, '現場指定のファイルを受け取れませんでした。1つ 5MB までのファイルを1つ選んでください。'],
    '途中で切れた' => ['file', UPLOAD_ERR_PARTIAL, '現場指定のファイルを受け取れませんでした。1つ 5MB までのファイルを1つ選んでください。'],
    'サーバーが書けない' => ['file', UPLOAD_ERR_CANT_WRITE, WorkReportFileNotStoredException::MESSAGE],
    'ほかの名前の欄' => ['other', UPLOAD_ERR_OK, '1つ 5MB までのファイルを1つ選んでください。'],
]);

test('[U4-6] 差し替えのファイルを保存する場所を用意できなければ、入力の画面へ戻って伝え、前の提出のファイルと合計が残る', function () {
    [$a] = refileWorld();
    refileSend($a, '1.pdf', '160', '30');
    refileReturn($a);
    refileLogin($a);
    $before = refileState($a);
    $disk = Storage::disk(WorkReportFile::DISK);
    WorkReportUploads::breakDisk();

    $html = (string) followingRedirects()->post(refileFormUrl($a), ['opened_records' => refileKey($a), 'hours' => '100', 'minutes' => '0', 'file' => WorkReportUploads::upload('2.pdf', refileContent('2.pdf'))])->assertOk()->getContent();
    Storage::set(WorkReportFile::DISK, $disk);

    expect(refileErrors($html))->toBe([WorkReportFileNotStoredException::MESSAGE])
        ->and(refileTexts($html, '//input[@name="hours"]/@value'))->toBe(['100'])
        ->and(refileState($a))->toBe($before)
        ->and(refileFiles())->toBe([1, 1]);
});

test('[U4-7] 月の全部が契約の期間の外になった、記録の無いファイルの報告は、確認が拒否される。差し戻せるが、出し直せず、ホームにも出ない', function () {
    [, $c] = refileWorld();
    refileSend($c, '1.pdf', '40', '0', '2027-02');
    refileEnd($c, '2027-01-31');
    $before = refileState($c, '2027-02');

    refileLoginContact($c);
    expect(refileErrors(refileReview('client.work-reports', $c, 'confirm', '2027-02')))->toBe([ConfirmWorkReport::OUT_OF_PERIOD]);
    refileLoginAgent();
    $html = refileReview('agent.clients.work-reports', $c, 'confirm', '2027-02');
    expect(refileErrors($html))->toBe([ConfirmWorkReport::OUT_OF_PERIOD])
        ->and(refileState($c, '2027-02'))->toBe($before);
    $page = refileHtml(refileAgentUrl($c, '2027-02'));
    expect(implode(' ', refileTexts($page, '/p | //main//p')))->toContain('この契約の期間は 2027年1月1日〜2027年1月31日 です。2027年2月は全部の日が期間外なので、この稼働報告は確認できません。')
        ->and(refileTexts($page, '//button'))->toBe(['差し戻す']);

    expect(refileErrors(refileReview('agent.clients.work-reports', $c, 'return', '2027-02')))->toBe([])
        ->and(refileState($c, '2027-02')[0])->toBe('returned')
        ->and(refileErrors(refileSend($c, null, '40', '0', '2027-02')))->toBe([SubmitWorkReportWithFile::NO_DAY_IN_PERIOD])
        ->and(refileHome($c))->toBe([])
        // 本人の画面は、出し直せない理由を伝える
        ->and(refileTexts(refileHtml(refileReportUrl($c, '2027-02')), '//p[.="'.SubmitWorkReportWithFile::NO_DAY_IN_PERIOD.'"]'))->toHaveCount(1);
});

test('[U4-7] 契約の期間に1日でも掛かる月なら確認でき、差し戻されればホームに出る', function (string $end, string $month) {
    [, $c] = refileWorld();
    refileSend($c, '1.pdf', '40', '0', $month);
    refileEnd($c, $end);
    refileLoginAgent();
    expect(refileErrors(refileReview('agent.clients.work-reports', $c, 'confirm', $month)))->toBe([])
        ->and(refileState($c, $month)[0])->toBe('confirmed');

    refileReturn($c, $month);
    expect(refileHome($c))->toHaveCount(1);
})->with(['月の初日に終わる' => ['2027-02-01', '2027-02'], '月の途中に終わる' => ['2027-01-02', '2027-01']]);

test('[U4-7] 月の全部が期間の外かは、契約の開始の側でも見る', function (string $start, bool $outside) {
    [, $c] = refileWorld();
    refileSend($c, '1.pdf', '40', '0');
    refileReturn($c);
    $c->forceFill(['start_date' => $start])->save();

    expect(ConfirmWorkReport::isMonthOutOfPeriod($c->refresh(), CarbonImmutable::parse('2027-01-15')))->toBe($outside)
        ->and(refileHome($c))->toHaveCount($outside ? 0 : 1);
})->with([['2027-01-31', false], ['2027-02-01', true]]);

test('[U4-8] 稼働記録の和の報告とファイルの報告で、期間に合わないときのクライアント担当者の画面と拒否の文は、案件名・提出日時・ファイルの項目（ExecPlan 025 U1）のほかは同じになる', function () {
    [$a, $c] = refileWorld();
    refileRecord($a, '2027-02-09', '09:00:00', '10:00:00');
    refileSendRecords($a, '2027-02');
    refileSend($c, '名前の目印.pdf', '1', '0', '2027-02');
    foreach ([$a, $c] as $contract) {
        refileEnd($contract, '2027-01-31');
    }
    refileLoginContact($a);

    $pages = [];
    $rejected = [];
    foreach ([$a, $c] as $contract) {
        $html = refileHtml(route('client.work-reports.show', refileReport($contract, '2027-02')));
        $after = refileReview('client.work-reports', $contract, 'confirm', '2027-02');
        expect(refileTexts($html, '//button'))->toBe(['差し戻す'])
            ->and(refileErrors($after))->toBe([ConfirmWorkReport::OUT_OF_PERIOD]);
        foreach ([$html, $after] as $page) {
            foreach (['稼働記録の合計', '2月9日', ...($contract === $a ? ['名前の目印', 'ファイル', '.pdf'] : [])] as $hidden) {
                expect($page)->not->toContain($hidden);
            }
            expect(refileTexts($page, '//a[contains(@href, "/file")]'))->toBe($contract === $a ? [] : ['名前の目印.pdf']);
        }
        // ファイルの項目だけを除く
        $text = fn (string $page): string => str_replace(['案件A', '案件C', '現場指定のファイル '.(refileItem($page, '現場指定のファイル') ?? '').' '], ['案件', '案件', ''], implode(' ', refileTexts($page, '')));
        $pages[] = $text($html);
        $rejected[] = $text($after);
    }
    expect($pages[1])->toBe($pages[0])
        ->and($pages[0])->toContain(ConfirmWorkReport::OUT_OF_PERIOD)->toContain('1時間0分')
        ->and($rejected[1])->toBe($rejected[0]);
});

test('[U4-9] 月の全部が期間の外で、期間外の記録もあるファイルの報告は、エージェントの画面にだけ、確認の拒否の前も後も、その記録が出る', function () {
    [$a] = refileWorld();
    refileRecord($a, '2027-02-09', '09:00:00', '10:00:00');
    refileSend($a, '1.pdf', '40', '0', '2027-02');
    refileEnd($a, '2027-01-31');
    $records = fn (string $html): array => array_slice(refileTexts($html, '//section[h2="契約の期間外の稼働記録"]/p'), 1);

    refileLoginAgent();
    expect($records(refileHtml(refileAgentUrl($a, '2027-02'))))->toBe(['2月9日（火） 9:00〜10:00']);
    $after = refileReview('agent.clients.work-reports', $a, 'confirm', '2027-02');
    expect(refileErrors($after))->toBe([ConfirmWorkReport::OUT_OF_PERIOD.'「案件A」の契約の期間外の記録: 2月9日（火） 9:00〜10:00'])
        ->and($records($after))->toBe(['2月9日（火） 9:00〜10:00'])
        ->and(refileState($a, '2027-02')[0])->toBe('submitted');

    refileLoginContact($a);
    foreach ([refileHtml(route('client.work-reports.show', refileReport($a, '2027-02'))), refileReview('client.work-reports', $a, 'confirm', '2027-02')] as $html) {
        expect(preg_match('/2月9日|9:00/u', $html))->toBe(0);
    }
});

test('[U4-10] ファイルの報告でも、一部の記録が期間外なら確認が拒否され、どの記録かはエージェントの画面にだけ出る', function () {
    [$a] = refileWorld();
    refileSend($a, '1.pdf', '160', '30');
    refileEnd($a, '2027-01-28');

    refileLoginContact($a);
    $client = refileReview('client.work-reports', $a, 'confirm');
    expect(refileErrors($client))->toBe([ConfirmWorkReport::OUT_OF_PERIOD])
        ->and($client)->not->toContain('1月29日');
    refileLoginAgent();
    $agent = refileReview('agent.clients.work-reports', $a, 'confirm');
    expect(refileErrors($agent))->toBe([ConfirmWorkReport::OUT_OF_PERIOD.'「案件A」の契約の期間外の記録: 1月29日（金） 9:00〜12:00'])
        ->and(implode(' ', refileTexts($agent, '')))->not->toContain('全部の日が期間外')
        ->and(refileState($a)[0])->toBe('submitted');
});

test('提出前の月は、月の全部が契約の期間の外でも、エージェントの画面に報告を確認できない文を出さない', function () {
    [, $c] = refileWorld();
    refileLoginAgent();

    expect(implode(' ', refileTexts(refileHtml(refileAgentUrl($c, '2027-06')), '')))->not->toContain('全部の日が期間外');
});

test('ホーム・出し直しの画面・契約の詳細は、ファイルの差戻しが増えても問い合わせの数が変わらず、全列で読まない', function (string $screen) {
    [$a, $c] = refileWorld();
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    $counts = [];
    foreach ([['2026-12-01'], ['2026-11-01', '2026-10-01', '2026-09-01']] as $months) {
        foreach ($months as $month) {
            WorkReport::factory()->for($c)->createOne(['target_month' => $month])->forceFill(['status' => WorkReportStatus::Returned, 'work_report_file_id' => WorkReportFile::factory()->createOne()->id])->save();
        }
        $c->forceFill(['start_date' => '2026-09-01'])->save();
        refileLogin($a);
        $count = 0;
        NarrowSelect::assertNarrow(fn () => get(match ($screen) {
            'ホーム' => route('engineer.dashboard'),
            '出し直し' => refileFormUrl($c, '2026-12'),
            default => route('engineer.contracts.show', $c),
        })->assertOk(), ['contracts', 'work_reports', ...($screen === '出し直し' ? ['work_report_files'] : [])]);
        $counts[] = $count;
    }
    expect($counts[1])->toBe($counts[0]);
})->with(['ホーム', '出し直し', '契約の詳細']);
