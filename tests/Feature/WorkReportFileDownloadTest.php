<?php

use App\Actions\SubmitWorkReport;
use App\Enums\ContractPartyType;
use App\Enums\UserRole;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Support\NarrowSelect;
use Tests\Support\WorkReportUploads;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\followingRedirects;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;

// 提出に使った現場指定のファイルの取り出しと、2つの合計を並べる画面（ExecPlan 022 U3。work-record-and-report-design.md「7」、
// hosting-and-operations-constraints.md「3.3」）。テストの名前の先頭の [U3-n] は、ExecPlan の受け入れ条件の [U3] の n 行目。提出は WorkReportFileSubmissionTest が見る。
// 「今」は2027年2月10日（水）10時0分（日本時間）。エンジニア E に、同じ会社の案件の agent_engineer の契約 A と C（1月1日〜4月30日）があり、
// A の1月の記録の和は690分（11時間30分）。C に記録は無い

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake(WorkReportFile::DISK);
    travelTo(CarbonImmutable::parse('2027-02-10 10:00:00', 'Asia/Tokyo'));
});

/** E が送るファイルの中身。先頭が PDF で、途中に HTML を含む */
const DOWNLOAD_CONTENT = "%PDF-1.4\n<html><body><script>alert(1)</script></body></html>\n%%EOF\n";

/**
 * @return array{Engineer, Contract, Contract}
 */
function downloadWorld(): array
{
    $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly())->createOne();
    $client = Client::factory()->createOne(['name' => '会社X']);
    $contracts = [];
    foreach (['案件A', '案件C'] as $title) {
        $contracts[] = Contract::factory()->for(Project::factory()->for($client)->state(['title' => $title]))->for($engineer)
            ->createOne(['contract_party_type' => ContractPartyType::AgentEngineer, 'start_date' => '2027-01-01', 'end_date' => '2027-04-30']);
    }
    WorkRecord::factory()->for($contracts[0])->createOne(['work_date' => '2027-01-28', 'start_time' => '09:00:00', 'end_time' => '20:30:00']);

    return [$engineer, ...$contracts];
}

/**
 * E が1月を、ファイルと 160時間30分で提出する。戻り値はその提出のファイル
 */
function downloadSubmit(Contract $contract, string $name = '報告.pdf', string $content = DOWNLOAD_CONTENT, string $month = '2027-01'): WorkReportFile
{
    actingAs($contract->engineer()->sole()->user()->sole());
    $target = CarbonImmutable::parse($month.'-01');
    post(route('engineer.contracts.work-report-files.store', [$contract, $month]), [
        'opened_records' => SubmitWorkReport::openedKey(SubmitWorkReport::records($contract->id, $target), SubmitWorkReport::report($contract->id, $target)),
        'file' => WorkReportUploads::upload($name, $content),
        'hours' => '160',
        'minutes' => '30',
    ])->assertSessionHasNoErrors();

    return WorkReportFile::query()->latest('id')->firstOrFail();
}

/**
 * E が1月を、稼働記録の和で提出する
 */
function downloadSubmitRecords(Contract $contract): void
{
    actingAs($contract->engineer()->sole()->user()->sole());
    $target = CarbonImmutable::parse('2027-01-01');
    post(route('engineer.contracts.work-reports.store', [$contract, '2027-01']), [
        'opened_records' => SubmitWorkReport::openedKey(SubmitWorkReport::records($contract->id, $target), SubmitWorkReport::report($contract->id, $target)),
    ])->assertSessionHasNoErrors();
}

function downloadReturned(Contract $contract): void
{
    WorkReport::query()->whereBelongsTo($contract)->sole()->forceFill(['status' => WorkReportStatus::Returned])->save();
}

function downloadLogin(UserRole $role): User
{
    $user = User::factory()->createOne(['role' => $role]);
    actingAs($user);

    return $user;
}

/**
 * A の案件の会社の担当者 P でログインする
 */
function downloadLoginContact(Contract $contract): void
{
    $user = User::factory()->clientContact()->createOne();
    ClientContact::factory()->for($contract->project()->sole()->client()->sole())->for($user)->createOne();
    actingAs($user);
}

function downloadEngineerUrl(Contract $contract, string $month = '2027-01'): string
{
    return route('engineer.contracts.work-reports.file', [$contract, $month]);
}

function downloadAgentUrl(Contract $contract, WorkReportFile|int $file, string $month = '2027-01'): string
{
    return route('agent.clients.contracts.work-reports.files.show', [$contract, $month, $file]);
}

function downloadPageUrl(string $role, Contract $contract): string
{
    return route($role === 'エンジニア' ? 'engineer.contracts.work-reports.show' : 'agent.clients.contracts.work-reports.show', [$contract, '2027-01']);
}

/**
 * 画面の本文の枠の中で、XPath に当たる要素の文字
 *
 * @return list<string>
 */
function downloadTexts(string $html, string $xpath): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query('//main'.$xpath) ?: [] as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $node->nodeValue));
    }

    return $texts;
}

function downloadHtml(string $url): string
{
    return (string) get($url)->assertOk()->getContent();
}

/**
 * Content-Disposition の、全角の名前（filename*）と、古い環境向けの名前（filename）
 *
 * @return array{string, string, string}
 */
function downloadDisposition(?string $header): array
{
    // 古い環境向けの名前は、記号が無いので引用符が付かない
    preg_match("/\\A(\\w+); filename=([\\w.-]+); filename\\*=utf-8''(\\S+)\\z/", (string) $header, $matches);

    return [$matches[1] ?? '', rawurldecode($matches[3] ?? ''), $matches[2] ?? ''];
}

test('[U3-1][U3-2] 本人・エージェント・オーナーは、月の画面のリンクからファイルを取り出せて、送ったものと同じになる。応答は、開かずに保存させ、残させない', function (string $role, string $name, string $content, string $type) {
    [, $a] = downloadWorld();
    downloadSubmit($a, $name, $content);
    if ($role !== 'エンジニア') {
        downloadLogin($role === 'オーナー' ? UserRole::Owner : UserRole::Agent);
    }

    $links = downloadTexts(downloadHtml(downloadPageUrl($role, $a)), '//a[.="'.$name.'"]/@href');
    expect(array_unique($links))->toHaveCount(1);
    $response = get($links[0] ?? '')->assertOk();

    expect($response->streamedContent())->toBe($content)
        ->and($response->headers->get('Content-Type'))->toBe($type)
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and(downloadDisposition($response->headers->get('Content-Disposition')))->toBe(['attachment', $name, 'work-report-2027-01.'.pathinfo($name, PATHINFO_EXTENSION)])
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($response->headers->hasCacheControlDirective('private'))->toBeTrue()
        ->and($response->headers->hasCacheControlDirective('public'))->toBeFalse();
})->with(['エンジニア', 'エージェント', 'オーナー'])->with([
    'HTML を含む PDF' => ['報告.pdf', DOWNLOAD_CONTENT, 'application/pdf'],
    'Excel' => ['報告.xlsx', WorkReportUploads::xlsx(), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
]);

test('[U3-3] 記号・長い名前・見えない文字を含む名前でも、提出と取り出しが通り、画面と取り出しの名前が同じになる', function (string $name, string $shown) {
    [, $a] = downloadWorld();
    $file = downloadSubmit($a, $name);

    expect(downloadTexts(downloadHtml(downloadPageUrl('エンジニア', $a)), '//a[contains(@href, "/file")][not(contains(@href, "work-report-files"))]'))->toBe([$shown]);
    $own = get(downloadEngineerUrl($a))->assertOk();
    downloadLogin(UserRole::Agent);
    expect(downloadTexts(downloadHtml(downloadPageUrl('エージェント', $a)), '//a[contains(@href, "/files/")]'))->toBe([$shown, $shown]);
    foreach ([$own, get(downloadAgentUrl($a, $file))->assertOk()] as $response) {
        expect(downloadDisposition($response->headers->get('Content-Disposition')))->toBe(['attachment', $shown, 'work-report-2027-01.pdf'])
            ->and($response->streamedContent())->toBe(DOWNLOAD_CONTENT);
    }
})->with([
    '記号' => ['1月／報告%"最終".pdf', '1月／報告%"最終".pdf'],
    '300文字' => [str_repeat('長', 296).'.pdf', str_repeat('長', 251).'.pdf'],
    '見えない文字' => ["1月\r\n報\u{202E}告\u{0007}\u{2028}.pdf\u{200F}", '1月報告.pdf'],
]);

test('[U3-3] 区切りの文字が入った名前が DB にあっても、例外にならずに取り出せる', function () {
    [, $a] = downloadWorld();
    downloadSubmit($a)->forceFill(['name' => '1月/報告\\最終.pdf'])->save();

    expect(downloadDisposition(get(downloadEngineerUrl($a))->assertOk()->headers->get('Content-Disposition'))[1])->toBe('1月_報告_最終.pdf');
});

test('[U3-4] 本人の URL は、自分の契約の、その月の、今の提出のファイルだけを返す', function () {
    [$engineer, $a, $c] = downloadWorld();
    $file = downloadSubmit($a);

    // C には報告が無い。A のファイルを指す値を足しても変わらない
    foreach (['', '?file='.$file->id, '/'.$file->id] as $suffix) {
        get(downloadEngineerUrl($c).$suffix)->assertNotFound();
    }
    downloadSubmit($c, 'C.pdf', WorkReportUploads::pdf());
    expect(get(downloadEngineerUrl($c).'?file='.$file->id)->assertOk()->streamedContent())->toBe(WorkReportUploads::pdf());
    // 違う月と、年月の形でない月
    get(downloadEngineerUrl($a, '2027-02'))->assertNotFound();
    get(downloadEngineerUrl($a, '2027-13'))->assertNotFound();

    // ほかのエンジニア F
    actingAs(Engineer::factory()->for(User::factory()->engineerRoleOnly())->createOne()->user()->sole());
    get(downloadEngineerUrl($a))->assertNotFound();

    // 差し替えた後は、新しいものだけ
    downloadReturned($a);
    downloadSubmit($a, '新.pdf', WorkReportUploads::pdf(200));
    expect(get(downloadEngineerUrl($a))->assertOk()->streamedContent())->toBe(WorkReportUploads::pdf(200));
    downloadReturned($a);
    downloadSubmitRecords($a);
    get(downloadEngineerUrl($a))->assertNotFound();
    expect($engineer->contracts()->count())->toBe(2);
});

test('[U3-4] エージェント用の URL は、その契約のその月の提出に使ったファイルだけを返し、差し替える前のものも取り出せる', function (UserRole $role) {
    [, $a, $c] = downloadWorld();
    $old = downloadSubmit($a);
    downloadReturned($a);
    $new = downloadSubmit($a, '新.pdf', WorkReportUploads::pdf(200));
    $other = downloadSubmit($c, 'C.pdf', WorkReportUploads::pdf());
    $february = downloadSubmit($a, '2月.pdf', WorkReportUploads::pdf(), '2027-02');
    $unused = WorkReportFile::factory()->createOne();
    downloadLogin($role);

    expect(get(downloadAgentUrl($a, $old))->assertOk()->streamedContent())->toBe(DOWNLOAD_CONTENT)
        ->and(get(downloadAgentUrl($a, $new))->assertOk()->streamedContent())->toBe(WorkReportUploads::pdf(200));
    foreach ([
        'ほかの契約のファイル' => downloadAgentUrl($a, $other),
        'ほかの月のファイル' => downloadAgentUrl($a, $february),
        '違う月' => downloadAgentUrl($a, $old, '2027-02'),
        '報告の無い月' => downloadAgentUrl($a, $old, '2027-03'),
        '年月の形でない月' => downloadAgentUrl($a, $old, '2027-13'),
        'どの提出も使っていないファイル' => downloadAgentUrl($a, $unused),
        '無いファイル' => downloadAgentUrl($a, 999999),
    ] as $url) {
        get($url)->assertNotFound();
    }

    // agent_client の契約は、報告の行があっても 404
    $a->forceFill(['contract_party_type' => ContractPartyType::AgentClient])->save();
    get(downloadAgentUrl($a, $old))->assertNotFound();
})->with([UserRole::Agent, UserRole::Owner]);

test('[U3-4] 稼働記録の和で出した月は、どちらの URL でも 404', function () {
    [, $a, $c] = downloadWorld();
    $file = downloadSubmit($c);
    downloadSubmitRecords($a);

    get(downloadEngineerUrl($a))->assertNotFound();
    downloadLogin(UserRole::Agent);
    get(downloadAgentUrl($a, $file))->assertNotFound();
});

test('[U3-4] クライアント担当者はどちらの URL でも 403、ロールの違う人も 403、未ログインはログイン画面へ送られる', function () {
    [, $a] = downloadWorld();
    $file = downloadSubmit($a);

    get(downloadAgentUrl($a, $file))->assertForbidden();
    downloadLoginContact($a);
    get(downloadEngineerUrl($a))->assertForbidden();
    get(downloadAgentUrl($a, $file))->assertForbidden();
    foreach ([UserRole::Agent, UserRole::Owner] as $role) {
        downloadLogin($role);
        get(downloadEngineerUrl($a))->assertForbidden();
    }
    Auth::logout();
    get(downloadEngineerUrl($a))->assertRedirect(route('login'));
    get(downloadAgentUrl($a, $file))->assertRedirect(route('login'));
});

test('[U3-5] 保存した場所にファイルが無いか、大きさが保存したときと違えば、成功の応答を返さず、報告が分かる記録だけをログに残す', function (UserRole $role, ?string $content) {
    config(['app.debug' => false]);
    [, $a] = downloadWorld();
    $file = downloadSubmit($a, '氏名の目印.pdf');
    $disk = Storage::disk(WorkReportFile::DISK);
    $content === null ? $disk->delete($file->path) : $disk->put($file->path, $content);
    if ($role !== UserRole::Engineer) {
        downloadLogin($role);
    }
    $logs = [];
    Log::listen(function (MessageLogged $log) use (&$logs): void {
        $logs[] = [$log->level, $log->context];
    });

    $response = get($role === UserRole::Engineer ? downloadEngineerUrl($a) : downloadAgentUrl($a, $file))->assertStatus(500);

    expect($response->headers->get('Content-Disposition'))->toBeNull()
        ->and((string) $response->getContent())->toContain('サーバーのエラー')
        ->and((string) $response->getContent())->not->toContain($file->path)
        ->and($logs)->toBe([['error', ['work_report_id' => WorkReport::query()->sole()->id, 'work_report_file_id' => $file->id, 'path' => $file->path]]]);
})->with([UserRole::Engineer, UserRole::Agent])->with([
    '無い' => [null],
    '途中で切れている' => [substr(DOWNLOAD_CONTENT, 0, -1)],
    '空' => [''],
    '長い' => [DOWNLOAD_CONTENT.'x'],
]);

test('[U3-5] DB が数を文字列で返す設定でも、ファイルの大きさは整数で読む', function () {
    $id = WorkReportFile::factory()->createOne(['size' => 1024])->id;
    DB::connection()->getPdo()->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
    try {
        expect(DB::table('work_report_files')->value('size'))->toBe('1024')
            ->and(WorkReportFile::query()->findOrFail($id)->size)->toBe(1024);
    } finally {
        DB::connection()->getPdo()->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);
    }
});

test('[U3-6] エージェント用の画面に、報告の合計・稼働記録の合計・ファイルの名前が並び、履歴は提出ごとのファイルを出す。確認すると、手で入れた合計で確定する', function (UserRole $role) {
    [, $a] = downloadWorld();
    $old = downloadSubmit($a, '前.pdf');
    downloadReturned($a);
    $new = downloadSubmit($a, '新.pdf');
    downloadLogin($role);
    $html = downloadHtml(downloadPageUrl('エージェント', $a));

    $items = array_map(null, downloadTexts($html, '//dt'), downloadTexts($html, '//dd'));
    expect(array_slice($items, 4, 3))->toBe([['報告の合計', '160時間30分'], ['現場指定のファイル', '新.pdf'], ['稼働記録の合計', '11時間30分']])
        ->and(downloadTexts($html, '//a[contains(@href, "/files/")]/@href'))->toBe([downloadAgentUrl($a, $new), downloadAgentUrl($a, $new), downloadAgentUrl($a, $old)])
        ->and(downloadTexts($html, '//section[contains(., "履歴")]//a'))->toBe(['新.pdf', '前.pdf']);
    foreach (['不一致', '誤り', '警告', '違い', '合いません', '差があ', '未入力'] as $word) {
        expect(implode(' ', downloadTexts($html, '')))->not->toContain($word);
    }

    $report = WorkReport::query()->sole();
    post(route('agent.clients.work-reports.confirm', $report), ['opened_report' => downloadTexts($html, '//input[@name="opened_report"]/@value')[0] ?? ''])->assertSessionHasNoErrors();
    expect($report->refresh()->only(['status', 'total_minutes']))->toBe(['status' => WorkReportStatus::Confirmed, 'total_minutes' => 9630])
        ->and(WorkReportEvent::query()->latest('id')->value('total_minutes'))->toBe(9630)
        // 確認した後も取り出せる
        ->and(get(downloadAgentUrl($a, $new))->assertOk()->streamedContent())->toBe(DOWNLOAD_CONTENT);
})->with([UserRole::Agent, UserRole::Owner]);

test('[U3-6] 稼働記録が無いファイルの報告は、稼働記録の合計を出さない', function () {
    [, , $c] = downloadWorld();
    downloadSubmit($c);
    downloadLogin(UserRole::Agent);

    expect(downloadTexts(downloadHtml(downloadPageUrl('エージェント', $c)), '//dt'))
        ->toBe(['案件', 'クライアント', 'エンジニア', '状態', '報告の合計', '現場指定のファイル', '提出日時', '操作', '日時', '行った人', '合計', '現場指定のファイル']);
});

// 詳細の画面のファイルの項目は、ExecPlan 025 U1 で足した（取り出しは ClientWorkReportFileTest が見る）
test('[U3-7] クライアント担当者の一覧・詳細と、確認・差戻しの後の画面には、報告の合計が出て、稼働記録の合計は出ない。ファイルの名前とリンクは、提出済みと確認済みの詳細にだけ出る', function (string $action) {
    [, $a] = downloadWorld();
    $file = downloadSubmit($a, '名前の目印.pdf');
    downloadLoginContact($a);
    $report = WorkReport::query()->sole();
    $detail = downloadHtml(route('client.work-reports.show', $report));

    $after = (string) followingRedirects()->post(route('client.work-reports.'.$action, $report), [
        'opened_report' => downloadTexts($detail, '//input[@name="opened_report"]/@value')[0] ?? '',
        'comment' => '対象月を確かめてください',
    ])->assertOk()->getContent();
    expect($report->refresh()->status)->toBe($action === 'confirm' ? WorkReportStatus::Confirmed : WorkReportStatus::Returned);

    $list = downloadHtml(route('client.dashboard'));
    $afterDetail = downloadHtml(route('client.work-reports.show', $report));
    foreach ([$detail, $after, $list, $afterDetail] as $html) {
        expect($html)->toContain('160時間30分');
        foreach ([$file->path, '11時間30分', '稼働記録の合計'] as $hidden) {
            expect($html)->not->toContain($hidden);
        }
    }
    $links = fn (string $html): array => [downloadTexts($html, '//a[contains(@href, "/file")]/@href'), downloadTexts($html, '//a[contains(@href, "/file")]')];
    $shown = [[route('client.work-reports.file', $report)], ['名前の目印.pdf']];
    expect($links($detail))->toBe($shown);
    foreach ([$after, $afterDetail] as $html) {
        if ($action === 'confirm') {
            expect($links($html))->toBe($shown);

            continue;
        }
        // 差戻しの間は、取り出せないことだけが出る
        expect(downloadTexts($html, '//dt[.="現場指定のファイル"]/following-sibling::dd[1]'))->toBe(['稼働報告が出し直されるまで、取り出せません。'])
            ->and($links($html))->toBe([[], []]);
        foreach (['名前の目印', '.pdf', 'PDF', '/file'] as $hidden) {
            expect($html)->not->toContain($hidden);
        }
    }
    foreach (['名前の目印', 'ファイル', '.pdf', 'PDF', '/file'] as $hidden) {
        expect($list)->not->toContain($hidden);
    }
})->with(['confirm', 'return']);

test('[U3-8] 稼働記録の和で出した月と提出前の月の画面に、ファイルに触れる表示は、提出の画面への入口のほかに無い', function () {
    [, $a] = downloadWorld();
    actingAs($a->engineer()->sole()->user()->sole());
    $pages = fn (): array => [
        implode(' ', downloadTexts(downloadHtml(downloadPageUrl('エンジニア', $a)), '')),
        (function () use ($a): string {
            downloadLogin(UserRole::Agent);

            return implode(' ', downloadTexts(downloadHtml(downloadPageUrl('エージェント', $a)), ''));
        })(),
    ];

    [$own, $agent] = $pages();
    expect(substr_count($own, 'ファイル'))->toBe(1)
        ->and($own)->toContain('現場指定のファイルで提出する')->toContain('月の合計 11時間30分')
        ->and($agent)->toContain('月の合計 11時間30分')
        ->and($agent)->not->toContain('ファイル');

    downloadSubmitRecords($a);
    foreach ($pages() as $text) {
        expect($text)->toContain('月の合計 11時間30分')
            ->and(preg_match('/ファイル|報告の合計/u', $text))->toBe(0);
    }
});

test('[U3-8] 月の画面と取り出しは、履歴が増えても問い合わせの数が変わらず、全列で読まない', function (string $target) {
    [$engineer, $a] = downloadWorld();
    $file = downloadSubmit($a);
    $agent = downloadLogin(UserRole::Agent);
    $report = WorkReport::query()->sole();
    $url = match ($target) {
        '本人の画面' => downloadPageUrl('エンジニア', $a),
        '本人の取り出し' => downloadEngineerUrl($a),
        'エージェント用の画面' => downloadPageUrl('エージェント', $a),
        default => downloadAgentUrl($a, $file),
    };
    $counts = [];
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    foreach ([1, 4] as $added) {
        for ($i = 0; $i < $added; $i++) {
            WorkReportEvent::factory()->for($report)->for(User::factory()->clientContact(), 'actedBy')->createOne()
                ->forceFill(['work_report_file_id' => WorkReportFile::factory()->createOne()->id])->save();
        }
        // 前の要求で読んだ関連を持ち越さないよう、ユーザーを読み直す
        actingAs(User::query()->findOrFail(str_starts_with($target, '本人') ? $engineer->user_id : $agent->id));
        $count = 0;
        NarrowSelect::assertNarrow(fn () => get($url)->assertOk(), [
            'contracts', 'work_reports', 'work_report_files', ...($target === 'エージェント用の画面' ? ['work_report_events', 'work_records'] : []),
        ]);
        $counts[] = $count;
    }
    expect($counts[1])->toBe($counts[0]);
})->with(['本人の画面', '本人の取り出し', 'エージェント用の画面', 'エージェント用の取り出し']);
