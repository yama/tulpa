<?php

namespace App\Http\Controllers\Agent;

use App\Actions\ReinviteClientContact;
use App\Exceptions\ClientContactNotInvitableException;
use App\Exceptions\InvitationRefusedException;
use App\Exceptions\LinkNotIssuableException;
use App\Http\Controllers\Controller;
use App\Http\Requests\InviteClientContactRequest;
use App\Models\ClientContact;
use App\Models\Invitation;
use App\Services\LinkIssuance;
use App\View\OldInputScreen;
use App\View\OneTimeForm;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * 未招待のクライアント担当者の招待（ExecPlan 024 U2。access-control-and-roles.md「6.8」）。氏名とメールアドレスは、担当者の行の値から直して送れる。
 *
 * - どの担当者かは URL で決め、送られた値からは決めない
 * - 登録リンクの出し方と、出せない設定のときの理由と、送信を1回だけ受け付けることは ClientContactInvitationController と同じ。
 *   招待できない担当者と、送り直しは、今の状態の出るクライアントの詳細へ戻して伝える
 */
final class ClientContactReinvitationController extends Controller
{
    public function create(Request $request, ClientContact $clientContact, LinkIssuance $links): Response|RedirectResponse
    {
        Gate::authorize('update', $clientContact);
        Gate::authorize('create', Invitation::class);

        try {
            ReinviteClientContact::assertInvitable($clientContact);
        } catch (ClientContactNotInvitableException) {
            // 理由は、移った先の詳細に今の状態として出る
            return redirect()->route('agent.clients.show', $clientContact->client_id);
        }

        OldInputScreen::keepOnlyFor($request, route('agent.clients.contacts.reinvitations.create', $clientContact));

        return response()->view('agent.clients.contacts.reinvite', [
            'contact' => $clientContact,
            'linkRefusal' => $links->refusal(),
            'formKey' => OneTimeForm::open($request->session()),
        ], headers: ['Cache-Control' => 'no-store']);
    }

    public function store(InviteClientContactRequest $request, ClientContact $clientContact, ReinviteClientContact $reinvite): Response|RedirectResponse
    {
        $formKey = $request->input(OneTimeForm::FIELD);
        $form = route('agent.clients.contacts.reinvitations.create', $clientContact);

        try {
            // 送り直しかより先に見る。招待中・登録済みなら、そのことを伝えるほうが次にすることが分かる
            ReinviteClientContact::assertInvitable($clientContact);
            if (! OneTimeForm::isOpen($request->session(), $formKey)) {
                return self::backToClient($clientContact, ClientContactInvitationController::RESENT);
            }
            $issued = $reinvite->handle($clientContact, $request->string('name')->value(), $request->string('email')->value());
        } catch (LinkNotIssuableException) {
            // 理由は、移った先の画面に出る
            return redirect($form);
        } catch (ClientContactNotInvitableException $exception) {
            return self::backToClient($clientContact, $exception->getMessage());
        } catch (InvitationRefusedException $exception) {
            throw ValidationException::withMessages(['email' => $exception->getMessage()])->redirectTo($form);
        }

        OneTimeForm::close($request->session(), $formKey);

        return response()->view('agent.invitations.issued', ['issued' => $issued], headers: ['Cache-Control' => 'no-store']);
    }

    private static function backToClient(ClientContact $contact, string $message): RedirectResponse
    {
        return redirect()->route('agent.clients.show', $contact->client_id)->withErrors([ClientContactInvitationController::ACTION_ERROR => $message]);
    }
}
