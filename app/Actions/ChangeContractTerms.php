<?php

namespace App\Actions;

use App\Exceptions\ContractRuleViolationException;
use App\Models\Contract;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * 期間中に契約の条件を変える（ExecPlan 010 U3。project-contract-lifecycle.md「4.3」「4.4」「6.4」）
 *
 * 旧契約の終了日を新しい条件の開始日の前日へ前倒しし、新しい条件の契約を足す。2つは1つのトランザクションで行い、
 * 旧契約だけが閉じた途中の状態を残さない。旧契約の条件は書き換えない（条件の履歴は契約の並びで残る）。
 *
 * - 新しい条件の開始日は毎月1日（旧契約は前の月の末日で閉じる）
 * - 新しい条件の開始日は、旧契約の開始日より後で、旧契約の終了日以前（旧契約に1日以上の期間が残る）
 * - 新しい終了日は新しい開始日以降。条件の値は ContractRules::applyTerms()
 * - 新契約は、旧契約を除く同じ組み合わせのほかの契約と、期間が重ならず、同じ暦月に掛からない
 * - 規則に反したら、何も変えずに ContractRuleViolationException を投げる。旧契約は、エンジニアの行のロックの中で
 *   読み直してから確かめる（渡された $contract は古いことがあり、書き換えない）。ロックと読み取りの約束は ContractRules
 */
final class ChangeContractTerms
{
    /**
     * @return Contract 新しい条件の契約
     *
     * @throws ContractRuleViolationException 規則に反した
     */
    public function handle(
        Contract $contract,
        CarbonInterface $newStartDate,
        CarbonInterface $newEndDate,
        ContractTerms $terms,
    ): Contract {
        $start = ContractRules::date($newStartDate);
        $end = ContractRules::date($newEndDate);

        if ($start->day !== 1) {
            throw new ContractRuleViolationException('条件を変える日（新しい条件の開始日）は、毎月1日にしてください。');
        }

        ContractRules::assertPeriod($start, $end);
        $next = new Contract;
        ContractRules::applyTerms($next, $terms);

        return DB::transaction(function () use ($contract, $next, $start, $end): Contract {
            $current = ContractRules::lockAndReload($contract);

            if ($start->lte(ContractRules::date($current->start_date)) || $start->gt(ContractRules::date($current->end_date))) {
                throw new ContractRuleViolationException('新しい条件の開始日は、今の契約の開始日の翌日から終了日までの日にしてください。');
            }

            ContractRules::assertNoConflict(
                $current->project_id,
                $current->engineer_id,
                $current->contract_party_type,
                $start,
                $end,
                $current->id,
            );

            $current->end_date = ContractRules::attribute($start->subDay());
            $current->save();

            $next->project_id = $current->project_id;
            $next->engineer_id = $current->engineer_id;
            $next->contract_party_type = $current->contract_party_type;
            $next->start_date = ContractRules::attribute($start);
            $next->end_date = ContractRules::attribute($end);
            $next->save();

            return $next;
        });
    }
}
