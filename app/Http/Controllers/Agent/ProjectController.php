<?php

namespace App\Http\Controllers\Agent;

use App\Actions\OpenedRow;
use App\Actions\UpdateOpenedRow;
use App\Exceptions\ChangedSinceOpenedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ProjectRequest;
use App\Models\Client;
use App\Models\Project;
use App\View\Notice;
use App\View\OldInputScreen;
use App\View\OpenedRowField;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * 案件の登録・詳細・編集（ExecPlan 011 U3。requirements.md「3.3」「4.5.2」）。
 *
 * ルートのロールの制限（オーナーとエージェント）に加えて、どの操作も Policy を通す（登録と編集は ProjectRequest）。
 * 持ち主のクライアントはルートから取り、本文の client_id は使わない。編集でクライアントは変えない。削除は作らない（ExecPlan 011 の Scope Boundary）
 */
final class ProjectController extends Controller
{
    public function create(Request $request, Client $client): View
    {
        Gate::authorize('create', Project::class);
        OldInputScreen::keepOnlyFor($request, route('agent.clients.projects.create', $client));

        return view('agent.projects.create', ['client' => $client]);
    }

    public function store(ProjectRequest $request, Client $client): RedirectResponse
    {
        $project = $client->projects()->create($request->validated());

        return redirect()->route('agent.clients.projects.show', $project)->with(Notice::SESSION_KEY, '案件を登録しました。');
    }

    public function show(Project $project): View
    {
        Gate::authorize('view', $project);

        // 契約の一覧は ExecPlan 011 U4。出す列だけを取り出す
        $project->load([
            'client' => fn ($query) => $query->select(['id', 'name']),
            'contracts' => fn ($query) => $query
                ->select(['id', 'project_id', 'engineer_id', 'contract_party_type', 'start_date', 'end_date'])
                ->orderBy('start_date')
                ->orderBy('id'),
            'contracts.engineer' => fn ($query) => $query->select(['id', 'user_id']),
            'contracts.engineer.user' => fn ($query) => $query->select(['id', 'name']),
        ]);

        return view('agent.projects.show', ['project' => $project]);
    }

    public function edit(Request $request, Project $project): View
    {
        Gate::authorize('update', $project);
        OldInputScreen::keepOnlyFor($request, route('agent.clients.projects.edit', $project));

        $project->load(['client' => fn ($query) => $query->select(['id', 'name'])]);

        return view('agent.projects.edit', [
            'project' => $project,
            'openedKey' => OpenedRowField::toSend($request, OpenedRow::key($project)),
        ]);
    }

    public function update(ProjectRequest $request, Project $project, UpdateOpenedRow $update): RedirectResponse
    {
        try {
            $update->handle($project, OpenedRowField::sent($request), $request->validated());
        } catch (ChangedSinceOpenedException $exception) {
            return OpenedRowField::sendBack($request, route('agent.clients.projects.edit', $project), $exception);
        }

        return redirect()->route('agent.clients.projects.show', $project)->with(Notice::SESSION_KEY, '変更を保存しました。');
    }
}
