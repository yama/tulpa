<?php

use App\Models\Contract;
use App\Models\Project;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\OldInputScreens;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

// 入力の誤りで戻る前に、別のタブで別の人・契約・月の画面を開いても、前の入力がそこに出ないこと（App\View\OldInputScreen）。
// 見込みエンジニアの画面は EngineerLeadContactTest、招待の画面は EngineerLeadInvitationTest

uses(RefreshDatabase::class);

beforeEach(fn () => travelTo(CarbonImmutable::parse('2027-02-10 20:00:00', 'Asia/Tokyo')));

/** 操作が規則に反すると断る入力でも、検査は通る形の契約の条件 */
const OLD_INPUT_TERMS = ['rate' => '510000', 'settlement_min' => '', 'settlement_max' => '', 'payment_terms_days' => '10'];

test('契約の誤りで戻る前に別の契約の画面を開いても、前の入力と誤りの文は出ず、元の画面には残る', function (Closure $arrange) {
    /** @var Closure(): array{string, string, string, array<string, string>, string, list<string>} $arrange */
    actingAs(User::factory()->agent()->createOne());
    OldInputScreens::assertKeptOnlyOn(...$arrange());
})->with([
    '条件の変更、入力の検査' => [fn (): array => oldInputTerms(['start_date' => '2027-03-01', 'rate' => ''], '単価を入力してください。')],
    '条件の変更、操作の拒否' => [fn (): array => oldInputTerms(['start_date' => '2027-03-02'], '条件を変える日（新しい条件の開始日）は、毎月1日にしてください。')],
    '途中終了、入力の検査' => [fn (): array => oldInputEarlyEnd('2027/06/30', '途中終了の日は日付（例: 2027-04-01）で入力してください。')],
    '途中終了、操作の拒否' => [fn (): array => oldInputEarlyEnd('2027-12-31', '途中終了の日は、今の終了日より前の日にしてください。')],
    '登録、入力の検査' => [fn (): array => oldInputNewContract(['rate' => ''], '単価を入力してください。')],
    '登録、操作の拒否' => [fn (): array => oldInputNewContract(['end_date' => '2027-01-31'], '終了日が開始日より前です。終了日は開始日以降の日にしてください。')],
    '開始前の修正、入力の検査' => [fn (): array => oldInputCorrection(['rate' => ''], '単価を入力してください。')],
    '開始前の修正、操作の拒否' => [fn (): array => oldInputCorrection(['end_date' => '2027-01-31'], '終了日が開始日より前です。終了日は開始日以降の日にしてください。')],
]);

/**
 * @param  array<string, string>  $input
 * @return array{string, string, string, array<string, string>, string, list<string>}
 */
function oldInputTerms(array $input, string $message): array
{
    [$contract, $other] = Contract::factory()->count(2)->create();
    $url = "/agent/contracts/{$contract->id}/terms";

    return [$url, 'PUT', $url, [...OLD_INPUT_TERMS, 'end_date' => '2027-06-30', ...$input], $message, [
        "/agent/contracts/{$other->id}/terms", "/agent/contracts/{$other->id}/early-end", "/agent/contracts/{$contract->id}/early-end",
    ]];
}

/**
 * @return array{string, string, string, array<string, string>, string, list<string>}
 */
function oldInputEarlyEnd(string $endDate, string $message): array
{
    [$contract, $other] = Contract::factory()->count(2)->create();
    $url = "/agent/contracts/{$contract->id}/early-end";

    return [$url, 'PUT', $url, ['end_date' => $endDate], $message, [
        "/agent/contracts/{$other->id}/early-end", "/agent/contracts/{$other->id}/terms", "/agent/contracts/{$contract->id}/terms",
    ]];
}

/**
 * @param  array<string, string>  $input
 * @return array{string, string, string, array<string, string>, string, list<string>}
 */
function oldInputNewContract(array $input, string $message): array
{
    [$project, $other] = Project::factory()->count(2)->create();
    $future = Contract::factory()->createOne(['start_date' => '2027-05-01']);

    return ["/agent/projects/{$project->id}/contracts/create", 'POST', "/agent/projects/{$project->id}/contracts", [
        ...OLD_INPUT_TERMS, 'engineer_id' => (string) $future->engineer_id, 'contract_party_type' => 'agent_client',
        'start_date' => '2027-04-01', 'end_date' => '2027-06-30', ...$input,
    ], $message, ["/agent/projects/{$other->id}/contracts/create", "/agent/contracts/{$future->id}/edit"]];
}

/**
 * @param  array<string, string>  $input
 * @return array{string, string, string, array<string, string>, string, list<string>}
 */
function oldInputCorrection(array $input, string $message): array
{
    [$contract, $other] = Contract::factory()->count(2)->create(['start_date' => '2027-05-01']);

    return ["/agent/contracts/{$contract->id}/edit", 'PUT', "/agent/contracts/{$contract->id}", [
        ...OLD_INPUT_TERMS, 'project_id' => (string) $contract->project_id, 'engineer_id' => (string) $contract->engineer_id,
        'contract_party_type' => 'agent_client', 'start_date' => '2027-04-01', 'end_date' => '2027-06-30', ...$input,
    ], $message, ["/agent/contracts/{$other->id}/edit", "/agent/projects/{$contract->project_id}/contracts/create"]];
}
