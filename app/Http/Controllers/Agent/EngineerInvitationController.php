<?php

namespace App\Http\Controllers\Agent;

use App\Actions\CancelInvitation;
use App\Actions\InvitationRules;
use App\Actions\InviteEngineer;
use App\Actions\SendInvitationMail;
use App\Enums\InvitationType;
use App\Exceptions\EngineerLeadExistsException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\IssuesInvitations;
use App\Http\Controllers\OperatesListedInvitations;
use App\Http\Requests\InviteEngineerRequest;
use App\Models\EngineerLead;
use App\Models\Invitation;
use App\Services\LinkIssuance;
use App\Services\MailSettings;
use App\View\OldInputScreen;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * エンジニアの招待と取り消し（ExecPlan 023 U1・U2。access-control-and-roles.md「6.7」）。招待中の一覧は、エンジニアの一覧の画面に並べる。
 *
 * - 登録リンクの出し方と、送信を1回だけ受け付けることは IssuesInvitations、取り消しの応答は OperatesListedInvitations
 * - 見込みエンジニアからの招待は EngineerLeadInvitationController
 */
final class EngineerInvitationController extends Controller
{
    use IssuesInvitations, OperatesListedInvitations;

    /** 送り直しを断ったときの誤りの名前（欄に結び付かない） */
    public const RESENT_ERROR = 'resent';

    /** 一覧から選んだ招待を、再発行も取り消しもできなかったときの誤りの名前。一覧の画面に出す */
    public const ACTION_ERROR = 'invitation';

    /** 同じメールアドレスの見込みがいて断ったときの誤りの名前と、その見込みの id を次の画面へ渡すキー */
    public const LEAD_ERROR = 'lead';

    private const LEAD_IDS = 'invitation_lead_ids';

    /** 招待が残っていても、取り消されていても、登録が済んでいても合う文にする */
    public const RESENT = 'この送信は既に受け付けたか、画面が古くなっているので、招待は作っていません。前に作った登録リンクが要るときは、エンジニアの一覧の「招待中」を確かめてください。もう一度招待するなら、入力し直してください。';

    public function create(Request $request, LinkIssuance $links, MailSettings $mail): Response
    {
        Gate::authorize('create', [Invitation::class, InvitationType::Engineer]);
        OldInputScreen::keepOnlyFor($request, route('agent.engineers.invitations.create'));

        return self::invitationForm($request, $links, $mail, 'agent.engineers.invitations.create', [
            // 直前の送信を、同じメールアドレスの見込みがいて断ったときの、その見込み
            'leads' => EngineerLead::query()->whereKey($request->session()->get(self::LEAD_IDS, []))->orderBy('id')->get(['id', 'name', 'created_at']),
        ]);
    }

    public function store(InviteEngineerRequest $request, InviteEngineer $invite, SendInvitationMail $mail): Response|RedirectResponse
    {
        $form = route('agent.engineers.invitations.create');

        try {
            return self::issueInvitation($request, $mail, $form, fn () => redirect($form)->withErrors([self::RESENT_ERROR => self::RESENT]), $invite->handle(...));
        } catch (EngineerLeadExistsException $exception) {
            return redirect($form)->withInput($request->safe(['name', 'email']))
                ->withErrors([self::LEAD_ERROR => $exception->getMessage()])->with(self::LEAD_IDS, $exception->leadIds);
        }
    }

    public function destroy(string $invitation, CancelInvitation $cancel): RedirectResponse
    {
        $list = route('agent.engineers.index');

        return self::cancelInvitation(
            $cancel,
            $list,
            fn (): Invitation => InvitationRules::ofEngineer($invitation),
            fn (string $message) => redirect($list)->withErrors([self::ACTION_ERROR => $message]),
        );
    }
}
