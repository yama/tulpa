<?php

use App\Actions\ChangeContractTerms;
use App\Actions\ContractTerms;
use App\Actions\CorrectContract;
use App\Actions\EndContractEarly;
use App\Actions\ReturnWorkReport;
use App\Actions\WorkReportRules;
use App\Enums\ContractPartyType;
use App\Enums\UserRole;
use App\Enums\WorkReportStatus;
use App\Exceptions\ContractRuleViolationException;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkRecord;
use App\Models\WorkRecordRevision;
use App\Models\WorkReport;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\OpenedRows;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\followingRedirects;
use function Pest\Laravel\travelTo;

// 確認済みの月に掛かる契約の変更（条件の変更・途中終了）と、稼働記録・修正履歴・稼働報告の指す契約の訂正の拒否
// （ExecPlan 017 U4。project-contract-lifecycle.md「4.3」）。テストの名前の先頭の [U4-n] は、ExecPlan の受け入れ条件の [U4] の n 行目。
// 「今」は2027年2月10日（水）10時0分（日本時間）。契約 A は agent_engineer の1月1日〜4月30日

uses(RefreshDatabase::class);

beforeEach(fn () => travelTo(CarbonImmutable::parse('2027-02-10 10:00:00', 'Asia/Tokyo')));

function confirmedMonthContract(string $start = '2027-01-01', string $end = '2027-04-30'): Contract
{
    return Contract::factory()->createOne([
        'contract_party_type' => ContractPartyType::AgentEngineer,
        'start_date' => $start,
        'end_date' => $end,
        'rate' => 500000,
        'settlement_min' => 140,
        'settlement_max' => 180,
        'payment_terms_days' => 30,
    ]);
}

function confirmedMonthReport(Contract $contract, string $month = '2027-01', WorkReportStatus $status = WorkReportStatus::Confirmed): WorkReport
{
    return WorkReport::factory()->for($contract)->createOne(['target_month' => "{$month}-01", 'status' => $status]);
}

/**
 * 契約の操作が変えうる表の全部の行
 *
 * @return array<string, string>
 */
function confirmedMonthRows(): array
{
    $rows = [];
    foreach (['contracts', 'projects', 'engineers', 'work_records', 'work_record_revisions', 'work_reports', 'work_report_events'] as $table) {
        $rows[$table] = DB::table($table)->orderBy('id')->get()->toJson();
    }

    return $rows;
}

function confirmedMonthEnd(Contract $contract, string $end): Contract
{
    return app(EndContractEarly::class)->handle($contract, OpenedRows::key($contract), CarbonImmutable::parse($end));
}

function confirmedMonthChange(Contract $contract, string $start, string $end = '2027-06-30'): Contract
{
    return app(ChangeContractTerms::class)->handle($contract, OpenedRows::key($contract), CarbonImmutable::parse($start), CarbonImmutable::parse($end), new ContractTerms(600000, 140, 180, 30));
}

function confirmedMonthCorrect(Contract $contract, Engineer $engineer): Contract
{
    return app(CorrectContract::class)->handle(
        $contract,
        OpenedRows::key($contract),
        Project::query()->findOrFail($contract->project_id),
        $engineer,
        ContractPartyType::AgentEngineer,
        CarbonImmutable::parse('2027-03-01'),
        CarbonImmutable::parse('2027-04-30'),
        new ContractTerms(500000, 140, 180, 30),
    );
}

function confirmedMonthReason(string $month, string $lastDay): string
{
    return "この契約の{$month}の稼働報告は確認済みなので、{$lastDay}までの契約の期間と条件は変えられません。変えるには、先にこの稼働報告を差し戻してください。";
}

/**
 * 操作が $message で拒否され、どの行も変わらないことを確かめる
 */
function expectConfirmedMonthRejected(Closure $operation, string $message): void
{
    $before = confirmedMonthRows();
    $caught = null;
    try {
        $operation();
    } catch (ContractRuleViolationException $exception) {
        $caught = $exception->getMessage();
    }

    expect($caught)->toBe($message)
        ->and(confirmedMonthRows())->toBe($before);
}

/**
 * 稼働記録を $previous から $new へ移した修正履歴だけを、操作を通さずに置く（記録は動かさない）
 */
function confirmedMonthRevision(Contract $previous, Contract $new, WorkRecord $record): void
{
    $revision = new WorkRecordRevision;
    $revision->work_record_id = $record->id;
    $revision->changed_by_user_id = User::factory()->createOne(['role' => UserRole::Agent])->id;
    $revision->previous_contract_id = $previous->id;
    $revision->previous_work_date = Carbon::parse('2027-01-15');
    $revision->previous_start_time = '09:00:00';
    $revision->previous_end_time = '12:00:00';
    $revision->new_contract_id = $new->id;
    $revision->new_work_date = Carbon::parse('2027-01-16');
    $revision->new_start_time = '09:00:00';
    $revision->new_end_time = '12:00:00';
    $revision->reason = '契約の選び間違い';
    $revision->save();
}

test('[U4-1] 途中終了は、確認済みの最後の月の末日より前の日なら拒否し、末日からなら通す', function (string $start, string $end, array $months, string $rejected, string $accepted, string $month, string $lastDay) {
    /** @var list<string> $months */
    $contract = confirmedMonthContract($start, $end);
    foreach ($months as $confirmed) {
        confirmedMonthReport($contract, $confirmed);
    }

    expectConfirmedMonthRejected(fn () => confirmedMonthEnd($contract, $rejected), confirmedMonthReason($month, $lastDay));
    expect(confirmedMonthEnd($contract, $accepted)->end_date->toDateString())->toBe($accepted);
})->with([
    '1月' => ['2027-01-01', '2027-04-30', ['2027-01'], '2027-01-30', '2027-01-31', '2027年1月', '2027年1月31日'],
    '確認済みの月より前の月の日' => ['2027-01-01', '2027-04-30', ['2027-02'], '2027-01-31', '2027-02-28', '2027年2月', '2027年2月28日'],
    '複数の月なら最後の月で決まる' => ['2027-01-01', '2027-04-30', ['2027-02', '2027-01'], '2027-02-27', '2027-02-28', '2027年2月', '2027年2月28日'],
    'うるう年の2月' => ['2028-01-01', '2028-04-30', ['2028-02'], '2028-02-28', '2028-02-29', '2028年2月', '2028年2月29日'],
    '年またぎ' => ['2026-11-01', '2027-04-30', ['2026-12'], '2026-12-30', '2026-12-31', '2026年12月', '2026年12月31日'],
    '次の月の途中なら通る' => ['2027-01-01', '2027-04-30', ['2027-01'], '2027-01-01', '2027-02-15', '2027年1月', '2027年1月31日'],
]);

test('[U4-1] 月の途中で終わる契約は、その月が確認済みなら、終了日をさらに前倒しできない', function () {
    $contract = confirmedMonthContract(end: '2027-01-20');
    confirmedMonthReport($contract);

    expectConfirmedMonthRejected(fn () => confirmedMonthEnd($contract, '2027-01-19'), confirmedMonthReason('2027年1月', '2027年1月31日'));
});

test('[U4-1] 条件の変更は、新しい条件の開始日からの月に確認済みの月があれば拒否し、確認済みの最後の月の翌月1日からなら通す', function (string $start, string $end, array $months, string $rejected, string $accepted, string $closed, string $month, string $lastDay) {
    /** @var list<string> $months */
    $contract = confirmedMonthContract($start, $end);
    $reports = array_map(fn (string $confirmed): int => confirmedMonthReport($contract, $confirmed)->id, $months);

    expectConfirmedMonthRejected(fn () => confirmedMonthChange($contract, $rejected, '2028-12-31'), confirmedMonthReason($month, $lastDay));

    $next = confirmedMonthChange($contract, $accepted, '2028-12-31');
    expect($next->start_date->toDateString())->toBe($accepted)
        ->and($contract->refresh()->end_date->toDateString())->toBe($closed)
        // 確認済みの報告は、前の契約の行に付いたまま
        ->and(WorkReport::query()->where('contract_id', $contract->id)->orderBy('id')->pluck('id')->all())->toBe($reports)
        ->and($next->workReports()->count())->toBe(0);
})->with([
    '1月と2月' => ['2027-01-01', '2027-04-30', ['2027-01', '2027-02'], '2027-02-01', '2027-03-01', '2027-02-28', '2027年2月', '2027年2月28日'],
    '開始日より後の月' => ['2027-01-01', '2027-04-30', ['2027-03'], '2027-02-01', '2027-04-01', '2027-03-31', '2027年3月', '2027年3月31日'],
    'うるう年の2月' => ['2028-01-01', '2028-04-30', ['2028-02'], '2028-02-01', '2028-03-01', '2028-02-29', '2028年2月', '2028年2月29日'],
    '年またぎ' => ['2026-11-01', '2027-04-30', ['2026-12'], '2026-12-01', '2027-01-01', '2026-12-31', '2026年12月', '2026年12月31日'],
]);

test('[U4-1] 掛かる確認済みの月が複数あれば、拒否の文にすべて挙げる。続く月は範囲にまとめ、掛からない月と確認済みでない月は挙げない', function (array $months, string $list, string $lastDay) {
    /** @var list<string> $months */
    $contract = confirmedMonthContract('2026-10-01', '2027-09-30');
    confirmedMonthReport($contract, '2026-10');
    confirmedMonthReport($contract, '2027-08', WorkReportStatus::Submitted);
    foreach ($months as $month) {
        confirmedMonthReport($contract, $month);
    }
    $message = "この契約の{$list}の稼働報告は確認済みなので、{$lastDay}までの契約の期間と条件は変えられません。変えるには、先にこれらの稼働報告を差し戻してください。";

    expectConfirmedMonthRejected(fn () => confirmedMonthEnd($contract, '2026-10-31'), $message);
    expectConfirmedMonthRejected(fn () => confirmedMonthChange($contract, '2026-11-01', '2027-10-31'), $message);
})->with([
    '続く月（年またぎ。作った順は問わない）' => [['2027-01', '2026-11', '2026-12'], '2026年11月〜2027年1月', '2027年1月31日'],
    '飛び飛びの月' => [['2026-11', '2027-01', '2027-03'], '2026年11月、2027年1月、2027年3月', '2027年3月31日'],
    '続く月と離れた月' => [['2026-12', '2027-01', '2027-02', '2027-05'], '2026年12月〜2027年2月、2027年5月', '2027年5月31日'],
]);

test('[U4-1] 1月だけが確認済みなら、2月1日からと3月1日からの条件の変更は通る', function (string $start) {
    $contract = confirmedMonthContract();
    confirmedMonthReport($contract);

    expect(confirmedMonthChange($contract, $start)->start_date->toDateString())->toBe($start);
})->with(['2027-02-01', '2027-03-01']);

test('[U4-1] 条件の変更で分かれた後は、それぞれの契約の確認済みの月だけで決まる', function () {
    $old = confirmedMonthContract();
    confirmedMonthReport($old);
    $next = confirmedMonthChange($old, '2027-03-01');
    confirmedMonthReport($next, '2027-03');

    // 前の契約は、後ろの契約の3月に止められず、自分の1月にだけ止められる
    expectConfirmedMonthRejected(fn () => confirmedMonthEnd($old, '2027-01-30'), confirmedMonthReason('2027年1月', '2027年1月31日'));
    expect(confirmedMonthEnd($old, '2027-02-10')->end_date->toDateString())->toBe('2027-02-10');
    // 後ろの契約は、自分の3月に止められる
    expectConfirmedMonthRejected(fn () => confirmedMonthEnd($next, '2027-03-30'), confirmedMonthReason('2027年3月', '2027年3月31日'));
    expect(confirmedMonthChange($next, '2027-04-01', '2027-07-31')->start_date->toDateString())->toBe('2027-04-01');
});

test('[U4-1] 提出済みと差戻しの月は、途中終了も条件の変更も止めない', function (WorkReportStatus $status) {
    $ended = confirmedMonthContract();
    $changed = confirmedMonthContract();
    foreach ([$ended, $changed] as $contract) {
        confirmedMonthReport($contract, '2027-01', $status);
        confirmedMonthReport($contract, '2027-02', $status);
    }

    expect(confirmedMonthEnd($ended, '2027-01-30')->end_date->toDateString())->toBe('2027-01-30')
        ->and(confirmedMonthChange($changed, '2027-02-01')->start_date->toDateString())->toBe('2027-02-01');
})->with([
    '提出済み' => WorkReportStatus::Submitted,
    '差戻し' => WorkReportStatus::Returned,
]);

test('[U4-1] 確認済みから差し戻した1月には、1月30日での途中終了が通る', function () {
    $contract = confirmedMonthContract();
    $report = confirmedMonthReport($contract);
    expectConfirmedMonthRejected(fn () => confirmedMonthEnd($contract, '2027-01-30'), confirmedMonthReason('2027年1月', '2027年1月31日'));

    $opened = WorkReport::query()->withLatestEventId()->with('contract')->findOrFail($report->id);
    app(ReturnWorkReport::class)->handle(User::factory()->createOne(['role' => UserRole::Agent]), $opened, WorkReportRules::openedKey($opened), '契約を1月30日で終えるため', CarbonImmutable::now());

    expect(confirmedMonthEnd($contract, '2027-01-30')->end_date->toDateString())->toBe('2027-01-30');
});

test('[U4-1] 操作がエンジニアの行のロックを待つ間に確認された月も、ロックの後に読んだ状態で拒否する', function (Closure $operation) {
    $contract = confirmedMonthContract();
    $report = confirmedMonthReport($contract, '2027-02', WorkReportStatus::Submitted);
    $confirmed = false;
    // 最初のロック（エンジニアの行）を取った直後に、確認が済んだ状態にする
    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$confirmed, $report): void {
        if (! $confirmed && str_contains($query->sql, 'for update')) {
            expect($query->sql)->toContain('`engineers`');
            $confirmed = true;
            $report->status = WorkReportStatus::Confirmed;
            $report->save();
        }
    });

    expect(fn () => $operation($contract))->toThrow(ContractRuleViolationException::class, confirmedMonthReason('2027年2月', '2027年2月28日'))
        ->and($confirmed)->toBeTrue()
        ->and(Contract::query()->sole()->end_date->toDateString())->toBe('2027-04-30');
})->with([
    '途中終了' => [fn (Contract $contract) => confirmedMonthEnd($contract, '2027-02-27')],
    '条件の変更' => [fn (Contract $contract) => confirmedMonthChange($contract, '2027-02-01')],
]);

test('[U4-1] 画面から確認済みの月に掛かる変更を送ると、元の画面に理由が出て、何も変わらない', function (string $screen, array $input) {
    /** @var array<string, mixed> $input */
    $contract = confirmedMonthContract();
    confirmedMonthReport($contract, '2027-02');
    actingAs(User::factory()->createOne(['role' => UserRole::Agent]));
    $before = confirmedMonthRows();

    followingRedirects()
        ->put(route("agent.clients.contracts.{$screen}.update", $contract), [...$input, ...OpenedRows::field($contract)])
        ->assertOk()
        ->assertSee(confirmedMonthReason('2027年2月', '2027年2月28日'));
    expect(confirmedMonthRows())->toBe($before);
})->with([
    '途中終了' => ['early-end', ['end_date' => '2027-02-27']],
    '条件の変更' => ['terms', ['start_date' => '2027-02-01', 'end_date' => '2027-06-30', 'rate' => '600000', 'settlement_min' => '140', 'settlement_max' => '180', 'payment_terms_days' => '30']],
]);

test('[U4-2] 開始日より前の契約でも、修正履歴だけが指していれば、修正の前と後のどちらの契約でも訂正を拒否する', function (bool $asPrevious) {
    $contract = confirmedMonthContract('2027-03-01');
    $other = confirmedMonthContract();
    $record = WorkRecord::factory()->for($other)->createOne();
    $asPrevious ? confirmedMonthRevision($contract, $other, $record) : confirmedMonthRevision($other, $contract, $record);
    $engineer = Engineer::factory()->createOne();

    expect($contract->workRecords()->exists())->toBeFalse()
        ->and($contract->workReports()->exists())->toBeFalse();
    expectConfirmedMonthRejected(fn () => confirmedMonthCorrect($contract, $engineer), CorrectContract::HAS_WORK_RECORD_REVISIONS);
})->with(['修正前の契約' => true, '修正後の契約' => false]);

test('[U4-2] 開始日より前の契約でも、稼働報告だけが指していれば、どの状態でも訂正を拒否する', function (WorkReportStatus $status) {
    $contract = confirmedMonthContract('2027-03-01');
    confirmedMonthReport($contract, '2027-03', $status);
    $engineer = Engineer::factory()->createOne();

    expectConfirmedMonthRejected(fn () => confirmedMonthCorrect($contract, $engineer), CorrectContract::HAS_WORK_REPORTS);
})->with([
    '提出済み' => WorkReportStatus::Submitted,
    '差戻し' => WorkReportStatus::Returned,
    '確認済み' => WorkReportStatus::Confirmed,
]);

test('[U4-2] 訂正がエンジニアの行のロックを待つ間に付いた修正履歴と稼働報告も、ロックの後に読んだ状態で拒否する', function (Closure $attach, string $message) {
    $contract = confirmedMonthContract('2027-03-01');
    $other = confirmedMonthContract();
    $record = WorkRecord::factory()->for($other)->createOne();
    $engineer = Engineer::factory()->createOne();
    $before = $contract->refresh()->getAttributes();
    $attached = false;
    // 最初のロック（契約のエンジニアの行）を取った直後に、別の操作が契約を使った状態にする
    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$attached, $attach, $contract, $other, $record): void {
        if (! $attached && str_contains($query->sql, 'for update')) {
            expect($query->sql)->toContain('`engineers`')
                ->and($query->bindings)->toContain($contract->engineer_id);
            $attached = true;
            $attach($contract, $other, $record);
        }
    });

    expect(fn () => confirmedMonthCorrect($contract, $engineer))->toThrow(ContractRuleViolationException::class, $message)
        ->and($attached)->toBeTrue()
        ->and(Contract::query()->findOrFail($contract->id)->getAttributes())->toBe($before);
})->with([
    '修正履歴' => [fn (Contract $contract, Contract $other, WorkRecord $record) => confirmedMonthRevision($contract, $other, $record), CorrectContract::HAS_WORK_RECORD_REVISIONS],
    '稼働報告' => [fn (Contract $contract, Contract $other, WorkRecord $record) => confirmedMonthReport($contract, '2027-03', WorkReportStatus::Returned), CorrectContract::HAS_WORK_REPORTS],
]);

test('[U4-2] 記録・修正履歴・報告がほかの契約だけを指していれば、訂正は通る', function () {
    $contract = confirmedMonthContract('2027-03-01');
    $other = confirmedMonthContract();
    confirmedMonthRevision($other, $other, WorkRecord::factory()->for($other)->createOne());
    confirmedMonthReport($other);
    $engineer = Engineer::factory()->createOne();

    expect(confirmedMonthCorrect($contract, $engineer)->engineer_id)->toBe($engineer->id);
});

test('[U4-2] 訂正の画面から送ると、訂正できない理由が出て、何も変わらない', function () {
    $contract = confirmedMonthContract('2027-03-01');
    confirmedMonthReport($contract, '2027-03', WorkReportStatus::Returned);
    actingAs(User::factory()->createOne(['role' => UserRole::Agent]));
    $before = confirmedMonthRows();

    followingRedirects()
        ->put(route('agent.clients.contracts.update', $contract), [
            ...OpenedRows::field($contract),
            'project_id' => $contract->project_id, 'engineer_id' => $contract->engineer_id, 'contract_party_type' => ContractPartyType::AgentEngineer->value,
            'start_date' => '2027-03-01', 'end_date' => '2027-05-31', 'rate' => '500000', 'settlement_min' => '140', 'settlement_max' => '180', 'payment_terms_days' => '30',
        ])
        ->assertOk()
        ->assertSee(CorrectContract::HAS_WORK_REPORTS);
    expect(confirmedMonthRows())->toBe($before);
});
