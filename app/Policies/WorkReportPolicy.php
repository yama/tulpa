<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Contract;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * 月次稼働報告を見て・提出してよい範囲（ExecPlan 016 U1。access-control-and-roles.md「4」「6.4」）。使う操作だけを書く（書かない操作は、Laravel がすべて拒否する）。
 *
 * 提出するまで報告の行が無いので、報告でなく契約で判定する（Gate::authorize('view', [WorkReport::class, $contract])）。
 * 許すのはエンジニア本人だけ。オーナー・エージェント・クライアント担当者には、見せる画面を作る ExecPlan で足す（ExecPlan 016 の Decision Log）
 */
class WorkReportPolicy
{
    /**
     * 契約の月の報告を見る。範囲は submit と同じ
     */
    public function view(User $user, Contract $contract): Response
    {
        return self::onlyOwn($user, $contract);
    }

    /**
     * 契約の月の報告を提出する。範囲は view と同じ
     */
    public function submit(User $user, Contract $contract): Response
    {
        return self::onlyOwn($user, $contract);
    }

    /**
     * 本人の、エンジニアが当事者の組み合わせの契約だけを許す。ほかは 404（データの存在を漏らさない）
     */
    private static function onlyOwn(User $user, Contract $contract): Response
    {
        // Engineer の無いユーザーを、null どうしで持ち主と一致させない
        $engineer = $user->engineer;

        return $user->role === UserRole::Engineer
            && $engineer !== null
            && $contract->engineer_id === $engineer->id
            && $contract->contract_party_type->hasEngineerAsParty()
                ? Response::allow()
                : Response::denyAsNotFound();
    }
}
