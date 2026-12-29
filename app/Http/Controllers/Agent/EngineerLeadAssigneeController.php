<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Http\Requests\AssignEngineerLeadRequest;
use App\Models\EngineerLead;
use App\View\Notice;
use Illuminate\Http\RedirectResponse;

/**
 * 見込みエンジニアの担当者を決める・変える・外す（ExecPlan 028 U3。access-control-and-roles.md「6.10」）。
 * 権限（EngineerLeadPolicy::update）は AssignEngineerLeadRequest が確かめる。2人が同時に変えると、後の人の値になる（open-questions.md「2.14」）
 */
final class EngineerLeadAssigneeController extends Controller
{
    public function update(AssignEngineerLeadRequest $request, EngineerLead $engineerLead): RedirectResponse
    {
        $agentId = $request->assignedAgentId();
        $engineerLead->forceFill(['assigned_agent_id' => $agentId])->save();

        return redirect()->route('agent.engineers.leads.show', $engineerLead)
            ->with(Notice::SESSION_KEY, $agentId === null ? '担当者を未定にしました。' : '担当者を保存しました。');
    }
}
