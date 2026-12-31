<?php

namespace App\Http\Controllers\Agent;

use App\Actions\CancelInvitation;
use App\Actions\InvitationRules;
use App\Actions\InviteClientContact;
use App\Actions\SendInvitationMail;
use App\Enums\InvitationType;
use App\Http\Controllers\Controller;
use App\Http\Controllers\IssuesInvitations;
use App\Http\Controllers\OperatesListedInvitations;
use App\Http\Requests\InviteClientContactRequest;
use App\Models\Client;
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
 * クライアント担当者の招待と取り消し（ExecPlan 024 U1・U2。access-control-and-roles.md「6.8」）。
 *
 * 登録リンクの出し方と、送信を1回だけ受け付けることは IssuesInvitations、取り消しの応答は OperatesListedInvitations。既にいる担当者の招待は ClientContactReinvitationController
 */
final class ClientContactInvitationController extends Controller
{
    use IssuesInvitations, OperatesListedInvitations;

    /** 送り直しを断ったときの誤りの名前（欄に結び付かない） */
    public const RESENT_ERROR = 'resent';

    /** 詳細から選んだ担当者を、招待も再発行も取り消しもできなかったときの誤りの名前。クライアントの詳細に出す */
    public const ACTION_ERROR = 'contact_invitation';

    /** 招待が残っていても、取り消されていても、登録が済んでいても合う文にする */
    public const RESENT = 'この送信は既に受け付けたか、画面が古くなっているので、招待は作っていません。前に招待した人は、クライアントの詳細の「クライアント担当者」で確かめてください。もう一度招待するなら、入力し直してください。';

    public function create(Request $request, Client $client, LinkIssuance $links, MailSettings $mail): Response
    {
        Gate::authorize('view', $client);
        Gate::authorize('create', ClientContact::class);
        Gate::authorize('create', [Invitation::class, InvitationType::ClientContact]);
        OldInputScreen::keepOnlyFor($request, route('agent.clients.contacts.invitations.create', $client));

        return self::invitationForm($request, $links, $mail, 'agent.clients.contacts.invite', ['client' => $client]);
    }

    public function store(InviteClientContactRequest $request, Client $client, InviteClientContact $invite, SendInvitationMail $mail): Response|RedirectResponse
    {
        Gate::authorize('view', $client);
        $form = route('agent.clients.contacts.invitations.create', $client);

        return self::issueInvitation(
            $request,
            $mail,
            $form,
            fn () => redirect($form)->withErrors([self::RESENT_ERROR => self::RESENT]),
            fn (string $name, string $email) => $invite->handle($client, $name, $email),
        );
    }

    public function destroy(ClientContact $clientContact, string $invitation, CancelInvitation $cancel): RedirectResponse
    {
        Gate::authorize('view', $clientContact);
        $client = route('agent.clients.show', $clientContact->client_id);

        return self::cancelInvitation(
            $cancel,
            $client,
            fn (): Invitation => InvitationRules::ofContact($invitation, $clientContact),
            fn (string $message) => redirect($client)->withErrors([self::ACTION_ERROR => $message]),
        );
    }
}
