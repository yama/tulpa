<?php

namespace App\Actions;

use App\Exceptions\ChangedSinceOpenedException;
use App\Exceptions\ContractRuleViolationException;
use App\Models\Contract;
use Carbon\CarbonImmutable;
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
 * - 条件（単価・精算幅の下限と上限・支払いサイト）と終了日が、すべて今の契約と同じなら拒否する（終了日だけ違うのは通す）
 * - 新しい条件の開始日からの月に、旧契約の確認済みの稼働報告があれば拒否する（ExecPlan 017 U4）
 * - 新契約は、旧契約を除く同じ組み合わせのほかの契約と、期間が重ならず、同じ暦月に掛からない
 * - 画面を開いた時点の内容と、読み直した契約が違えば断る（OpenedRow。先に途中終了した契約の続きを、前の終了日のまま作らない）
 * - 規則に反したら、何も変えずに ContractRuleViolationException を投げる。旧契約は、エンジニアの行のロックの中で
 *   読み直してから確かめる（渡された $contract は古いことがあり、書き換えない）。ロックと読み取りの約束は ContractRules
 */
final class ChangeContractTerms
{
    /**
     * @param  string  $openedKey  画面を開いた時点の OpenedRow::key()。送られなければ空文字
     * @return Contract 新しい条件の契約
     *
     * @throws ContractRuleViolationException 規則に反した
     * @throws ChangedSinceOpenedException 画面を開いた後に、契約の内容が変わっている
     */
    public function handle(
        Contract $contract,
        string $openedKey,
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

        return DB::transaction(function () use ($contract, $openedKey, $next, $start, $end): Contract {
            $current = ContractRules::lockAndReload($contract);
            OpenedRow::assertUnchanged($current, $openedKey);

            if ($start->lte(ContractRules::date($current->start_date)) || $start->gt(ContractRules::date($current->end_date))) {
                throw new ContractRuleViolationException('新しい条件の開始日は、今の契約の開始日の翌日から終了日までの日にしてください。');
            }

            if (self::unchanged($current, $next, $end)) {
                throw new ContractRuleViolationException('条件も終了日も今の契約と同じです。変える値を入れてください。');
            }

            ContractRules::assertNoConfirmedMonthAfter($current, $start->subDay());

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

    /**
     * 新しい条件と終了日が、すべて今の契約（読み直した値）と同じか。整数の列は DB からも整数で読むので、型も含めて比べる
     */
    private static function unchanged(Contract $current, Contract $next, CarbonImmutable $end): bool
    {
        $columns = ['rate', 'settlement_min', 'settlement_max', 'payment_terms_days'];

        return $current->only($columns) === $next->only($columns)
            && $end->equalTo(ContractRules::date($current->end_date));
    }
}
