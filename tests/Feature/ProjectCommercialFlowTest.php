<?php

use App\Enums\ContractPartyType;
use App\Enums\UserRole;
use App\Exceptions\ChangedSinceOpenedException;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use App\View\OpenedRowField;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\DemoData;
use Tests\Support\OldInputScreens;
use Tests\Support\OpenedRows;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;
use function Pest\Laravel\travelTo;

// 案件の商流（requirements.md「4.5.2」、open-questions.md 7.39）。ほかの欄と共通の規則は ProjectScreenTest・EditOverwriteTest・OldInputScreenTest、
// マイグレーションは ProjectCommercialFlowMigrationTest

uses(RefreshDatabase::class);

const COMMERCIAL_FLOW = '株式会社もとうけ目印 → 自社';

beforeEach(function () {
    travelTo(CarbonImmutable::parse('2027-03-10 10:00:00', 'Asia/Tokyo'));
});

/**
 * 案件の登録・編集で送る、商流のほかの欄
 *
 * @return array<string, string>
 */
function commercialFlowInput(string $flow): array
{
    return ['title' => '商流の案件', 'description' => '', 'skills' => '', 'rate_min' => '', 'rate_max' => '', 'location' => '', 'utilization_rate' => '', 'commercial_flow' => $flow, 'status' => 'active'];
}

test('登録した商流が詳細と編集の画面に出て、直せて、空にも戻せる', function (UserRole $role) {
    $client = Client::factory()->createOne();
    actingAs(User::factory()->createOne(['role' => $role]));
    get("/agent/clients/{$client->id}/projects/create")->assertOk()
        ->assertSee('aria-describedby="hint-commercial_flow"', false)
        ->assertSee('間に入る会社を、クライアントに近い順に書きます（例: 元請けの会社 → 自社）。');

    post("/agent/clients/{$client->id}/projects", commercialFlowInput(COMMERCIAL_FLOW))->assertSessionHasNoErrors();
    $project = Project::query()->sole();
    $url = "/agent/projects/{$project->id}";
    expect($project->commercial_flow)->toBe(COMMERCIAL_FLOW);
    get($url)->assertOk()->assertSeeInOrder(['商流', COMMERCIAL_FLOW]);
    expect(OldInputScreens::shown("{$url}/edit")[0]['commercial_flow'])->toBe(COMMERCIAL_FLOW);

    put($url, [...commercialFlowInput('直した商流'), ...OpenedRows::field($project)])->assertSessionHasNoErrors();
    get($url)->assertOk()->assertSeeInOrder(['商流', '直した商流'])->assertDontSee(COMMERCIAL_FLOW);

    put($url, [...commercialFlowInput(''), ...OpenedRows::field($project)])->assertSessionHasNoErrors();
    expect($project->refresh()->commercial_flow)->toBeNull();
    get($url)->assertOk()->assertSeeInOrder(['商流', '未登録'])->assertDontSee('直した商流');
})->with([UserRole::Agent, UserRole::Owner]);

test('商流は255文字まで保存でき、256文字は登録でも編集でも断られて、入力が残る', function () {
    $project = Project::factory()->createOne(['commercial_flow' => '元の商流']);
    actingAs(User::factory()->agent()->createOne());
    $tooLong = str_repeat('あ', 256);

    foreach ([
        ["/agent/clients/{$project->client_id}/projects/create", fn () => post("/agent/clients/{$project->client_id}/projects", commercialFlowInput($tooLong))],
        ["/agent/projects/{$project->id}/edit", fn () => put("/agent/projects/{$project->id}", [...commercialFlowInput($tooLong), ...OpenedRows::field($project)])],
    ] as [$screen, $submit]) {
        $submit()->assertRedirect(url($screen));
        $response = get($screen)->assertOk()->assertSee('aria-invalid="true" aria-describedby="error-commercial_flow hint-commercial_flow"', false);
        [$fields, $errors] = OldInputScreens::read((string) $response->getContent());
        expect($errors)->toBe(['商流は 255 文字以内で入力してください。'])
            ->and($fields['commercial_flow'])->toBe($tooLong);
    }
    expect(Project::query()->sole()->commercial_flow)->toBe('元の商流');

    $longest = str_repeat('😀', 255);
    put("/agent/projects/{$project->id}", [...commercialFlowInput($longest), ...OpenedRows::field($project)])->assertSessionHasNoErrors();
    expect($project->refresh()->commercial_flow)->toBe($longest);
});

test('編集の画面を開いた後に商流だけが変わっていても、上書きせずに断り、今の商流と入力の両方が出る', function () {
    $project = Project::factory()->createOne(['commercial_flow' => '開いた時の商流']);
    $url = "/agent/projects/{$project->id}";
    actingAs(User::factory()->agent()->createOne());
    $opened = OldInputScreens::shown("{$url}/edit")[0][OpenedRowField::NAME];
    Project::query()->whereKey($project->id)->update(['commercial_flow' => '先の人の商流']);

    put($url, [...commercialFlowInput('後の人の商流'), OpenedRowField::NAME => $opened])->assertRedirect(url("{$url}/edit"));

    expect($project->refresh()->commercial_flow)->toBe('先の人の商流');
    $response = get("{$url}/edit")->assertOk()->assertSeeInOrder(['今の内容', '商流', '先の人の商流']);
    [$fields, $errors] = OldInputScreens::read((string) $response->getContent());
    expect($errors)->toBe([ChangedSinceOpenedException::of('案件', wasOpenedKeySent: true)->getMessage()])
        ->and($fields['commercial_flow'])->toBe('後の人の商流');
});

test('商流は、エンジニアとクライアント担当者の、案件に関わるどの画面にも出ない', function () {
    $engineer = Engineer::factory()->createOne();
    $project = Project::factory()->createOne(['title' => '目印の案件', 'commercial_flow' => COMMERCIAL_FLOW]);
    $contract = Contract::factory()->for($project)->for($engineer)->createOne(['contract_party_type' => ContractPartyType::AgentEngineer, 'start_date' => '2027-01-01', 'end_date' => '2027-12-31']);
    $record = WorkRecord::factory()->createOne(['contract_id' => $contract->id, 'work_date' => '2027-01-12']);
    $report = WorkReport::factory()->for($contract)->createOne();
    $contact = User::factory()->clientContact()->createOne();
    ClientContact::factory()->for($project->client()->sole())->for($contact)->createOne();

    // エージェントには出る（目印が正しいこと）
    actingAs(User::factory()->agent()->createOne());
    get("/agent/projects/{$project->id}")->assertOk()->assertSee(COMMERCIAL_FLOW);

    $screens = [
        [$engineer->user()->sole(), [
            '/engineer', '/engineer/contracts', "/engineer/contracts/{$contract->id}", "/engineer/contracts/{$contract->id}/work-reports/2027-01",
            "/engineer/contracts/{$contract->id}/work-report-files/2027-02", '/engineer/work-records?month=2027-01', "/engineer/work-records/{$record->id}", '/engineer/work-records/create',
        ]],
        [$contact, ['/client', "/client/work-reports/{$report->id}"]],
    ];
    foreach ($screens as [$user, $urls]) {
        session()->invalidate();
        actingAs($user);
        foreach ($urls as $url) {
            $html = (string) get($url)->assertOk()->getContent();
            // 案件の出る画面だけを見ていること（出ない画面では、商流が無くて当たり前になる）
            expect(str_contains($html, '目印の案件'))->toBeTrue($url)
                ->and(str_contains($html, 'もとうけ目印'))->toBeFalse($url)
                ->and(str_contains($html, '商流'))->toBeFalse($url);
        }
        get("/agent/projects/{$project->id}")->assertForbidden();
    }
});

test('デモを始めると、いくつかの案件の詳細に商流が出る。間に入る会社の名前には「（見本）」が付く', function () {
    Storage::fake('local');
    $owner = DemoData::start();
    $projects = Project::query()->whereNotNull('commercial_flow')->get();
    expect($projects)->toHaveCount(7)
        ->and(Project::query()->whereNull('commercial_flow')->count())->toBe(33);

    actingAs($owner);
    foreach ($projects as $project) {
        $flow = (string) $project->commercial_flow;
        get("/agent/projects/{$project->id}")->assertOk()->assertSeeInOrder(['商流', $flow]);
        foreach (explode(' → ', $flow) as $company) {
            expect(str_starts_with($company, '（見本）') || str_starts_with($company, '自社'))->toBeTrue($company);
        }
    }
});
