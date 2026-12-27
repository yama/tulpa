<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Contract;
use App\Models\User;
use App\Models\WorkReport;
use Illuminate\Auth\Access\Response;

/**
 * 月次稼働報告を見て・提出し・確認してよい範囲（ExecPlan 016 U1、017 U1。access-control-and-roles.md「4」「6.4」）。使う操作だけを書く（書かない操作は、Laravel がすべて拒否する）。
 *
 * - view・submit はエンジニア本人の分。提出するまで報告の行が無いので、報告でなく契約で判定する（Gate::authorize('view', [WorkReport::class, $contract])）。
 * - viewSubmitted・review はクライアント担当者の分。提出された報告（行がある）だけが対象なので、報告で判定する
 * オーナーとエージェントには、見せる画面を作る単位で足す（ExecPlan 017 U3）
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
     * 提出された報告を見る。範囲は review と同じ
     */
    public function viewSubmitted(User $user, WorkReport $report): Response
    {
        return self::onlyOwnCompany($user, $report);
    }

    /**
     * 提出された報告を確認・差戻しする。範囲は viewSubmitted と同じ。状態によってできるかは操作（ConfirmWorkReport・ReturnWorkReport）が決める
     */
    public function review(User $user, WorkReport $report): Response
    {
        return self::onlyOwnCompany($user, $report);
    }

    /**
     * 自社の案件の報告だけを許す（案件ごとの担当の割り当ては持たない。access-control-and-roles.md「4」の補足）。ほかは 404（データの存在を漏らさない）。
     * 呼ぶ側は、契約と案件を要る列だけで先に読んでおく（WorkReport::withClientNames）
     */
    private static function onlyOwnCompany(User $user, WorkReport $report): Response
    {
        // ClientContact の無いユーザーを、null どうしで会社と一致させない
        $contact = $user->clientContact;
        $project = $report->contract?->project;

        return $user->role === UserRole::ClientContact
            && $contact !== null
            && $project !== null
            && $project->client_id === $contact->client_id
                ? Response::allow()
                : Response::denyAsNotFound();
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
