<?php

namespace App\Http\Controllers\Agent;

use App\Actions\CancelInvitation;
use App\Actions\InvitationRules;
use App\Actions\InviteClientContact;
use App\Exceptions\InvitationGoneException;
use App\Exceptions\InvitationRefusedException;
use App\Exceptions\LinkNotIssuableException;
use App\Http\Controllers\Controller;
use App\Http\Requests\InviteClientContactRequest;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Invitation;
use App\Services\LinkIssuance;
use App\View\Notice;
use App\View\OldInputScreen;
use App\View\OneTimeForm;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * クライアント担当者の招待と取り消し（ExecPlan 024 U1・U2。access-control-and-roles.md「6.8」）。
 *
 * 登録リンクを応答の画面にそのまま出すことと、出せない設定では理由を出すことと、送信を画面ごとに1回だけ受け付けることは、
 * EngineerInvitationController と同じ。既にいる担当者の招待は ClientContactReinvitationController
 */
final class ClientContactInvitationController extends Controller
{
    /** 送り直しを断ったときの誤りの名前（欄に結び付かない） */
    public const RESENT_ERROR = 'resent';

    /** 詳細から選んだ担当者を、招待も再発行も取り消しもできなかったときの誤りの名前。クライアントの詳細に出す */
    public const ACTION_ERROR = 'contact_invitation';

    /** 招待が残っていても、取り消されていても、登録が済んでいても合う文にする */
    public const RESENT = 'この送信は既に受け付けたか、画面が古くなっているので、招待は作っていません。前に招待した人は、クライアントの詳細の「クライアント担当者」で確かめてください。もう一度招待するなら、入力し直してください。';

    public function create(Request $request, Client $client, LinkIssuance $links): Response
    {
        Gate::authorize('view', $client);
        Gate::authorize('create', ClientContact::class);
        Gate::authorize('create', Invitation::class);
        OldInputScreen::keepOnlyFor($request, route('agent.clients.contacts.invitations.create', $client));

        // 「戻る」で、使い終えた印の入った画面が出ないよう、残させない
        return response()->view('agent.clients.contacts.invite', [
            'client' => $client,
            'linkRefusal' => $links->refusal(),
            'formKey' => OneTimeForm::open($request->session()),
        ], headers: ['Cache-Control' => 'no-store']);
    }

    public function store(InviteClientContactRequest $request, Client $client, InviteClientContact $invite): Response|RedirectResponse
    {
        Gate::authorize('view', $client);
        $formKey = $request->input(OneTimeForm::FIELD);
        $form = route('agent.clients.contacts.invitations.create', $client);

        if (! OneTimeForm::isOpen($request->session(), $formKey)) {
            return redirect($form)->withErrors([self::RESENT_ERROR => self::RESENT]);
        }

        try {
            $issued = $invite->handle($client, $request->string('name')->value(), $request->string('email')->value());
        } catch (LinkNotIssuableException) {
            // 理由は、移った先の画面に出る
            return redirect($form);
        } catch (InvitationRefusedException $exception) {
            throw ValidationException::withMessages(['email' => $exception->getMessage()])->redirectTo($form);
        }

        OneTimeForm::close($request->session(), $formKey);

        return response()->view('agent.invitations.issued', ['issued' => $issued], headers: ['Cache-Control' => 'no-store']);
    }

    public function destroy(ClientContact $clientContact, string $invitation, CancelInvitation $cancel): RedirectResponse
    {
        Gate::authorize('view', $clientContact);
        $client = redirect()->route('agent.clients.show', $clientContact->client_id);

        try {
            $found = InvitationRules::ofContact($invitation, $clientContact);
            Gate::authorize('delete', $found);
            $cancel->handle($found);
        } catch (InvitationGoneException $exception) {
            return $client->withErrors([self::ACTION_ERROR => $exception->getMessage()]);
        }

        return $client->with(Notice::SESSION_KEY, '招待を取り消しました。渡した登録リンクは、もう使えません。');
    }
}
