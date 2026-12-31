<?php

namespace App\Http\Controllers\Agent;

use App\Actions\EngineerLeadFileLimit;
use App\Actions\RegisterEngineerLead;
use App\Enums\InvitationType;
use App\Http\Controllers\Controller;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\InterviewSupplement;
use App\Models\Invitation;
use App\Services\EngineerLeadDuplicates;
use App\Services\EngineerRegistrationSettings;
use App\Services\LinkIssuance;
use App\Services\MailSettings;
use App\Services\OwnEngineerLead;
use App\Services\RegistrationNoticeSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * エンジニアの一覧と詳細（ExecPlan 011 U7。requirements.md「5.3.3」のエンジニア中心のビュー）。
 *
 * 一覧には、招待中の人と、エンジニア（稼働中か）と、まだエンジニアに結ばれていない見込みエンジニアを並べる（ExecPlan 011 の Decision Log）。
 * ルートのロールの制限（オーナーとエージェント）に加えて、どの画面も Policy を通す。エンジニアは招待で作り（EngineerInvitationController）、編集は作らない。
 * 検索・並べ替え・ページ送りは作らない（ロードマップ「4.1」）
 */
final class EngineerController extends Controller
{
    public function index(EngineerRegistrationSettings $registrationSettings, EngineerLeadDuplicates $duplicates, LinkIssuance $links, MailSettings $mail, EngineerLeadFileLimit $fileLimit, RegistrationNoticeSettings $noticeSettings): View
    {
        Gate::authorize('viewAny', Engineer::class);
        Gate::authorize('viewAny', EngineerLead::class);
        Gate::authorize('viewAny', Invitation::class);

        // 稼働中かは、日本時間の今日で決める（project-contract-lifecycle.md「4.3」）。出す列だけを取り出す
        $today = CarbonImmutable::today();

        return view('agent.engineers.index', [
            // 登録も取り消しもされていない、エンジニアの招待（担当者の招待は、クライアントの詳細に出す）。期限切れも、再発行か取り消しまで残す（open-questions.md「2.8」）
            'invitations' => Invitation::query()->where('type', InvitationType::Engineer)->orderBy('id')->get(Invitation::LISTED_COLUMNS),
            // 再発行できない理由。取り消しは、これによらずできる
            'linkRefusal' => $links->refusal(),
            // 再発行してもメールが送られない理由
            'mailRefusals' => $mail->refusals(),
            'engineers' => Engineer::query()
                ->select(['engineers.id', 'engineers.user_id'])
                ->with(['user' => fn ($query) => $query->select(['id', 'name', 'email'])])
                ->withActive($today)
                ->orderBy('engineers.id')
                ->get(),
            'leads' => EngineerLead::query()
                ->whereDoesntHave('engineer')
                ->orderBy('id')
                ->get(['id', 'name', 'email', 'created_at', 'status', 'next_action_on']),
            'duplicateLeadIds' => $duplicates->unregisteredLeadIds(),
            'registrationSettings' => $registrationSettings,
            // 登録フォームで、添えるファイルを受け取れるか（ExecPlan 031 U4）。閉じていれば画面に出さないので、合計を数えない
            'canReceiveFile' => $fileLimit->kilobytes > 0,
            'isRegistrationFileFull' => $registrationSettings->isOpen() && RegisterEngineerLead::hasReachedFileTotalLimit(),
            // 新規登録の通知の宛先か、送らない理由（ExecPlan 033 U1）
            'noticeSettings' => $noticeSettings,
        ]);
    }

    public function show(Engineer $engineer): View
    {
        Gate::authorize('view', $engineer);
        Gate::authorize('viewAny', InterviewSupplement::class);

        // 見込みは、本人が補足を書けるか（OwnEngineerLead）を見る列だけを読む（ExecPlan 034 U3）。
        // 契約は agent_client を含む全組み合わせ（エージェントとオーナーは全件を見る。access-control-and-roles.md「4」）。
        // 出す列だけを取り出す
        $engineer->load([
            'user' => fn ($query) => $query->select(['id', 'name', 'email']),
            'engineerLead' => fn ($query) => $query->select(['id', 'email']),
            'skillSheet' => fn ($query) => $query->select(['id', 'engineer_id', 'skills', 'ai_skills', 'experience']),
            'contracts' => fn ($query) => $query
                ->select(['id', 'project_id', 'engineer_id', 'contract_party_type', 'start_date', 'end_date'])
                ->orderBy('start_date')
                ->orderBy('id'),
            'contracts.project' => fn ($query) => $query->select(['id', 'client_id', 'title']),
            'contracts.project.client' => fn ($query) => $query->select(['id', 'name']),
        ]);

        $lead = $engineer->engineerLead;
        // isOwn() が、読み込み済みの Engineer を使う（もう一度問い合わせない）
        $user = $engineer->user?->setRelation('engineer', $engineer);

        return view('agent.engineers.show', [
            'engineer' => $engineer,
            'canWriteSupplement' => $user !== null && $lead !== null && OwnEngineerLead::isOwn($user, $lead),
            'supplementCount' => $lead?->interviewSupplements()->notErased()->count() ?? 0,
            'latestSupplement' => $lead?->interviewSupplements()->notErased()->newestFirst()->first(['logged_at']),
        ]);
    }
}
