<?php

namespace App\Http\Controllers\Agent;

use App\Actions\ReinviteClientContact;
use App\Actions\SendInvitationMail;
use App\Enums\InvitationType;
use App\Exceptions\ClientContactNotInvitableException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\IssuesInvitations;
use App\Http\Requests\InviteClientContactRequest;
use App\Models\ClientContact;
use App\Models\Invitation;
use App\Services\LinkIssuance;
use App\Services\MailSettings;
use App\View\OldInputScreen;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * 未招待のクライアント担当者の招待（ExecPlan 024 U2。access-control-and-roles.md「6.8」）。氏名とメールアドレスは、担当者の行の値から直して送れる。
 *
 * - どの担当者かは URL で決め、送られた値からは決めない
 * - 登録リンクの出し方と、出せない設定のときの理由と、送信を1回だけ受け付けることは IssuesInvitations。
 *   招待できない担当者と、送り直しは、今の状態の出るクライアントの詳細へ戻して伝える
 */
final class ClientContactReinvitationController extends Controller
{
    use IssuesInvitations;

    public function create(Request $request, ClientContact $clientContact, LinkIssuance $links, MailSettings $mail): Response|RedirectResponse
    {
        Gate::authorize('update', $clientContact);
        Gate::authorize('create', [Invitation::class, InvitationType::ClientContact]);

        try {
            ReinviteClientContact::assertInvitable($clientContact);
        } catch (ClientContactNotInvitableException) {
            // 理由は、移った先の詳細に今の状態として出る
            return redirect()->route('agent.clients.show', $clientContact->client_id);
        }

        OldInputScreen::keepOnlyFor($request, route('agent.clients.contacts.reinvitations.create', $clientContact));

        return self::invitationForm($request, $links, $mail, 'agent.clients.contacts.reinvite', ['contact' => $clientContact]);
    }

    public function store(InviteClientContactRequest $request, ClientContact $clientContact, ReinviteClientContact $reinvite, SendInvitationMail $mail): Response|RedirectResponse
    {
        try {
            // 送り直しかより先に見る。招待中・登録済みなら、そのことを伝えるほうが次にすることが分かる
            ReinviteClientContact::assertInvitable($clientContact);

            return self::issueInvitation(
                $request,
                $mail,
                route('agent.clients.contacts.reinvitations.create', $clientContact),
                fn () => self::backToClient($clientContact, ClientContactInvitationController::RESENT),
                fn (string $name, string $email) => $reinvite->handle($clientContact, $name, $email),
            );
        } catch (ClientContactNotInvitableException $exception) {
            return self::backToClient($clientContact, $exception->getMessage());
        }
    }

    private static function backToClient(ClientContact $contact, string $message): RedirectResponse
    {
        return redirect()->route('agent.clients.show', $contact->client_id)->withErrors([ClientContactInvitationController::ACTION_ERROR => $message]);
    }
}
