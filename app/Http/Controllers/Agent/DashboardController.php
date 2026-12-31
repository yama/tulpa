<?php

namespace App\Http\Controllers\Agent;

use App\Actions\RegisterEngineerLead;
use App\Http\Controllers\Controller;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\WorkReport;
use App\Services\EngineerRegistrationSettings;
use App\View\AgentDisplay;
use App\View\TodayInterviews;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * エージェントとオーナーの入口（requirements.md「5.3.1」、ui-and-screen-design.md「3.2」）。対応が要るものだけを出す。
 * 確認待ちの稼働報告を提出の古い順に（ExecPlan 017 U3）、初回連絡が未実施の見込みエンジニアを登録の古い順に LEADS_SHOWN 人まで出し、
 * 登録フォームの受付が全体の上限で止まっているか、添えるファイルの受け取りが合計の上限で
 * 止まっていれば知らせる（ExecPlan 028 U3、031 U4）。フォームを開けている間、いちばん新しい新規登録の通知を送れなかったことと、初回連絡が未実施の人へ
 * 受付完了メールを送れなかったことも出す（ExecPlan 033 U3。open-questions.md「2.20」）。面談が今日の人を、
 * 時刻の順に、リマインダーの結果と一緒に出す（ExecPlan 038 U4。同「2.25」）
 */
final class DashboardController extends Controller
{
    /** 初回連絡が未実施の人を並べる上限（残りの人数は、全員の数で分かる） */
    public const LEADS_SHOWN = 20;

    public function __invoke(EngineerRegistrationSettings $registrationSettings): View
    {
        Gate::authorize('viewAny', WorkReport::class);
        Gate::authorize('viewAny', EngineerLead::class);

        $isOpen = $registrationSettings->isOpen();
        $latestNotice = $isOpen ? EngineerLeadMail::latestNotice() : null;

        return view('agent.dashboard', [
            'todayInterviews' => TodayInterviews::on(now()),
            'waiting' => WorkReport::query()->waitingOnAgentDashboard()->get(),
            'leads' => EngineerLead::query()->awaitingFirstContact()
                ->with(['assignedAgent' => fn ($query) => $query->select(AgentDisplay::NAME_COLUMNS), 'latestAcknowledgement'])
                ->orderBy('created_at')->orderBy('id')
                ->limit(self::LEADS_SHOWN)
                ->get(['id', 'name', 'created_at', 'assigned_agent_id']),
            'leadCount' => EngineerLead::query()->awaitingFirstContact()->count(),
            'undeliveredNotice' => $latestNotice?->isUndelivered() === true ? $latestNotice : null,
            'isRegistrationFull' => $isOpen && RegisterEngineerLead::hasReachedDailyLimit(),
            'isRegistrationFileFull' => $isOpen && RegisterEngineerLead::hasReachedFileTotalLimit(),
        ]);
    }
}
