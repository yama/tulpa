<?php

namespace App\Http\Controllers\Agent;

use App\Actions\CorrectContract;
use App\Actions\RegisterContract;
use App\Exceptions\ContractRuleViolationException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ContractCorrectionRequest;
use App\Http\Requests\ContractRequest;
use App\Models\Contract;
use App\Models\Project;
use App\View\ContractDisplay;
use App\View\Notice;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * 契約の登録と詳細（ExecPlan 011 U4。requirements.md「4.2.2」、project-contract-lifecycle.md「4」）と、
 * 開始前の修正（登録内容の修正。ExecPlan 011 U6。「4.3」）。
 *
 * ルートのロールの制限（オーナーとエージェント）に加えて、どの操作も Policy を通す（登録は ContractRequest、
 * 修正は ContractCorrectionRequest）。登録の案件はルートから取り、本文の project_id は使わない（修正は案件も直せるので本文から取る）。
 * 契約は操作（RegisterContract・CorrectContract）だけで作り変え、外側のトランザクションで包まない。
 * 規則に反すると、操作の例外の文を誤りの表示に出し、入力を残して元の画面へ戻す。削除は作らない（契約は消さない。「8.2」）。
 * 修正のリンクとフォームは、今日（日本時間の日付）が開始日より前のときだけ出す。受け付けるかは操作が受け付けた時点の今日で決める
 */
final class ContractController extends Controller
{
    public function create(Project $project): View
    {
        Gate::authorize('create', Contract::class);

        $project->load(['client' => fn ($query) => $query->select(['id', 'name'])]);

        return view('agent.contracts.create', [
            'project' => $project,
            'engineers' => ContractDisplay::loadEngineersForOptions(),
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

        return view('agent.contracts.show', [
            'contract' => ContractDisplay::loadForScreen($contract),
            'following' => $contract->followingContract(),
            'correctable' => $contract->canBeCorrectedOn(CarbonImmutable::today()),
        ]);
    }

    public function edit(Contract $contract): View
    {
        Gate::authorize('update', $contract);

        $correctable = $contract->canBeCorrectedOn(CarbonImmutable::today());

        return view('agent.contracts.edit', [
            'contract' => ContractDisplay::loadForScreen($contract),
            'correctable' => $correctable,
            // 直せないときはフォームを出さないので、選択肢を読まない
            'projects' => $correctable ? ContractDisplay::loadProjectsForOptions() : collect(),
            'engineers' => $correctable ? ContractDisplay::loadEngineersForOptions() : collect(),
        ]);
    }

    public function update(ContractCorrectionRequest $request, Contract $contract, CorrectContract $correct): RedirectResponse
    {
        try {
            $corrected = $correct->handle(
                $contract,
                $request->project(),
                $request->engineer(),
                $request->partyType(),
                $request->startDate(),
                $request->endDate(),
                $request->terms(),
            );
        } catch (ContractRuleViolationException $exception) {
            return redirect()->route('agent.clients.contracts.edit', $contract)
                ->withInput()
                ->withErrors([ContractRequest::RULE_ERROR => $exception->getMessage()]);
        }

        return redirect()->route('agent.clients.contracts.show', $corrected)->with(Notice::SESSION_KEY, '登録内容を修正しました。');
    }
}
