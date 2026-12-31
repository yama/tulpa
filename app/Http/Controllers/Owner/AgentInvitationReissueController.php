<?php

namespace App\Http\Controllers\Owner;

use App\Actions\InvitationRules;
use App\Actions\ReissueInvitation;
use App\Actions\SendInvitationMail;
use App\Http\Controllers\Controller;
use App\Http\Controllers\OperatesListedInvitations;
use App\Http\Requests\ReissueInvitationRequest;
use App\Models\Invitation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * エージェントの登録リンクの再発行（ExecPlan 030 U2。access-control-and-roles.md「6.12」）。権限の判定と応答は OperatesListedInvitations。
 * 招待が有るかどうかがオーナーのほかに分からないよう、探す前にも判定する
 */
final class AgentInvitationReissueController extends Controller
{
    use OperatesListedInvitations;

    /**
     * 応答の画面の URL を開き直したとき。送信ではないので何も変えず、一覧へ送る
     */
    public function show(): RedirectResponse
    {
        Gate::authorize('viewAgents', Invitation::class);

        return redirect()->route('owner.agents.index');
    }

    public function store(ReissueInvitationRequest $request, string $invitation, ReissueInvitation $reissue, SendInvitationMail $mail): Response|RedirectResponse
    {
        Gate::authorize('viewAgents', Invitation::class);
        $list = route('owner.agents.index');

        return self::reissueInvitation(
            $request,
            $reissue,
            $mail,
            $list,
            fn (): Invitation => InvitationRules::ofAgent($invitation),
            fn (string $message) => redirect($list)->withErrors([AgentInvitationController::ACTION_ERROR => $message]),
        );
    }
}
