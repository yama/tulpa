<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Models\EngineerLead;
use App\Models\User;
use App\Models\WorkReport;
use App\View\DashboardTasks;
use App\View\FirstSteps;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * エージェントとオーナーの入口（requirements.md「5.3.1」、ui-and-screen-design.md「3.2」）。対応が要るものだけを出す。何を、どの順に出すかは
 * DashboardTasks が決める（ExecPlan 039 U1）。導入した直後だけの「はじめに」は FirstSteps が決める（同 U2）
 */
final class DashboardController extends Controller
{
    public function __invoke(#[CurrentUser] User $user, DashboardTasks $dashboardTasks): View
    {
        Gate::authorize('viewAny', WorkReport::class);
        Gate::authorize('viewAny', EngineerLead::class);

        $tasks = $dashboardTasks->on(now());

        return view('agent.dashboard', ['tasks' => $tasks, 'firstSteps' => FirstSteps::links($user, $tasks)]);
    }
}
