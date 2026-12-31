<?php

namespace App\Http\Controllers\Agent;

use App\Actions\InvitationRules;
use App\Actions\ReissueInvitation;
use App\Actions\SendInvitationMail;
use App\Http\Controllers\Controller;
use App\Http\Controllers\OperatesListedInvitations;
use App\Http\Requests\ReissueInvitationRequest;
use App\Models\ClientContact;
use App\Models\Invitation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * クライアント担当者の登録リンクの再発行（ExecPlan 024 U2。access-control-and-roles.md「6.8」）。InvitationReissueController と同じ形で、
 * 失敗したときはクライアントの詳細へ戻す。招待がもう無いときも戻り先が決まるよう、URL に担当者も入れる
 */
final class ClientContactReissueController extends Controller
{
    use OperatesListedInvitations;

    /**
     * 応答の画面の URL を開き直したとき。送信ではないので何も変えず、クライアントの詳細へ送る
     */
    public function show(ClientContact $clientContact): RedirectResponse
    {
        Gate::authorize('view', $clientContact);

        return redirect()->route('agent.clients.show', $clientContact->client_id);
    }

    public function store(ReissueInvitationRequest $request, ClientContact $clientContact, string $invitation, ReissueInvitation $reissue, SendInvitationMail $mail): Response|RedirectResponse
    {
        Gate::authorize('view', $clientContact);
        $client = route('agent.clients.show', $clientContact->client_id);

        return self::reissueInvitation(
            $request,
            $reissue,
            $mail,
            $client,
            fn (): Invitation => InvitationRules::ofContact($invitation, $clientContact),
            fn (string $message) => redirect($client)->withErrors([
                // 無効にすると招待も消える。招待がもう無いことより、無効であることを伝えるほうが、次にすることが分かる
                ClientContactInvitationController::ACTION_ERROR => $clientContact->is_active ? $message : ReissueInvitation::CONTACT_DEACTIVATED,
            ]),
        );
    }
}
