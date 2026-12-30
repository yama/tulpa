<?php

namespace App\Http\Controllers\Agent;

use App\Actions\InvitationRules;
use App\Actions\ReissueInvitation;
use App\Exceptions\InvitationGoneException;
use App\Exceptions\InvitationRefusedException;
use App\Exceptions\LinkNotIssuableException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ReissueInvitationRequest;
use App\Models\ClientContact;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * クライアント担当者の登録リンクの再発行（ExecPlan 024 U2。access-control-and-roles.md「6.8」）。InvitationReissueController と同じ形で、
 * 失敗したときはクライアントの詳細へ戻す。招待がもう無いときも戻り先が決まるよう、URL に担当者も入れる
 */
final class ClientContactReissueController extends Controller
{
    /**
     * 応答の画面の URL を開き直したとき。送信ではないので何も変えず、クライアントの詳細へ送る
     */
    public function show(ClientContact $clientContact): RedirectResponse
    {
        Gate::authorize('view', $clientContact);

        return redirect()->route('agent.clients.show', $clientContact->client_id);
    }

    public function store(ReissueInvitationRequest $request, ClientContact $clientContact, string $invitation, ReissueInvitation $reissue): Response|RedirectResponse
    {
        Gate::authorize('view', $clientContact);
        $client = redirect()->route('agent.clients.show', $clientContact->client_id);

        try {
            $found = InvitationRules::ofContact($invitation, $clientContact);
            Gate::authorize('update', $found);
            $issued = $reissue->handle($found, $request->version());
        } catch (LinkNotIssuableException) {
            // 理由は、移った先の担当者の欄に出る
            return $client;
        } catch (InvitationGoneException|InvitationRefusedException $exception) {
            // 無効にすると招待も消える。招待がもう無いことより、無効であることを伝えるほうが、次にすることが分かる
            $message = $clientContact->is_active ? $exception->getMessage() : ReissueInvitation::CONTACT_DEACTIVATED;

            return $client->withErrors([ClientContactInvitationController::ACTION_ERROR => $message]);
        }

        return response()->view('agent.invitations.issued', ['issued' => $issued], headers: ['Cache-Control' => 'no-store']);
    }
}
