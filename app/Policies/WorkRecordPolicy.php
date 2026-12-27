<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\WorkRecord;
use Illuminate\Auth\Access\Response;

/**
 * 稼働記録を見て・変えてよい範囲（ExecPlan 015 U2・U3。access-control-and-roles.md「4」「6.4」）。使う操作だけを書く（書かない操作は、Laravel がすべて拒否する）。
 *
 * 許すのはエンジニア本人だけ。オーナーとエージェントには、契約の月の記録を稼働報告の画面で見せ（WorkReportPolicy::view。ExecPlan 017 U3）、
 * 1件の記録の画面と修正履歴は見せない。記録を変える操作も持たせない（work-record-and-report-design.md「5.5」）。
 * そのため、オーナーとエージェントに全件を許す EngineerDataPolicy は継承しない
 */
class WorkRecordPolicy
{
    /**
     * 1件の記録と修正履歴を見る。範囲は update と同じ
     */
    public function view(User $user, WorkRecord $workRecord): Response
    {
        return self::onlyOwn($user, $workRecord);
    }

    /**
     * 閉じる・直す。範囲は view と同じ
     */
    public function update(User $user, WorkRecord $workRecord): Response
    {
        return self::onlyOwn($user, $workRecord);
    }

    /**
     * 本人の、エンジニアが当事者の組み合わせの契約の記録だけを許す。ほかは 404（データの存在を漏らさない）。
     * 呼ぶ側は、契約を要る列だけで先に読んでおく（WorkRecord::withContractNames）
     */
    private static function onlyOwn(User $user, WorkRecord $workRecord): Response
    {
        // Engineer の無いユーザーを、null どうしで持ち主と一致させない
        $engineer = $user->engineer;
        $contract = $workRecord->contract;

        return $user->role === UserRole::Engineer
            && $engineer !== null
            && $contract !== null
            && $contract->engineer_id === $engineer->id
            && $contract->contract_party_type->hasEngineerAsParty()
                ? Response::allow()
                : Response::denyAsNotFound();
    }
}
