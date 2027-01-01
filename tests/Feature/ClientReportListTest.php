<?php

use App\Actions\SubmitWorkReport;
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
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InviteForm;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;

// クライアント担当者の入口の、報告がまだ無いときの表示（ExecPlan 039 U4。ui-and-screen-design.md「5.3」、open-questions.md「2.26」）。
// テストの名前の先頭の [039 U4-n] は、受け入れ条件の [U4] の n 行目。「今」は2027年3月1日10時0分（日本時間）。
// 一覧・詳細・確認・差戻しの細かい場合分けは ClientWorkReportScreenTest

uses(RefreshDatabase::class);

beforeEach(fn () => travelTo(CarbonImmutable::parse('2027-03-01 10:00:00', 'Asia/Tokyo')));

/** 報告が1件も無いときの、本文の全部 */
const CLIENT_LIST_EMPTY = '稼働報告 稼働報告はまだありません。エンジニアが月の稼働報告を提出すると、ここに並びます。';

/** 一覧の列の見出し */
const CLIENT_LIST_HEADINGS = '対象月 案件 エンジニア 状態 合計 提出日時';

/** 花子の、2027年2月3日に9:07〜17:07の記録がある契約（$client の案件A） */
function clientListContract(Client $client): Contract
{
    $contract = Contract::factory()->for(Project::factory()->for($client)->state(['title' => '案件A']))
        ->for(Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['name' => '花子'])))
        ->createOne(['contract_party_type' => ContractPartyType::AgentEngineer, 'start_date' => '2027-01-01', 'end_date' => '2027-04-30', 'rate' => 700000]);
    WorkRecord::factory()->for($contract)->createOne(['work_date' => '2027-02-03', 'start_time' => '09:07:00', 'end_time' => '17:07:00']);

    return $contract;
}

function clientListReport(Client $client, WorkReportStatus $status): WorkReport
{
    return WorkReport::factory()->for(clientListContract($client))
        ->createOne(['target_month' => '2027-02-01', 'status' => $status, 'total_minutes' => 480, 'submitted_at' => '2027-02-28 18:00:00']);
}

/** 株式会社見本の田中でログインする */
function clientListLogin(Client $client): void
{
    $user = User::factory()->clientContact()->createOne(['name' => '田中']);
    ClientContact::factory()->for($client)->for($user)->createOne(['name' => '田中']);
    actingAs($user);
}

/**
 * 入口の、本文の枠の中の、XPath に当たる要素の文字。文字の間の空白は1つにする
 *
 * @return list<string>
 */
function clientListTexts(string $path = ''): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.get('/client')->assertOk()->getContent(), LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query('//main'.$path) ?: [] as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $node->nodeValue));
    }

    return $texts;
}

test('[039 U4-1] 招待を受けて登録したばかりの田中の入口は、何が並ぶかの分かる枠が1つだけ。花子が2月分を提出した後に開き直すと、「確認待ち」に1件出て、詳細を開ける', function () {
    $client = Client::factory()->createOne(['name' => '株式会社見本']);
    $contract = clientListContract($client);

    // エージェントが招待し、田中がリンクから登録してログインする
    actingAs(User::factory()->agent()->createOne());
    $form = route('agent.clients.contacts.invitations.create', $client);
    $issued = (string) post($form, ['name' => '田中', 'email' => 'tanaka@example.com', ...InviteForm::key(get($form)->assertOk())])->assertOk()->getContent();
    expect(preg_match('~(/invitations/[^<\s"]+)</p>~', $issued, $matches))->toBe(1);
    auth()->logout();
    $password = 'himitsu-no-aikotoba';
    post($matches[1] ?? '', ['name' => '田中', 'password' => $password, 'password_confirmation' => $password])->assertRedirect('/login');
    post('/login', ['email' => 'tanaka@example.com', 'password' => $password])->assertRedirect('/');
    get('/')->assertRedirect('/client');
    // 登録の知らせなど、次の1画面だけに出る物を、先に出し切る
    get('/client')->assertOk();

    expect(clientListTexts())->toBe([CLIENT_LIST_EMPTY])
        ->and(clientListTexts('//h2'))->toBe([]);

    $february = CarbonImmutable::parse('2027-02-01');
    $report = app(SubmitWorkReport::class)->handle(
        $contract->engineer()->sole(), $contract->id, $february,
        SubmitWorkReport::openedKey(SubmitWorkReport::records($contract->id, $february)), CarbonImmutable::now(),
    );

    expect(clientListTexts('//section'))->toBe([
        '確認待ち '.CLIENT_LIST_HEADINGS.' 2027年2月 案件A 花子 確認待ち 8時間0分 2027年3月1日（月） 10:00',
        '差戻し・確認済み 差戻し・確認済みの稼働報告はありません。',
    ])->and(clientListTexts('//a/@href'))->toBe([route('client.work-reports.show', $report)]);
    get(route('client.work-reports.show', $report))->assertOk()->assertSee('花子');
});

test('[039 U4-2][039 U4-3] 確認待ちか、差戻し・確認済みのどちらかがあれば、もう片方は今までどおり空の文になる。件数の文も、日ごとの記録・時刻・単価も出ない', function (WorkReportStatus $status, string $label) {
    $client = Client::factory()->createOne();
    clientListReport($client, $status);
    clientListLogin($client);
    $row = CLIENT_LIST_HEADINGS." 2027年2月 案件A 花子 {$label} 8時間0分 2027年2月28日（日） 18:00";

    // 本文の全部を見るので、件数の文や、ほかの項目が足されても落ちる
    expect(clientListTexts())->toBe([$status === WorkReportStatus::Submitted
        ? "稼働報告 確認待ち {$row} 差戻し・確認済み 差戻し・確認済みの稼働報告はありません。"
        : "稼働報告 確認待ち 確認待ちの稼働報告はありません。 差戻し・確認済み {$row}"]);
})->with([
    '確認待ちだけ' => [WorkReportStatus::Submitted, '確認待ち'],
    '確認済みだけ' => [WorkReportStatus::Confirmed, '確認済み'],
    '差戻しだけ' => [WorkReportStatus::Returned, '差戻し'],
]);

test('[039 U4-4] 他社の報告だけがあるときも、ClientContact の無い人も、応答は、報告が1件も無いときと同じ枠だけになり、他社の報告は読まない。URL を直に開くと 404', function (bool $hasContact) {
    $others = [];
    $open = function () use ($hasContact): array {
        $hasContact ? clientListLogin(Client::factory()->createOne()) : actingAs(User::factory()->clientContact()->createOne());
        DB::flushQueryLog();
        DB::enableQueryLog();
        $texts = clientListTexts();
        DB::disableQueryLog();
        $reads = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'from `work_reports`'));

        return [$texts, array_column($reads, 'query')];
    };

    [$texts, $reads] = $open();
    expect($texts)->toBe([CLIENT_LIST_EMPTY])->and($reads)->toHaveCount($hasContact ? 1 : 0);
    foreach ($reads as $sql) {
        expect($sql)->toContain('`client_id` = ?');
    }

    foreach ([WorkReportStatus::Submitted, WorkReportStatus::Returned, WorkReportStatus::Confirmed] as $status) {
        $others[] = clientListReport(Client::factory()->createOne(), $status);
    }
    expect($open())->toBe([$texts, $reads]);
    foreach ($others as $report) {
        get(route('client.work-reports.show', $report))->assertNotFound();
    }
})->with(['他社の担当者' => [true], 'ClientContact の無い人' => [false]]);
