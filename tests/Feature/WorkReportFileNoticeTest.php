<?php

use App\Actions\SubmitWorkReport;
use App\Actions\WorkReportFileLimit;
use App\Actions\WorkReportRules;
use App\Enums\ContractPartyType;
use App\Enums\WorkReportStatus;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use App\Models\WorkReportFile;
use App\View\WorkReportDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Terminology;
use Tests\Support\WorkReportUploads;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\followingRedirects;
use function Pest\Laravel\get;
use function Pest\Laravel\travelTo;

// 現場指定のファイルがクライアント担当者に渡ることを、エンジニアには提出の前と後に、エージェントとオーナーには確かめるときに伝える文（ExecPlan 025 U2。
// work-record-and-report-design.md「7」の「クライアント担当者に見せるとき」）。テストの名前の先頭の [U2-n] は、ExecPlan の受け入れ条件の [U2] の n 行目。
// 「今」は2027年2月10日（水）10時0分（日本時間）。エンジニア E の契約 A（1月1日〜4月30日）の1月の記録の和は690分（11時間30分）

uses(RefreshDatabase::class);

/** 提出の前に伝える4つ（画面の並び順） */
const FILE_NOTICE_BEFORE = [
    '提出すると、クライアント担当者が、現場指定のファイルを取り出せるようになります。ファイルの中身と名前が、そのまま渡ります。',
    '日ごとの時間や、作業開始・作業終了の時刻が書かれていれば、それもクライアント担当者に見えます。',
    '単価・ほかの案件・報告に要らない個人情報が、ファイルの中身と名前に無いかを、提出の前に確かめてください。',
    'ファイルを間違えたときは、エージェントに差戻しを頼むと、クライアント担当者は取り出せなくなります。取り出された後のものは戻せません。',
];

const FILE_NOTICE_AVAILABLE = 'クライアント担当者は、この現場指定のファイルを取り出せます。差戻しになると、取り出せなくなります。';

const FILE_NOTICE_RETURNED = '差戻しの間、クライアント担当者は、この現場指定のファイルを取り出せません。';

const FILE_NOTICE_RETURN_WHEN = '単価・ほかの案件・報告に要らない個人情報が書かれていれば、差し戻してください。';

const FILE_NOTICE_HISTORY = 'このファイルは、クライアント担当者は取り出せません。';

beforeEach(function () {
    Storage::fake(WorkReportFile::DISK);
    // 上限は PHP の設定で変わるので、動かす場所によらず Tulpa の上限で見る
    app()->instance(WorkReportFileLimit::class, new WorkReportFileLimit('100M', '100M'));
    travelTo(CarbonImmutable::parse('2027-02-10 10:00:00', 'Asia/Tokyo'));
});

function fileNoticeContract(): Contract
{
    $contract = Contract::factory()->for(Project::factory()->state(['title' => '案件A']))
        ->for(Engineer::factory()->for(User::factory()->engineerRoleOnly()))
        ->createOne(['contract_party_type' => ContractPartyType::AgentEngineer, 'start_date' => '2027-01-01', 'end_date' => '2027-04-30']);
    WorkRecord::factory()->for($contract)->createOne(['work_date' => '2027-01-28', 'start_time' => '09:00:00', 'end_time' => '20:30:00']);

    return $contract;
}

function fileNoticeEngineer(Contract $contract): User
{
    return $contract->engineer()->sole()->user()->sole();
}

/** 契約の案件の会社の担当者 P1 */
function fileNoticeContact(Contract $contract): User
{
    $user = User::factory()->clientContact()->createOne();
    ClientContact::factory()->for($contract->project()->sole()->client()->sole())->for($user)->createOne();

    return $user;
}

/**
 * E が1月を提出し、移り先の HTML を返す。$minutes が null なら稼働記録の和、$name が null なら前のファイルのまま
 */
function fileNoticeSubmit(Contract $contract, ?int $minutes, ?string $name = null, ?string $content = null): string
{
    actingAs(fileNoticeEngineer($contract));
    $month = CarbonImmutable::parse('2027-01-01');
    $input = ['opened_records' => SubmitWorkReport::openedKey(SubmitWorkReport::records($contract->id, $month), SubmitWorkReport::report($contract->id, $month))];
    if ($minutes !== null) {
        $input += ['hours' => (string) intdiv($minutes, 60), 'minutes' => (string) ($minutes % 60)];
    }
    if ($name !== null) {
        $input['file'] = WorkReportUploads::upload($name, $content ?? WorkReportUploads::pdf());
    }

    return (string) followingRedirects()->from(fileNoticeFormUrl($contract))
        ->post(route($minutes === null ? 'engineer.contracts.work-reports.store' : 'engineer.contracts.work-report-files.store', [$contract, '2027-01']), $input)
        ->assertOk()->getContent();
}

/** エージェントが、画面の値で差し戻す */
function fileNoticeReturn(Contract $contract, string $comment = '見直してください'): void
{
    $report = WorkReport::query()->withLatestEventId()->whereBelongsTo($contract)->sole();
    actingAs(User::factory()->agent()->createOne());
    followingRedirects()->post(route('agent.clients.work-reports.return', $report), ['opened_report' => WorkReportRules::openedKey($report), 'comment' => $comment])->assertOk();
    expect($report->refresh()->status)->toBe(WorkReportStatus::Returned);
}

function fileNoticeFormUrl(Contract $contract): string
{
    return route('engineer.contracts.work-report-files.create', [$contract, '2027-01']);
}

/**
 * $user が開いた、契約の1月の画面。エンジニア本人は自分の画面、エージェントとオーナーはエージェント用の画面
 */
function fileNoticePage(Contract $contract, User $user): string
{
    actingAs($user);
    $route = $user->is(fileNoticeEngineer($contract)) ? 'engineer.contracts.work-reports.show' : 'agent.clients.contracts.work-reports.show';

    return (string) get(route($route, [$contract, '2027-01']))->assertOk()->getContent();
}

/**
 * 本文の枠の中で、XPath に当たる要素の文字（文書の並び順）
 *
 * @return list<string>
 */
function fileNoticeTexts(string $html, string $xpath): array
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
 * 画面の文（段落）のうち、クライアント担当者に触れるもの
 *
 * @return list<string>
 */
function fileNoticeAccess(string $html): array
{
    return array_values(array_filter(fileNoticeTexts($html, '//p[not(ancestor::form)]'), fn (string $text): bool => str_contains($text, 'クライアント担当者')));
}

/**
 * 提出のフォームに、4つの文がこの順で、ファイルを選ぶ欄と送るボタンより前にあることを確かめる
 */
function fileNoticeAssertBeforeSubmit(string $html): void
{
    $button = '//form//button[.="提出する"]';
    expect(fileNoticeTexts($html, $button))->toHaveCount(1)
        // 送るボタンより前にある段落の、初めの4つ
        ->and(array_slice(fileNoticeTexts($html, '//form//p[following::button[.="提出する"]]'), 0, 4))->toBe(FILE_NOTICE_BEFORE)
        ->and(fileNoticeTexts($html, '//form//p[following::input[@name="file"]]'))->toBe(FILE_NOTICE_BEFORE);
}

test('[U2-1] ファイルで提出する画面には、担当者に渡るもの・見えるもの・確かめること・間違えたときのことが、送るボタンより前に出る', function () {
    $a = fileNoticeContract();
    actingAs(fileNoticeEngineer($a));

    fileNoticeAssertBeforeSubmit((string) get(fileNoticeFormUrl($a))->assertOk()->getContent());
});

test('[U2-2] 差戻しの後に前のファイルをそのまま使える画面と、中身が違うファイルを拒否された後の画面にも、同じ4つが出る。前のファイルの名前も出る', function () {
    $a = fileNoticeContract();
    $html = '<!DOCTYPE html><html><body>x</body></html>';
    $rejected = fileNoticeSubmit($a, 9630, '1月報告.pdf', $html);
    expect(fileNoticeTexts($rejected, '//*[@role="alert"]'))->toHaveCount(1)
        ->and(WorkReport::query()->count())->toBe(0);
    fileNoticeAssertBeforeSubmit($rejected);

    fileNoticeSubmit($a, 9630, '1月報告.pdf');
    fileNoticeReturn($a);
    actingAs(fileNoticeEngineer($a));
    $form = (string) get(fileNoticeFormUrl($a))->assertOk()->getContent();
    $rejected = fileNoticeSubmit($a, 9480, '差し替え.pdf', $html);
    expect(fileNoticeTexts($rejected, '//*[@role="alert"]'))->toHaveCount(1);
    foreach ([$form, $rejected] as $page) {
        fileNoticeAssertBeforeSubmit($page);
        expect(fileNoticeTexts($page, '//dt[.="前の提出のファイル"]/following-sibling::dd[1]'))->toBe(['1月報告.pdf']);
    }
});

test('[U2-3] 稼働記録の和で提出する画面には、4つのどれも出ない。前の提出がファイルの差戻しの月でも同じ', function () {
    $a = fileNoticeContract();
    $assertAbsent = function () use ($a): void {
        $html = fileNoticePage($a, fileNoticeEngineer($a));
        expect(fileNoticeTexts($html, '//form//button'))->toBe(['提出する']);
        foreach (FILE_NOTICE_BEFORE as $text) {
            expect($html)->not->toContain($text);
        }
        expect(implode(' ', fileNoticeTexts($html, '//form')))->not->toContain('クライアント担当者');
    };

    $assertAbsent();
    fileNoticeSubmit($a, 9630, '1月報告.pdf');
    fileNoticeReturn($a);
    $assertAbsent();
});

test('[U2-4] 提出済みと確認済みの月には、担当者がファイルを取り出せることと差戻しで取り出せなくなることが、差戻しの間は取り出せないことが出る。エージェント用の画面には、取り出せる間だけ、差し戻す目安も出る', function (WorkReportStatus $status) {
    $a = fileNoticeContract();
    fileNoticeSubmit($a, 9630, '1月報告.pdf');
    $report = WorkReport::query()->sole();
    $report->forceFill(['status' => $status])->save();
    $isReturned = $status === WorkReportStatus::Returned;
    // 文と、担当者が実際に取り出せるかが揃う
    actingAs(fileNoticeContact($a));
    get(route('client.work-reports.file', $report))->assertStatus($isReturned ? 404 : 200);

    expect(fileNoticeAccess(fileNoticePage($a, fileNoticeEngineer($a))))->toBe([$isReturned ? FILE_NOTICE_RETURNED : FILE_NOTICE_AVAILABLE]);
    foreach ([User::factory()->agent()->createOne(), User::factory()->owner()->createOne()] as $user) {
        $html = fileNoticePage($a, $user);
        // 差戻しの間は、履歴に残る今のファイルにも、取り出せないことを出す
        expect(fileNoticeAccess($html))->toBe($isReturned ? [FILE_NOTICE_RETURNED, FILE_NOTICE_HISTORY] : [FILE_NOTICE_AVAILABLE.FILE_NOTICE_RETURN_WHEN]);
        if (! $isReturned) {
            // 差戻しの欄より前に読める（確認のボタンの上に置くと、狭い画面でボタンが下へ押し出される）
            expect(fileNoticeTexts($html, '//p[contains(., "'.FILE_NOTICE_RETURN_WHEN.'")][following::button[.="差し戻す"]]'))->toHaveCount(1);
        }
    }
})->with([[WorkReportStatus::Submitted], [WorkReportStatus::Confirmed], [WorkReportStatus::Returned]]);

test('[U2-4] 差し替えた後のエージェント用の画面では、前の版のファイルにだけ、担当者が取り出せないことが出る。同じファイルで出し直した提出には、どちらにも出ない', function () {
    $a = fileNoticeContract();
    $agent = User::factory()->agent()->createOne();
    /** 履歴の提出の、ファイルの名前と、取り出せないことが出ているか */
    $history = fn (): array => array_map(
        fn (string $card): array => [preg_match('/\S+\.pdf/u', $card, $matches) === 1 ? $matches[0] : '', str_contains($card, FILE_NOTICE_HISTORY)],
        fileNoticeTexts(fileNoticePage($a, $agent), '//section[h2="履歴"]//dl[.//dt[.="現場指定のファイル"]]/..'),
    );

    fileNoticeSubmit($a, 9630, '1月報告.pdf');
    fileNoticeReturn($a);
    fileNoticeSubmit($a, 9480);
    expect($history())->toBe([['1月報告.pdf', false], ['1月報告.pdf', false]]);

    fileNoticeReturn($a);
    fileNoticeSubmit($a, 9480, '1月報告-2.pdf');
    expect($history())->toBe([['1月報告-2.pdf', false], ['1月報告.pdf', true], ['1月報告.pdf', true]]);
});

test('[U2-4] ファイルの後に稼働記録の和で出し直した月は、エンジニアの画面には何も出ず、エージェント用の画面には、履歴のファイルにだけ、担当者が取り出せないことが出る', function () {
    $a = fileNoticeContract();
    fileNoticeSubmit($a, 9630, '1月報告.pdf');
    fileNoticeReturn($a);
    fileNoticeSubmit($a, null);

    $engineer = fileNoticePage($a, fileNoticeEngineer($a));
    expect(fileNoticeAccess($engineer))->toBe([])
        ->and(implode(' ', fileNoticeTexts($engineer, '')))->not->toContain('ファイル')
        ->and(fileNoticeAccess(fileNoticePage($a, User::factory()->agent()->createOne())))->toBe([FILE_NOTICE_HISTORY]);
});

test('[U2-4] 初めから稼働記録の和だけで出した月には、提出前・提出済み・確認済み・差戻しのどれでも、ファイルと担当者の取り出しについて何も出ない', function () {
    $a = fileNoticeContract();
    $users = [fileNoticeEngineer($a), User::factory()->agent()->createOne(), User::factory()->owner()->createOne()];
    $assertAbsent = function () use ($a, $users): void {
        foreach ($users as $user) {
            $html = fileNoticePage($a, $user);
            expect(fileNoticeAccess($html))->toBe([])
                ->and($html)->not->toContain('取り出せ')
                ->and($html)->not->toContain(FILE_NOTICE_RETURN_WHEN);
        }
    };

    $assertAbsent();
    fileNoticeSubmit($a, null);
    foreach ([WorkReportStatus::Submitted, WorkReportStatus::Confirmed, WorkReportStatus::Returned] as $status) {
        WorkReport::query()->sole()->forceFill(['status' => $status])->save();
        $assertAbsent();
    }
});

test('[U2-4] 下書きの報告がファイルを指していたら、差戻しの文を出さずに失敗する（行は提出のときに作るので、起こらない）', function () {
    $report = WorkReport::factory()->createOne()->forceFill(['status' => WorkReportStatus::Draft, 'work_report_file_id' => WorkReportFile::factory()->createOne()->id]);

    expect(fn () => WorkReportDisplay::clientFileAccess($report))->toThrow(LogicException::class, 'ファイルを指している');
});

test('[U2-5] エージェントが別のファイルに気づいて差し戻すと、担当者は取り出せなくなる。そのコメントは担当者に出ない', function () {
    $a = fileNoticeContract();
    fileNoticeSubmit($a, 9630, '1月報告.pdf');
    $report = WorkReport::query()->sole();
    $p1 = fileNoticeContact($a);
    actingAs($p1);
    get(route('client.work-reports.file', $report))->assertOk();

    fileNoticeReturn($a, '別のファイルが添えられています');
    actingAs($p1);
    get(route('client.work-reports.file', $report))->assertNotFound();
    foreach (['/client', route('client.work-reports.show', $report)] as $url) {
        expect((string) get($url)->assertOk()->getContent())->not->toContain('別のファイルが添えられています');
    }
    // エンジニアには出る（対照）
    expect(fileNoticePage($a, fileNoticeEngineer($a)))->toContain('別のファイルが添えられています');
});

test('[U2-6] 足した文が出る画面に、使わない言葉と、2つの合計の違いを責める言葉が無い', function () {
    $a = fileNoticeContract();
    actingAs(fileNoticeEngineer($a));
    $pages = [(string) get(fileNoticeFormUrl($a))->assertOk()->getContent()];
    $users = [fileNoticeEngineer($a), User::factory()->agent()->createOne()];
    fileNoticeSubmit($a, 9630, '1月報告.pdf');
    foreach ([WorkReportStatus::Submitted, WorkReportStatus::Returned] as $status) {
        WorkReport::query()->sole()->forceFill(['status' => $status])->save();
        foreach ($users as $user) {
            $pages[] = fileNoticePage($a, $user);
        }
    }
    actingAs($users[0]);
    $pages[] = (string) get(fileNoticeFormUrl($a))->assertOk()->getContent();

    // AGENTS.md の、使わない言葉
    $terms = Terminology::forbiddenTerms((string) file_get_contents(base_path('AGENTS.md')));
    expect($pages)->toHaveCount(6)
        ->and($terms)->not->toBe([]);
    foreach ($pages as $html) {
        $text = implode(' ', fileNoticeTexts($html, ''));
        expect($text)->toContain('クライアント担当者');
        foreach ([...$terms, '勤務', '承認', '打刻', '不一致', '誤り', '警告', '違い', '違う', '合いません', '合わない', '差があ', '未入力', '不正', '至急', '早く'] as $word) {
            expect($text)->not->toContain($word);
        }
    }
});
