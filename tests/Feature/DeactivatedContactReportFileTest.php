<?php

use App\Actions\ActivateClientContact;
use App\Actions\DeactivateClientContact;
use App\Enums\ContractPartyType;
use App\Enums\WorkReportStatus;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkReport;
use App\Models\WorkReportFile;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\SessionClient;
use Tests\Support\WorkReportUploads;

use function Pest\Laravel\travelTo;
use function Pest\Laravel\withHeaders;

// 無効にしたクライアント担当者は、ログインが続いていても、稼働報告に添えた現場指定のファイルを取り出せない（ExecPlan 024 U3 と 025 U1 を合わせた確認。
// access-control-and-roles.md「6.8」、work-record-and-report-design.md「7」）。無効の全体は ClientContactDeactivationTest、取り出しの規則は
// ClientWorkReportFileTest。P は会社 X の担当者で、会社 X に、ファイルのある1月の報告がある

uses(RefreshDatabase::class);

const DEACTIVATED_FILE_NAME = '1月報告.pdf';

beforeEach(function () {
    Storage::fake(WorkReportFile::DISK);
    travelTo(CarbonImmutable::parse('2027-02-10 10:00:00', 'Asia/Tokyo'));
});

function deactivatedFileContact(Client $client): ClientContact
{
    $user = User::factory()->clientContact()->createOne(['email' => 'p@example.com']);

    return ClientContact::factory()->for($client)->for($user)->createOne()->refresh();
}

/**
 * $client の会社の1月の報告。$hasFile なら、中身が WorkReportUploads::pdf() のファイルを、ディスクにも置く
 */
function deactivatedFileReport(Client $client, WorkReportStatus $status = WorkReportStatus::Submitted, bool $hasFile = true): WorkReport
{
    $contract = Contract::factory()->for(Project::factory()->for($client))
        ->for(Engineer::factory()->for(User::factory()->engineerRoleOnly()))
        ->createOne(['contract_party_type' => ContractPartyType::AgentEngineer, 'start_date' => '2027-01-01', 'end_date' => '2027-04-30']);
    $report = WorkReport::factory()->for($contract)->createOne(['target_month' => '2027-01-01', 'total_minutes' => 9630, 'submitted_at' => '2027-02-01 09:30:00']);
    $file = $hasFile ? WorkReportFile::factory()->createOne(['name' => DEACTIVATED_FILE_NAME, 'size' => strlen(WorkReportUploads::pdf())]) : null;
    if ($file !== null) {
        Storage::disk(WorkReportFile::DISK)->put($file->path, WorkReportUploads::pdf());
    }
    $report->forceFill(['status' => $status, 'work_report_file_id' => $file?->id])->save();

    return $report;
}

/** P がログインした、別々のブラウザ（クッキーだけでつなぐ） */
function deactivatedFileLogin(string $ip = '10.0.0.1'): SessionClient
{
    $browser = new SessionClient($ip);
    $browser->post('/login', ['email' => 'p@example.com', 'password' => 'password'])->assertRedirect();
    expect($browser->isAuthenticated())->toBeTrue();

    return $browser;
}

/**
 * 応答の、状態・移り先・本文・ヘッダー（要求ごとに変わるクッキーと日時を除く。日時は実際の時計から付き、travelTo では止まらない）
 *
 * @param  TestResponse<Response>  $response
 * @return array{int, string|null, string, array<string, mixed>}
 */
function deactivatedFileAnswer(TestResponse $response): array
{
    $headers = $response->headers->all();
    unset($headers['set-cookie'], $headers['date']);

    return [$response->getStatusCode(), $response->headers->get('Location'), (string) $response->baseResponse->getContent(), $headers];
}

test('無効にした担当者は、ログインが続いていても、控えておいた URL からファイルを取り出せない。有効に戻してログインし直すと、取り出せる', function (WorkReportStatus $status) {
    $x = Client::factory()->createOne();
    $contact = deactivatedFileContact($x);
    $url = route('client.work-reports.file', deactivatedFileReport($x, $status));
    $browser = deactivatedFileLogin();
    // 無効にする前は、同じ URL から取り出せる
    expect($browser->get($url)->assertOk()->assertDownload()->streamedContent())->toBe(WorkReportUploads::pdf());

    app(DeactivateClientContact::class)->handle($contact);

    $refused = $browser->get($url)->assertRedirect('/login')->assertHeaderMissing('Content-Disposition');
    $shown = $refused->headers.$refused->getContent();
    expect(array_filter([DEACTIVATED_FILE_NAME, rawurlencode(DEACTIVATED_FILE_NAME), '%PDF'], fn (string $secret): bool => str_contains($shown, $secret)))->toBe([])
        ->and($browser->isAuthenticated())->toBeFalse();
    // 移った先のログイン画面にも、もう一度開いても出ない
    $browser->get('/login')->assertOk()->assertDontSee(DEACTIVATED_FILE_NAME);
    $browser->get($url)->assertRedirect('/login');

    app(ActivateClientContact::class)->handle($contact);

    // 前のログインは生き返らず、ログインし直すと取り出せる
    $browser->get($url)->assertRedirect('/login');
    $browser->post('/login', ['email' => 'p@example.com', 'password' => 'password']);
    expect($browser->get($url)->assertOk()->assertDownload()->streamedContent())->toBe(WorkReportUploads::pdf());
})->with(['提出済み' => [WorkReportStatus::Submitted], '確認済み' => [WorkReportStatus::Confirmed]]);

test('無効にした担当者への取り出しの応答は、ファイルのある報告・無い報告・差戻し・他社の報告・無い報告のどれでも同じで、有無が分からない', function (bool $isJson) {
    $x = Client::factory()->createOne();
    $contact = deactivatedFileContact($x);
    $reports = [
        deactivatedFileReport($x),
        deactivatedFileReport($x, hasFile: false),
        deactivatedFileReport($x, WorkReportStatus::Returned),
        deactivatedFileReport(Client::factory()->createOne()),
    ];
    $ids = [...array_map(fn (WorkReport $report): int => $report->id, $reports), 999999];
    // 最初の要求でログインが切れるので、報告ごとに、無効にする前からログインしているブラウザで開く
    $browsers = array_map(fn (int $index): SessionClient => deactivatedFileLogin("10.0.0.{$index}"), range(1, count($ids)));
    app(DeactivateClientContact::class)->handle($contact);

    withHeaders($isJson ? ['Accept' => 'application/json'] : []);
    $answers = array_map(fn (SessionClient $browser, int $id): array => deactivatedFileAnswer($browser->get(route('client.work-reports.file', $id))), $browsers, $ids);

    expect($answers[0][0])->toBe($isJson ? 401 : 302)
        ->and($answers)->toBe(array_fill(0, count($ids), $answers[0]));
})->with(['画面' => [false], 'JSON' => [true]]);

test('無効にした担当者には、稼働報告の画面でも、ファイルの名前とリンクが出ない。有効に戻してログインし直すと、出る', function () {
    $x = Client::factory()->createOne();
    $contact = deactivatedFileContact($x);
    $report = deactivatedFileReport($x);
    $page = route('client.work-reports.show', $report);
    $link = route('client.work-reports.file', $report);
    $browser = deactivatedFileLogin();
    $browser->get($page)->assertOk()->assertSee(DEACTIVATED_FILE_NAME)->assertSee($link);

    app(DeactivateClientContact::class)->handle($contact);

    $browser->get($page)->assertRedirect('/login')->assertDontSee(DEACTIVATED_FILE_NAME)->assertDontSee($link);
    $browser->get('/login')->assertOk()->assertDontSee(DEACTIVATED_FILE_NAME)->assertDontSee($link);

    app(ActivateClientContact::class)->handle($contact);

    deactivatedFileLogin()->get($page)->assertOk()->assertSee(DEACTIVATED_FILE_NAME)->assertSee($link);
});
