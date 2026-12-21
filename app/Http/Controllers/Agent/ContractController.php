<?php

namespace App\Http\Controllers\Agent;

use App\Actions\RegisterContract;
use App\Exceptions\ContractRuleViolationException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ContractRequest;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\View\Notice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * 契約の登録と詳細（ExecPlan 011 U4。requirements.md「4.2.2」、project-contract-lifecycle.md「4」）。
 *
 * ルートのロールの制限（オーナーとエージェント）に加えて、どの操作も Policy を通す（登録は ContractRequest）。
 * 案件はルートから取り、本文の project_id は使わない。契約は操作（RegisterContract）だけで作り、外側のトランザクションで包まない。
 * 規則に反すると、操作の例外の文を誤りの表示に出し、入力を残して登録の画面へ戻す。削除は作らない（契約は消さない。「8.2」）
 */
final class ContractController extends Controller
{
    public function create(Project $project): View
    {
        Gate::authorize('create', Contract::class);

        $project->load(['client' => fn ($query) => $query->select(['id', 'name'])]);

        return view('agent.contracts.create', [
            'project' => $project,
            'engineers' => Engineer::query()
                ->with(['user' => fn ($query) => $query->select(['id', 'name', 'email'])])
                ->orderBy('id')
                ->get(['id', 'user_id']),
        ]);
    }

    public function store(ContractRequest $request, Project $project, RegisterContract $register): RedirectResponse
    {
        try {
            $contract = $register->handle(
                $request->engineer(),
                $project,
                $request->partyType(),
                $request->startDate(),
                $request->endDate(),
                $request->terms(),
            );
        } catch (ContractRuleViolationException $exception) {
            return redirect()->route('agent.clients.contracts.create', $project)
                ->withInput()
                ->withErrors([ContractRequest::RULE_ERROR => $exception->getMessage()]);
        }

        return redirect()->route('agent.clients.contracts.show', $contract)->with(Notice::SESSION_KEY, '契約を登録しました。');
    }

    public function show(Contract $contract): View
    {
        Gate::authorize('view', $contract);

        $contract->load([
            'project' => fn ($query) => $query->select(['id', 'client_id', 'title']),
            'project.client' => fn ($query) => $query->select(['id', 'name']),
            'engineer' => fn ($query) => $query->select(['id', 'user_id']),
            'engineer.user' => fn ($query) => $query->select(['id', 'name']),
        ]);

        return view('agent.contracts.show', [
            'contract' => $contract,
            'following' => $contract->followingContract(),
        ]);
    }
}
