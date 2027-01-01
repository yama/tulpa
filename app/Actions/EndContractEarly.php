<?php

namespace App\Actions;

use App\Exceptions\ChangedSinceOpenedException;
use App\Exceptions\ContractRuleViolationException;
use App\Models\Contract;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * 契約を途中で終える（ExecPlan 010 U3。project-contract-lifecycle.md「4.3」）。終了日だけを前倒しする
 *
 * - 新しい終了日は開始日以降（開始日と同じ日にはできる）で、今の終了日より前
 * - 確認済みの稼働報告の月に掛かるなら拒否する（確認済みの最後の月の末日以降の日にだけ終えられる。ExecPlan 017 U4）
 * - 期間を縮めるだけなので、ほかの契約との重なりと暦月は変わらない。月の途中で終えた契約の続きは、翌月1日から登録できる
 * - 画面を開いた時点の内容と、読み直した契約が違えば断る（OpenedRow）
 * - 規則に反したら、何も変えずに ContractRuleViolationException を投げる。契約は、エンジニアの行のロックの中で読み直してから
 *   確かめる（渡された $contract は古いことがあり、書き換えない）。ロックと読み取りの約束は ContractRules
 */
final class EndContractEarly
{
    /**
     * @param  string  $openedKey  画面を開いた時点の OpenedRow::key()。送られなければ空文字
     * @return Contract 終了日を変えた契約（渡されたのと同じ行を、読み直したもの）
     *
     * @throws ContractRuleViolationException 規則に反した
     * @throws ChangedSinceOpenedException 画面を開いた後に、契約の内容が変わっている
     */
    public function handle(Contract $contract, string $openedKey, CarbonInterface $newEndDate): Contract
    {
        $end = ContractRules::date($newEndDate);

        return DB::transaction(function () use ($contract, $openedKey, $end): Contract {
            $current = ContractRules::lockAndReload($contract);
            OpenedRow::assertUnchanged($current, $openedKey);
            ContractRules::assertPeriod(ContractRules::date($current->start_date), $end);

            if ($end->gte(ContractRules::date($current->end_date))) {
                throw new ContractRuleViolationException('途中終了の日は、今の終了日より前の日にしてください。');
            }

            ContractRules::assertNoConfirmedMonthAfter($current, $end);

            $current->end_date = ContractRules::attribute($end);
            $current->save();

            return $current;
        });
    }
}
