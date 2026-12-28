<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Models\WorkReport;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * エージェントとオーナーの入口（ExecPlan 017 U3。requirements.md「5.3.1」）。確認待ちの稼働報告を、提出の古い順に出す
 */
final class DashboardController extends Controller
{
    public function __invoke(): View
    {
        Gate::authorize('viewAny', WorkReport::class);

        return view('agent.dashboard', ['waiting' => WorkReport::query()->waitingOnAgentDashboard()->get()]);
    }
}
