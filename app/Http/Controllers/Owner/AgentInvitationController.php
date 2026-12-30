<?php

namespace App\Http\Controllers\Owner;

use App\Actions\InviteAgent;
use App\Enums\InvitationType;
use App\Http\Controllers\Controller;
use App\Http\Controllers\IssuesInvitations;
use App\Http\Requests\InviteAgentRequest;
use App\Models\Invitation;
use App\Services\LinkIssuance;
use App\View\OldInputScreen;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * エージェントの招待（ExecPlan 030 U1。access-control-and-roles.md「6.12」）。オーナーだけが開ける。
 * 招待の種類はここで決まり、送られた値では変わらない。画面と応答の規則は IssuesInvitations
 */
final class AgentInvitationController extends Controller
{
    use IssuesInvitations;

    /** 送り直しを断ったときの誤りの名前（欄に結び付かない） */
    public const RESENT_ERROR = 'resent';

    /** 招待が残っていても、登録が済んでいても合う文にする */
    public const RESENT = 'この送信は既に受け付けたか、画面が古くなっているので、招待は作っていません。もう一度招待するなら、入力し直してください。';

    public function create(Request $request, LinkIssuance $links): Response
    {
        Gate::authorize('create', [Invitation::class, InvitationType::Agent]);
        OldInputScreen::keepOnlyFor($request, route('owner.agents.invitations.create'));

        return self::invitationForm($request, $links, 'owner.agents.invitations.create');
    }

    public function store(InviteAgentRequest $request, InviteAgent $invite): Response|RedirectResponse
    {
        $form = route('owner.agents.invitations.create');

        return self::issueInvitation($request, $form, fn () => redirect($form)->withErrors([self::RESENT_ERROR => self::RESENT]), $invite->handle(...));
    }
}
