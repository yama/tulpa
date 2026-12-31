<?php

namespace App\Http\Controllers\Owner;

use App\Actions\CancelInvitation;
use App\Actions\InvitationRules;
use App\Actions\InviteAgent;
use App\Actions\SendInvitationMail;
use App\Enums\InvitationType;
use App\Http\Controllers\Controller;
use App\Http\Controllers\IssuesInvitations;
use App\Http\Controllers\OperatesListedInvitations;
use App\Http\Requests\InviteAgentRequest;
use App\Models\Invitation;
use App\Services\LinkIssuance;
use App\Services\MailSettings;
use App\View\OldInputScreen;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * エージェントの招待と取り消し（ExecPlan 030 U1・U2。access-control-and-roles.md「6.12」）。オーナーだけが開ける。
 * 招待の種類はここで決まり、送られた値では変わらない。画面と応答の規則は IssuesInvitations と OperatesListedInvitations
 */
final class AgentInvitationController extends Controller
{
    use IssuesInvitations, OperatesListedInvitations;

    /** 送り直しを断ったときの誤りの名前（欄に結び付かない） */
    public const RESENT_ERROR = 'resent';

    /** 一覧から選んだ招待を、再発行も取り消しもできなかったときの誤りの名前。一覧の画面に出す */
    public const ACTION_ERROR = 'invitation';

    /** 招待が残っていても、取り消されていても、登録が済んでいても合う文にする */
    public const RESENT = 'この送信は既に受け付けたか、画面が古くなっているので、招待は作っていません。前に作った登録リンクが要るときは、エージェントの一覧の「招待中」を確かめてください。もう一度招待するなら、入力し直してください。';

    public function create(Request $request, LinkIssuance $links, MailSettings $mail): Response
    {
        Gate::authorize('create', [Invitation::class, InvitationType::Agent]);
        OldInputScreen::keepOnlyFor($request, route('owner.agents.invitations.create'));

        return self::invitationForm($request, $links, $mail, 'owner.agents.invitations.create');
    }

    public function store(InviteAgentRequest $request, InviteAgent $invite, SendInvitationMail $mail): Response|RedirectResponse
    {
        $form = route('owner.agents.invitations.create');

        return self::issueInvitation($request, $mail, $form, fn () => redirect($form)->withErrors([self::RESENT_ERROR => self::RESENT]), $invite->handle(...));
    }

    public function destroy(string $invitation, CancelInvitation $cancel): RedirectResponse
    {
        // 招待が有るかどうかがオーナーのほかに分からないよう、探す前にも判定する
        Gate::authorize('viewAgents', Invitation::class);
        $list = route('owner.agents.index');

        return self::cancelInvitation(
            $cancel,
            $list,
            fn (): Invitation => InvitationRules::ofAgent($invitation),
            fn (string $message) => redirect($list)->withErrors([self::ACTION_ERROR => $message]),
        );
    }
}
