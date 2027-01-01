<?php

use App\Actions\ConfirmWorkReport;
use App\Actions\EndContractEarly;
use App\Actions\SubmitWorkReport;
use App\Actions\WorkReportFileLimit;
use App\Actions\WorkReportRules;
use App\Enums\ContractPartyType;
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
use App\Models\WorkReportFile;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Support\NarrowSelect;
use Tests\Support\OpenedRows;
use Tests\Support\WorkReportUploads;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\followingRedirects;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\travelTo;

// クライアント担当者が、自社の稼働報告の、今の提出の現場指定のファイルを取り出す（ExecPlan 025 U1。work-record-and-report-design.md「7」、
// access-control-and-roles.md「4」の補足「6.4」）。テストの名前の先頭の [U1-n] は、ExecPlan の受け入れ条件の [U1] の n 行目。
// 「今」は2027年2月10日（水）10時0分（日本時間）。会社 X の案件 A に、エンジニア E の契約 A（1月1日〜4月30日）があり、1月の記録の和は690分
// （11時間30分）。担当者 P1・P2 は会社 X、Q は会社 Y、R は会社の結び付きが無いクライアント担当者、F は別のエンジニア

uses(RefreshDatabase::class);

/** 1つ目のファイルの中身。先頭が PDF で、途中に HTML を含む */
const CLIENT_FILE_CONTENT = "%PDF-1.4\n<html><body><script>alert(1)</script></body></html>\n%%EOF\n";

const CLIENT_FILE_WITHHELD = '稼働報告が出し直されるまで、取り出せません。';

const CLIENT_FILE_NOTE = '月の合計を確かめるためのファイルです。確定するのは、この画面の月の合計です。';

beforeEach(function () {
    Storage::fake(WorkReportFile::DISK);
    // 上限は PHP の設定で変わるので、動かす場所によらず Tulpa の上限で見る
    app()->instance(WorkReportFileLimit::class, new WorkReportFileLimit('100M', '100M'));
    travelTo(CarbonImmutable::parse('2027-02-10 10:00:00', 'Asia/Tokyo'));
});

/**
 * 契約と、その1月の記録（和は690分）。$beside を渡すと、同じ会社・同じエンジニアの契約にする
 */
function clientFileContract(string $title = '案件A', ?Contract $beside = null, ContractPartyType $type = ContractPartyType::AgentEngineer): Contract
{
    $client = $beside?->project()->sole()->client()->sole() ?? Client::factory()->createOne(['name' => '会社X']);
    $engineer = $beside?->engineer()->sole() ?? Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['name' => 'エンジニアE']))->createOne();
    $contract = Contract::factory()->for(Project::factory()->for($client)->state(['title' => $title]))->for($engineer)
        ->createOne(['contract_party_type' => $type, 'start_date' => '2027-01-01', 'end_date' => '2027-04-30']);
    WorkRecord::factory()->for($contract)->createOne(['work_date' => '2027-01-28', 'start_time' => '09:07:00', 'end_time' => '20:37:00']);

    return $contract;
}

/** $client の会社の担当者。null なら、会社の結び付きの無いクライアント担当者 */
function clientFileContact(?Client $client): User
{
    $user = User::factory()->clientContact()->createOne();
    if ($client !== null) {
        ClientContact::factory()->for($client)->for($user)->createOne();
    }

    return $user;
}

/** 契約の案件の会社の担当者 */
function clientFileP(Contract $contract): User
{
    return clientFileContact($contract->project()->sole()->client()->sole());
}

function clientFileReport(Contract $contract, string $month = '2027-01'): WorkReport
{
    return WorkReport::query()->whereBelongsTo($contract)->where('target_month', $month.'-01')->sole();
}

/**
 * E が提出する。$name が null で $minutes があれば、前のファイルのまま合計だけを直し、どちらも null なら稼働記録の和で出す
 */
function clientFileSubmit(Contract $contract, ?string $name, ?int $minutes, ?string $content = null, string $month = '2027-01'): void
{
    actingAs($contract->engineer()->sole()->user()->sole());
    $target = CarbonImmutable::parse($month.'-01');
    $input = ['opened_records' => SubmitWorkReport::openedKey(SubmitWorkReport::records($contract->id, $target), SubmitWorkReport::report($contract->id, $target))];
    if ($minutes !== null) {
        $input += ['hours' => (string) intdiv($minutes, 60), 'minutes' => (string) ($minutes % 60)];
    }
    if ($name !== null) {
        $input['file'] = WorkReportUploads::upload($name, $content ?? CLIENT_FILE_CONTENT);
    }
    $route = $minutes === null ? 'engineer.contracts.work-reports.store' : 'engineer.contracts.work-report-files.store';
    $html = (string) followingRedirects()->post(route($route, [$contract, $month]), $input)->assertOk()->getContent();

    expect(clientFileTexts($html, '//*[@role="alert"]'))->toBe([])
        ->and(clientFileReport($contract, $month)->status)->toBe(WorkReportStatus::Submitted);
}

function clientFileUrl(WorkReport|int $report): string
{
    return route('client.work-reports.file', $report);
}

/**
 * 本文の枠の中で、XPath に当たる要素の文字
 *
 * @return list<string>
 */
function clientFileTexts(string $html, string $xpath): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query('//main'.$xpath) ?: [] as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $node->nodeValue));
    }

    return $texts;
}

function clientFileHtml(string $url): string
{
    return (string) get($url)->assertOk()->getContent();
}

/** 担当者の詳細の画面 */
function clientFileShow(WorkReport $report): string
{
    return clientFileHtml(route('client.work-reports.show', $report));
}

function clientFileItem(string $html, string $term): ?string
{
    return clientFileTexts($html, "//dt[.=\"{$term}\"]/following-sibling::dd[1]")[0] ?? null;
}

/**
 * 取り出しのリンク（URL => 名前）
 *
 * @return array<string, string>
 */
function clientFileLinks(string $html): array
{
    $links = '//a[contains(@href, "/file")]';

    return array_combine(clientFileTexts($html, $links.'/@href'), clientFileTexts($html, $links));
}

/**
 * ログインしている人の画面の値で、確認か差戻しを送り、移り先の HTML を返す
 */
function clientFileReview(WorkReport $report, string $action, ?string $openedKey = null, string $prefix = 'client.work-reports'): string
{
    $openedKey ??= WorkReportRules::openedKey(WorkReport::query()->withLatestEventId()->findOrFail($report->id));

    return (string) followingRedirects()->post(route("{$prefix}.{$action}", $report), ['opened_report' => $openedKey, 'comment' => '見直してください'])->assertOk()->getContent();
}

/** エージェントが差し戻す */
function clientFileReturnByAgent(WorkReport $report): void
{
    actingAs(User::factory()->agent()->createOne());
    clientFileReview($report, 'return', prefix: 'agent.clients.work-reports');
    expect($report->refresh()->status)->toBe(WorkReportStatus::Returned);
}

test('[U1-1] 一覧から開いた詳細に合計とファイルの名前が出て、取り出すと送ったものと同じになる。確認すると合計が確定し、同じ会社の2人とも、その後も取り出せる', function () {
    $a = clientFileContract();
    clientFileSubmit($a, '1月報告.pdf', 9630);
    $report = clientFileReport($a);
    [$p1, $p2] = [clientFileP($a), clientFileP($a)];
    actingAs($p1);

    $url = clientFileTexts(clientFileHtml('/client'), '//tbody//a[.="2027年1月"]/@href')[0] ?? '';
    $html = clientFileHtml($url);
    expect(clientFileItem($html, '月の合計'))->toBe('160時間30分')
        ->and(clientFileLinks($html))->toBe([clientFileUrl($report) => '1月報告.pdf'])
        // 確定するのは画面の合計であることを添える
        ->and(clientFileItem($html, '現場指定のファイル'))->toBe('1月報告.pdf '.CLIENT_FILE_NOTE)
        ->and(get(clientFileUrl($report))->assertOk()->streamedContent())->toBe(CLIENT_FILE_CONTENT);

    $confirmed = clientFileReview($report, 'confirm', clientFileTexts($html, '//input[@name="opened_report"]/@value')[0] ?? '');
    expect(clientFileLinks($confirmed))->toBe([clientFileUrl($report) => '1月報告.pdf'])
        ->and(clientFileItem($confirmed, '状態'))->toBe('確認済み')
        ->and($report->refresh()->only(['status', 'total_minutes']))->toBe(['status' => WorkReportStatus::Confirmed, 'total_minutes' => 9630]);
    foreach ([$p1, $p2] as $user) {
        actingAs($user);
        expect(clientFileLinks(clientFileShow($report)))->toBe([clientFileUrl($report) => '1月報告.pdf'])
            ->and(get(clientFileUrl($report))->assertOk()->streamedContent())->toBe(CLIENT_FILE_CONTENT);
    }
});

test('[U1-2] 取り出せるのは、自社の担当者が、提出済みと確認済みのファイルの報告を開いたときだけ。ほかの会社と渡さない状態は 404、ほかのロールは 403、未ログインはログイン画面へ送られる', function (ContractPartyType $type, string $state, bool $available) {
    $a = clientFileContract(type: $type);
    clientFileSubmit($a, '1月報告.pdf', 9630);
    $report = clientFileReport($a);
    if ($state === '稼働記録の和') {
        clientFileReturnByAgent($report);
        clientFileSubmit($a, null, null);
    } elseif ($state !== '提出前') {
        $report->forceFill(['status' => WorkReportStatus::from($state)])->save();
    }
    $url = clientFileUrl($state === '提出前' ? $report->id + 1000 : $report);

    Auth::logout();
    get($url)->assertRedirect('/login');

    // 同じ会社の ClientContact に結び付いていても、ロールが違えば渡さない
    $agentWithContact = User::factory()->agent()->createOne();
    ClientContact::factory()->for($a->project()->sole()->client()->sole())->for($agentWithContact)->createOne();
    $statuses = [];
    foreach ([
        'P1' => clientFileP($a),
        'P2' => clientFileP($a),
        'Q' => clientFileContact(Client::factory()->createOne(['name' => '会社Y'])),
        'R' => clientFileContact(null),
        'E' => $a->engineer()->sole()->user()->sole(),
        'F' => Engineer::factory()->for(User::factory()->engineerRoleOnly())->createOne()->user()->sole(),
        'エージェント' => User::factory()->agent()->createOne(),
        '会社に結び付いたエージェント' => $agentWithContact,
        'オーナー' => User::factory()->owner()->createOne(),
    ] as $name => $user) {
        actingAs($user);
        $response = get($url);
        $statuses[$name] = $response->getStatusCode();
        if ($statuses[$name] === 200) {
            expect($response->streamedContent())->toBe(CLIENT_FILE_CONTENT);
        }
    }

    $own = $available ? 200 : 404;
    expect($statuses)->toBe([
        'P1' => $own, 'P2' => $own, 'Q' => 404, 'R' => 404,
        'E' => 403, 'F' => 403, 'エージェント' => 403, '会社に結び付いたエージェント' => 403, 'オーナー' => 403,
    ]);
})->with([
    'agent_engineer' => [ContractPartyType::AgentEngineer],
    'client_engineer_direct' => [ContractPartyType::ClientEngineerDirect],
])->with([
    '提出済み' => ['submitted', true],
    '差戻し' => ['returned', false],
    '確認済み' => ['confirmed', true],
    '今の提出が稼働記録の和' => ['稼働記録の和', false],
    '提出前' => ['提出前', false],
]);

test('[U1-3] 取り出せる状態は提出済みと確認済みだけで、どの状態でも、画面のリンクと取り出しが揃う', function () {
    $a = clientFileContract();
    clientFileSubmit($a, '1月報告.pdf', 9630);
    $report = clientFileReport($a);
    actingAs(clientFileP($a));

    $available = [];
    foreach (WorkReportStatus::cases() as $status) {
        $report->forceFill(['status' => $status])->save();
        $html = clientFileShow($report);
        $code = get(clientFileUrl($report))->getStatusCode();
        expect($code)->toBe(clientFileLinks($html) === [] ? 404 : 200)
            ->and(str_contains($html, '1月報告'))->toBe($code === 200);
        if ($code === 200) {
            $available[] = $status;
        }
    }
    expect($available)->toBe([WorkReportStatus::Submitted, WorkReportStatus::Confirmed]);
});

test('[U1-4] 404 の本文とヘッダーは、他社の報告・無い報告・差戻しの報告・ファイルの無い報告で同じで、ファイルの名前は出ない', function (bool $json) {
    config(['app.debug' => false]);
    $a = clientFileContract();
    $c = clientFileContract('案件C', $a);
    $other = clientFileContract('他社の案件');
    clientFileSubmit($a, '名前の目印.pdf', 9630);
    clientFileSubmit($c, null, null);
    clientFileSubmit($other, '名前の目印.pdf', 9630);
    clientFileReturnByAgent(clientFileReport($a));
    actingAs(clientFileP($a));

    $bodies = [];
    $headers = [];
    foreach ([
        '他社' => clientFileReport($other),
        '無い' => clientFileReport($other)->id + 1000,
        '差戻し' => clientFileReport($a),
        'ファイルが無い' => clientFileReport($c),
    ] as $name => $report) {
        $url = clientFileUrl($report);
        $response = ($json ? getJson($url) : get($url))->assertNotFound();
        $bodies[$name] = (string) $response->getContent();
        // 毎回変わるもの（日時と、暗号化したクッキー）は除く
        $headers[$name] = array_diff_key($response->headers->all(), ['date' => true, 'set-cookie' => true]);
        expect($bodies[$name])->not->toContain('名前の目印')
            ->and($response->headers->get('Content-Disposition'))->toBeNull();
    }
    expect(array_unique($headers, SORT_REGULAR))->toHaveCount(1)
        ->and($headers['無い'])->toHaveKeys(['content-type', 'cache-control'])
        ->and(array_unique($bodies))->toHaveCount(1)
        ->and($bodies['無い'])->toContain($json ? 'message' : 'ページが無いか、開けないページです。');
})->with(['画面' => [false], 'JSON' => [true]]);

test('[U1-5] 応答は、保存のときに確かめた種類で、開かずに保存させ、残させない。記号と見えない文字を含む名前でも取り出せる', function (string $name, string $shown, string $content, string $type) {
    $a = clientFileContract();
    clientFileSubmit($a, $name, 9630, $content);
    $file = WorkReportFile::query()->sole();
    actingAs(clientFileP($a));
    expect(array_values(clientFileLinks(clientFileShow(clientFileReport($a)))))->toBe([$shown]);

    $response = get(clientFileUrl(clientFileReport($a)))->assertOk();

    preg_match("/\\A(\\w+); filename=([\\w.-]+); filename\\*=utf-8''(\\S+)\\z/", (string) $response->headers->get('Content-Disposition'), $matches);
    expect($response->streamedContent())->toBe($content)
        ->and($response->headers->get('Content-Type'))->toBe($type)
        ->and([$matches[1] ?? '', $matches[2] ?? '', rawurldecode($matches[3] ?? '')])->toBe(['attachment', 'work-report-2027-01.'.pathinfo($shown, PATHINFO_EXTENSION), $shown])
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($response->headers->hasCacheControlDirective('private'))->toBeTrue()
        ->and($response->headers->hasCacheControlDirective('public'))->toBeFalse()
        // 保存した場所は、ヘッダーにも出さない
        ->and((string) $response->headers)->not->toContain(basename($file->path))
        ->and((string) $response->headers)->not->toContain(WorkReportFile::DIRECTORY);
})->with([
    'HTML を含む PDF' => ['1月報告.pdf', '1月報告.pdf', CLIENT_FILE_CONTENT, 'application/pdf'],
    'Excel' => ['1月報告.xlsx', '1月報告.xlsx', WorkReportUploads::xlsx(), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
    '記号' => ['1月／報告%"最終".pdf', '1月／報告%"最終".pdf', CLIENT_FILE_CONTENT, 'application/pdf'],
    '改行と、文字の向きを変える記号' => ["1月\r\n報\u{202E}告\u{2066}.pdf", '1月報告.pdf', CLIENT_FILE_CONTENT, 'application/pdf'],
]);

test('[U1-6] 差し戻すと、名前とリンクが消えて、出し直されるまで取り出せないことが出る。合計は残り、前に開いた画面のリンクも 404 になる', function () {
    $a = clientFileContract();
    clientFileSubmit($a, '1月報告.pdf', 9630);
    $report = clientFileReport($a);
    actingAs(clientFileP($a));
    $link = array_key_first(clientFileLinks(clientFileShow($report)));

    foreach ([clientFileReview($report, 'return'), clientFileShow($report)] as $html) {
        expect(clientFileItem($html, '状態'))->toBe('差戻し')
            ->and(clientFileItem($html, '現場指定のファイル'))->toBe(CLIENT_FILE_WITHHELD)
            ->and(clientFileItem($html, '月の合計'))->toBe('160時間30分')
            ->and(clientFileLinks($html))->toBe([])
            ->and($html)->not->toContain('1月報告')
            ->and($html)->not->toContain('.pdf')
            ->and($html)->not->toContain(CLIENT_FILE_NOTE);
    }
    get((string) $link)->assertNotFound();
});

test('[U1-7] 別のファイルで出し直すと、画面も取り出しも新しいファイルになり、前のファイルは名前も中身も出ない', function () {
    $a = clientFileContract();
    clientFileSubmit($a, '1月報告.pdf', 9630);
    $first = WorkReportFile::query()->sole();
    $report = clientFileReport($a);
    $p1 = clientFileP($a);
    actingAs($p1);
    clientFileReview($report, 'return');
    $second = WorkReportUploads::pdf(200);
    clientFileSubmit($a, '1月報告-2.pdf', 9480, $second);
    actingAs($p1);

    $html = clientFileShow($report);
    expect(clientFileLinks($html))->toBe([clientFileUrl($report) => '1月報告-2.pdf'])
        ->and(clientFileItem($html, '月の合計'))->toBe('158時間0分');
    foreach (['', "?file={$first->id}", "?work_report_file_id={$first->id}", "?version={$first->id}"] as $query) {
        expect(get(clientFileUrl($report).$query)->assertOk()->streamedContent())->toBe($second);
    }
    foreach (["/{$first->id}", '/1', 's', "s/{$first->id}"] as $suffix) {
        get(clientFileUrl($report).$suffix)->assertNotFound();
    }
    foreach ([$html, clientFileHtml('/client'), clientFileReview($report, 'confirm')] as $page) {
        expect($page)->not->toContain('1月報告.pdf');
    }
});

test('[U1-8] ファイルを替えずに合計だけを直して出し直すと、同じファイルをまた取り出せる', function () {
    $a = clientFileContract();
    clientFileSubmit($a, '1月報告.pdf', 9630);
    $report = clientFileReport($a);
    $p1 = clientFileP($a);
    clientFileReturnByAgent($report);
    actingAs($p1);
    get(clientFileUrl($report))->assertNotFound();

    clientFileSubmit($a, null, 9480);
    actingAs($p1);
    $html = clientFileShow($report);
    expect(clientFileItem($html, '月の合計'))->toBe('158時間0分')
        ->and(clientFileLinks($html))->toBe([clientFileUrl($report) => '1月報告.pdf'])
        ->and(get(clientFileUrl($report))->assertOk()->streamedContent())->toBe(CLIENT_FILE_CONTENT)
        ->and(WorkReportFile::query()->count())->toBe(1);
});

test('[U1-9] 稼働記録の和で出し直すと、ファイルに触れる表示が消え、初めから稼働記録の和で出した報告の画面と、案件名と報告の番号のほかは同じになる', function () {
    $a = clientFileContract();
    $c = clientFileContract('案件C', $a);
    clientFileSubmit($a, '1月報告.pdf', 9630);
    clientFileReturnByAgent(clientFileReport($a));
    clientFileSubmit($a, null, null);
    clientFileSubmit($c, null, null);
    actingAs(clientFileP($a));

    $pages = [];
    foreach ([$a, $c] as $contract) {
        $report = clientFileReport($contract);
        $html = clientFileShow($report);
        expect(clientFileItem($html, '月の合計'))->toBe('11時間30分')
            ->and(preg_match('/ファイル|1月報告|\.pdf|\/file/u', $html))->toBe(0);
        get(clientFileUrl($report))->assertNotFound();
        // 属性も含む HTML で比べる。違ってよいのは、案件名・報告の番号・最後の履歴の番号・CSRF のトークン
        $key = WorkReportRules::openedKey(WorkReport::query()->withLatestEventId()->findOrFail($report->id));
        $pages[] = preg_replace('/name="_token" value="[^"]*"/', '', str_replace(
            [$contract->project()->sole()->title, "value=\"{$key}\"", "/client/work-reports/{$report->id}/"],
            ['案件', 'value=""', '/client/work-reports/0/'],
            substr($html, (int) strpos($html, '<main')),
        ));
    }
    expect($pages[0])->toBe($pages[1]);
});

test('[U1-10] エージェントが確認済みを差し戻すと取り出せなくなり、出し直されると、また取り出せる', function () {
    $a = clientFileContract();
    clientFileSubmit($a, '1月報告.pdf', 9630);
    $report = clientFileReport($a);
    $p1 = clientFileP($a);
    actingAs($p1);
    clientFileReview($report, 'confirm');
    get(clientFileUrl($report))->assertOk();

    clientFileReturnByAgent($report);
    actingAs($p1);
    get(clientFileUrl($report))->assertNotFound();
    expect(clientFileItem(clientFileShow($report), '現場指定のファイル'))->toBe(CLIENT_FILE_WITHHELD);

    clientFileSubmit($a, null, 9630);
    actingAs($p1);
    expect(get(clientFileUrl($report))->assertOk()->streamedContent())->toBe(CLIENT_FILE_CONTENT);
});

test('[U1-11] 画面を開いた後に差戻しと別のファイルでの再提出があると、合計が同じでも、古い画面からの確認は拒否される', function () {
    $a = clientFileContract();
    clientFileSubmit($a, '1月報告.pdf', 9630);
    $report = clientFileReport($a);
    $p1 = clientFileP($a);
    actingAs($p1);
    $openedKey = clientFileTexts(clientFileShow($report), '//input[@name="opened_report"]/@value')[0] ?? '';
    clientFileReturnByAgent($report);
    clientFileSubmit($a, '1月報告-2.pdf', 9630, WorkReportUploads::pdf());
    actingAs($p1);

    $html = clientFileReview($report, 'confirm', $openedKey);
    expect(clientFileTexts($html, '//*[@role="alert"]'))->toBe([WorkReportRules::STALE])
        ->and(array_values(clientFileLinks($html)))->toBe(['1月報告-2.pdf'])
        ->and($report->refresh()->status)->toBe(WorkReportStatus::Submitted);
});

test('[U1-12] 詳細に、稼働記録の合計・日付・時刻と保存した場所は出ない。一覧には、ファイルの名前も、ファイルがあることも出ない', function () {
    $a = clientFileContract();
    clientFileSubmit($a, '名前の目印.pdf', 9630);
    $file = WorkReportFile::query()->sole();
    actingAs(clientFileP($a));

    $detail = clientFileShow(clientFileReport($a));
    $list = clientFileHtml('/client');
    expect($detail)->toContain('名前の目印.pdf')
        ->and($list)->toContain('160時間30分');
    foreach ([$detail, $list] as $html) {
        foreach (['11時間30分', '稼働記録の合計', '1月28日', '2027-01-28', '9:07', '20:37', $file->path, basename($file->path), WorkReportFile::DIRECTORY] as $hidden) {
            expect($html)->not->toContain($hidden);
        }
    }
    // 短い数字は、CSRF のトークンと偶然に一致しうるので、本文の文字で見る
    expect(implode(' ', [...clientFileTexts($detail, ''), ...clientFileTexts($list, '')]))->not->toContain('690');
    foreach (['名前の目印', 'ファイル', '.pdf', 'PDF', '/file'] as $hidden) {
        expect($list)->not->toContain($hidden);
    }
});

test('[U1-13] 途中終了で期間に合わなくなったファイルの報告は、確認できない理由の文が稼働記録の和の報告と同じで、どの記録かは出ない。ファイルは取り出せて、差戻しもできる', function () {
    $a = clientFileContract();
    $c = clientFileContract('案件C', $a);
    foreach ([$a, $c] as $index => $contract) {
        WorkRecord::factory()->for($contract)->createOne(['work_date' => '2027-02-09', 'start_time' => ['09:00:00', '10:00:00'][$index], 'end_time' => ['10:00:00', '11:00:00'][$index]]);
    }
    clientFileSubmit($a, '2月報告.pdf', 9630, month: '2027-02');
    clientFileSubmit($c, null, null, month: '2027-02');
    foreach ([$a, $c] as $contract) {
        app(EndContractEarly::class)->handle($contract->refresh(), OpenedRows::key($contract), CarbonImmutable::parse('2027-01-31'));
    }
    $report = clientFileReport($a, '2027-02');
    actingAs(clientFileP($a));

    foreach ([$report, clientFileReport($c, '2027-02')] as $target) {
        $html = clientFileShow($target);
        expect(clientFileTexts($html, '//p[.="'.ConfirmWorkReport::OUT_OF_PERIOD.'"]'))->toHaveCount(1)
            ->and(clientFileTexts($html, '//button'))->toBe(['差し戻す'])
            ->and(preg_match('/2月9日|2027-02-09|9:00|1時間0分/u', implode(' ', [...clientFileTexts($html, ''), $html])))->toBe($target->is($report) ? 0 : 1);
    }
    expect(get(clientFileUrl($report))->assertOk()->streamedContent())->toBe(CLIENT_FILE_CONTENT)
        ->and(clientFileTexts(clientFileReview($report, 'return'), '//*[@role="alert"]'))->toBe([])
        ->and($report->refresh()->status)->toBe(WorkReportStatus::Returned);
});

test('[U1-14] 保存した場所にファイルが無ければ、成功の応答を返さず、報告が分かる記録をログに残す。保存した場所は画面に出さず、詳細の画面は開ける', function () {
    config(['app.debug' => false]);
    $a = clientFileContract();
    clientFileSubmit($a, '1月報告.pdf', 9630);
    $report = clientFileReport($a);
    $file = WorkReportFile::query()->sole();
    Storage::disk(WorkReportFile::DISK)->delete($file->path);
    actingAs(clientFileP($a));
    $logs = [];
    Log::listen(function (MessageLogged $log) use (&$logs): void {
        $logs[] = [$log->level, $log->context];
    });

    $response = get(clientFileUrl($report))->assertStatus(500);

    expect($response->headers->get('Content-Disposition'))->toBeNull()
        ->and((string) $response->getContent())->not->toContain(basename($file->path))
        ->and($logs)->toBe([['error', ['work_report_id' => $report->id, 'work_report_file_id' => $file->id, 'path' => $file->path]]])
        ->and(array_values(clientFileLinks(clientFileShow($report))))->toBe(['1月報告.pdf']);
});

test('[U1-15] 詳細と取り出しは、提出と差戻しの履歴が増えても問い合わせの数が変わらず、全列で読まない', function (string $target) {
    $a = clientFileContract();
    clientFileSubmit($a, '1月報告.pdf', 9630);
    $report = clientFileReport($a);
    $p1 = clientFileP($a);
    $counts = [];
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    foreach ([1, 4] as $added) {
        for ($i = 0; $i < $added; $i++) {
            actingAs($p1);
            clientFileReview($report, 'return');
            clientFileSubmit($a, "差し替え{$added}-{$i}.pdf", 9630);
        }
        // 前の要求で読んだ関連を持ち越さないよう、ユーザーを読み直す
        actingAs(User::query()->findOrFail($p1->id));
        $count = 0;
        NarrowSelect::assertNarrow(
            fn () => get($target === '詳細' ? route('client.work-reports.show', $report) : clientFileUrl($report))->assertOk(),
            ['work_reports', 'contracts', 'projects', 'client_contacts', 'work_report_files', ...($target === '詳細' ? ['work_report_events', 'work_records'] : [])],
        );
        $counts[] = $count;
    }
    expect($counts[1])->toBe($counts[0])
        ->and(WorkReportEvent::query()->count())->toBe(11);
})->with(['詳細', '取り出し']);

test('[U1-15] 詳細は、ファイルの名前だけを、報告と同じトランザクションの中で読む。取り出せない報告では、ファイルを読まない', function (WorkReportStatus $status, int $reads) {
    $a = clientFileContract();
    clientFileSubmit($a, '1月報告.pdf', 9630);
    $report = clientFileReport($a);
    $report->forceFill(['status' => $status])->save();
    actingAs(clientFileP($a));
    $outside = DB::transactionLevel();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        if (str_contains($query->sql, 'from `work_report_files`')) {
            $queries[] = [DB::transactionLevel(), str_contains($query->sql, 'path')];
        }
    });

    clientFileShow($report);

    expect($queries)->toBe(array_fill(0, $reads, [$outside + 1, false]));
})->with([[WorkReportStatus::Submitted, 1], [WorkReportStatus::Confirmed, 1], [WorkReportStatus::Returned, 0]]);
