<?php

namespace App\Http\Controllers\Agent;

use App\Actions\OpenedRow;
use App\Actions\UpdateOpenedRow;
use App\Exceptions\ChangedSinceOpenedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ClientRequest;
use App\Models\Client;
use App\Models\Invitation;
use App\Services\LinkIssuance;
use App\Services\MailSettings;
use App\View\Notice;
use App\View\OldInputScreen;
use App\View\OpenedRowField;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * クライアントの一覧・登録・詳細・編集（ExecPlan 011 U2。requirements.md「3.3」「5.3.2」）。
 *
 * ルートのロールの制限（オーナーとエージェント）に加えて、どの操作も Policy を通す（登録と編集は ClientRequest）。
 * 削除は作らない（ExecPlan 011 の Scope Boundary）
 */
final class ClientController extends Controller
{
    public function index(): View
    {
        Gate::authorize('viewAny', Client::class);

        return view('agent.clients.index', [
            'clients' => Client::query()->orderBy('id')->get(['id', 'name', 'address']),
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Client::class);
        OldInputScreen::keepOnlyFor($request, route('agent.clients.create'));

        return view('agent.clients.create');
    }

    public function store(ClientRequest $request): RedirectResponse
    {
        $client = Client::create($request->validated());

        return redirect()->route('agent.clients.show', $client)->with(Notice::SESSION_KEY, 'クライアントを登録しました。');
    }

    public function show(Client $client, LinkIssuance $links, MailSettings $mail): View
    {
        Gate::authorize('view', $client);
        Gate::authorize('viewAny', Invitation::class);

        // 担当者は招待と一緒に作り、状態と、招待の操作を出す（ClientContactInvitationController）。案件は ExecPlan 011 U3、契約（契約履歴。project-contract-lifecycle.md「7」）は U4。
        // 出す列だけを取り出す
        $client->load([
            'contacts' => fn ($query) => $query->select(['id', 'client_id', 'user_id', 'name', 'email', 'is_active'])->orderBy('id'),
            'contacts.invitation' => fn ($query) => $query->select([...Invitation::LISTED_COLUMNS, 'client_contact_id']),
            'projects' => fn ($query) => $query->select(['id', 'client_id', 'title', 'status'])->orderBy('id'),
            'contracts' => fn ($query) => $query
                ->select(['contracts.id', 'contracts.project_id', 'contracts.engineer_id', 'contracts.contract_party_type', 'contracts.start_date', 'contracts.end_date'])
                ->orderBy('contracts.start_date')
                ->orderBy('contracts.id'),
            'contracts.project' => fn ($query) => $query->select(['id', 'title']),
            'contracts.engineer' => fn ($query) => $query->select(['id', 'user_id']),
            'contracts.engineer.user' => fn ($query) => $query->select(['id', 'name']),
        ]);

        return view('agent.clients.show', [
            'client' => $client,
            // 登録リンクを出せない理由。取り消しは、これによらずできる
            'linkRefusal' => $links->refusal(),
            // 再発行してもメールが送られない理由
            'mailRefusals' => $mail->refusals(),
        ]);
    }

    public function edit(Request $request, Client $client): View
    {
        Gate::authorize('update', $client);
        OldInputScreen::keepOnlyFor($request, route('agent.clients.edit', $client));

        return view('agent.clients.edit', [
            'client' => $client,
            'openedKey' => OpenedRowField::toSend($request, OpenedRow::key($client)),
        ]);
    }

    public function update(ClientRequest $request, Client $client, UpdateOpenedRow $update): RedirectResponse
    {
        try {
            $update->handle($client, OpenedRowField::sent($request), $request->validated());
        } catch (ChangedSinceOpenedException $exception) {
            return OpenedRowField::sendBack($request, route('agent.clients.edit', $client), $exception);
        }

        return redirect()->route('agent.clients.show', $client)->with(Notice::SESSION_KEY, '変更を保存しました。');
    }
}
