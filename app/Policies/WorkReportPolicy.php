<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Enums\WorkReportStatus;
use App\Models\Contract;
use App\Models\User;
use App\Models\WorkReport;
use Illuminate\Auth\Access\Response;

/**
 * 月次稼働報告を見て・提出し・確認してよい範囲（ExecPlan 016 U1、017 U1・U3、025 U1。access-control-and-roles.md「4」「6.4」）。使う操作だけを書く（書かない操作は、Laravel がすべて拒否する）。
 *
 * - viewAny は、会社を問わない一覧（ダッシュボードの確認待ち）。オーナーとエージェントだけ
 * - view・submit は契約で判定する（提出するまで報告の行が無い。Gate::authorize('view', [WorkReport::class, $contract])）。見るのは、
 *   エンジニア本人と、オーナー・エージェント。提出はエンジニア本人だけ
 * - viewSubmitted・review は報告で判定する（提出された報告だけが対象）。viewSubmitted はクライアント担当者の画面だけが使い、
 *   確認・差戻しは、クライアント担当者と、オーナー・エージェント
 * - downloadFile は、クライアント担当者に現場指定のファイルを渡してよいか。viewSubmitted より狭い（差戻しの間は、画面は開けるがファイルは渡さない）
 * オーナーとエージェントに許すのは、エンジニアが当事者の組み合わせのすべての契約（agent_client には記録も報告も付かないので 404）
 */
class WorkReportPolicy
{
    /**
     * すべての契約の報告を並べた一覧を見る
     */
    public function viewAny(User $user): bool
    {
        return self::isAgency($user);
    }

    /**
     * 契約の月の記録と報告を見る。提出前の月も含む
     */
    public function view(User $user, Contract $contract): Response
    {
        return self::isAgency($user) ? self::onlyEngineerParty($contract) : self::onlyOwn($user, $contract);
    }

    /**
     * 契約の月の報告を提出する。オーナーとエージェントの代理の提出は無い
     */
    public function submit(User $user, Contract $contract): Response
    {
        return self::onlyOwn($user, $contract);
    }

    /**
     * クライアント担当者用の画面で、提出された報告を見る
     */
    public function viewSubmitted(User $user, WorkReport $report): Response
    {
        return self::onlyOwnCompany($user, $report);
    }

    /**
     * クライアント担当者が、今の提出の現場指定のファイルを取り出す（work-record-and-report-design.md「7」）。画面に名前とリンクを出すかも、これで決める。
     * 差戻しの間も、報告は前の提出のファイルを指したままなので、状態を見る。間違ったファイルを見せるのを止める手段は、差戻しだけ
     *
     * @param  WorkReport  $report  WorkReport::withClientNames と work_report_file_id を読んだもの
     */
    public function downloadFile(User $user, WorkReport $report): Response
    {
        $isAvailable = match ($report->status) {
            WorkReportStatus::Submitted, WorkReportStatus::Confirmed => true,
            WorkReportStatus::Draft, WorkReportStatus::Returned => false,
        };

        return $isAvailable && $report->work_report_file_id !== null
            ? self::onlyOwnCompany($user, $report)
            : Response::denyAsNotFound();
    }

    /**
     * 提出された報告を確認・差戻しする。状態によってできるか（確認済みを戻せるのはオーナーとエージェントだけなど）は操作（ConfirmWorkReport・ReturnWorkReport）が決める
     */
    public function review(User $user, WorkReport $report): Response
    {
        return self::isAgency($user) ? self::onlyEngineerParty($report->contract) : self::onlyOwnCompany($user, $report);
    }

    private static function isAgency(User $user): bool
    {
        return in_array($user->role, [UserRole::Owner, UserRole::Agent], true);
    }

    /**
     * エンジニアが当事者の組み合わせの契約だけを許す。ほかは 404
     */
    private static function onlyEngineerParty(?Contract $contract): Response
    {
        return $contract !== null && $contract->contract_party_type->hasEngineerAsParty()
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    /**
     * 自社の案件の報告だけを許す（案件ごとの担当の割り当ては持たない。access-control-and-roles.md「4」の補足）。ほかは 404（データの存在を漏らさない）。
     * 呼ぶ側は、契約と案件を要る列だけで先に読んでおく（WorkReport::withClientNames）
     */
    private static function onlyOwnCompany(User $user, WorkReport $report): Response
    {
        // ClientContact の無いユーザーを、null どうしで会社と一致させない
        $clientId = $user->contactClientId();
        $project = $report->contract?->project;

        return $user->role === UserRole::ClientContact
            && $clientId !== null
            && $project !== null
            && $project->client_id === $clientId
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
