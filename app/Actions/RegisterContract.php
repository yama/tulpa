<?php

namespace App\Actions;

use App\Enums\ContractPartyType;
use App\Exceptions\ContractRuleViolationException;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * 契約を登録する（ExecPlan 010 U3。project-contract-lifecycle.md「4.3」「4.4」）
 *
 * - 終了日は開始日以降。条件の値は ContractRules::applyTerms()
 * - 同じ組み合わせのほかの契約と、期間が重ならず、同じ暦月に掛からない（前後どちらの契約に対しても）。
 *   これを満たせば、開始日は月の何日でもよい（組み合わせの最初の契約も、間を空けた2つ目以降の契約も）
 * - 規則に反したら、何も保存せずに ContractRuleViolationException を投げる。ロックと読み取りの約束は ContractRules
 */
final class RegisterContract
{
    /**
     * @throws ContractRuleViolationException 規則に反した
     */
    public function handle(
        Engineer $engineer,
        Project $project,
        ContractPartyType $partyType,
        CarbonInterface $startDate,
        CarbonInterface $endDate,
        ContractTerms $terms,
    ): Contract {
        $start = ContractRules::date($startDate);
        $end = ContractRules::date($endDate);
        ContractRules::assertPeriod($start, $end);
        $contract = new Contract;
        ContractRules::applyTerms($contract, $terms);

        return DB::transaction(function () use ($contract, $engineer, $project, $partyType, $start, $end): Contract {
            ContractRules::lockEngineer($engineer->id);
            ContractRules::assertNoConflict($project->id, $engineer->id, $partyType, $start, $end, null);

            $contract->project_id = $project->id;
            $contract->engineer_id = $engineer->id;
            $contract->contract_party_type = $partyType;
            $contract->start_date = ContractRules::attribute($start);
            $contract->end_date = ContractRules::attribute($end);
            $contract->save();

            return $contract;
        });
    }
}
