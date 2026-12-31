<?php

namespace App\Http\Controllers\Agent;

use App\Actions\InvitationRules;
use App\Actions\ReissueInvitation;
use App\Actions\SendInvitationMail;
use App\Http\Controllers\Controller;
use App\Http\Controllers\OperatesListedInvitations;
use App\Http\Requests\ReissueInvitationRequest;
use App\Models\Invitation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * エンジニアの登録リンクの再発行（ExecPlan 023 U2。access-control-and-roles.md「6.7」）。権限の判定と応答は OperatesListedInvitations。
 * クライアント担当者の招待は ClientContactReissueController、エージェントの招待は Owner\AgentInvitationReissueController
 */
final class InvitationReissueController extends Controller
{
    use OperatesListedInvitations;

    /**
     * 応答の画面の URL を開き直したとき。送信ではないので何も変えず、一覧へ送る
     */
    public function show(): RedirectResponse
    {
        return redirect()->route('agent.engineers.index');
    }

    public function store(ReissueInvitationRequest $request, string $invitation, ReissueInvitation $reissue, SendInvitationMail $mail): Response|RedirectResponse
    {
        $list = route('agent.engineers.index');

        return self::reissueInvitation(
            $request,
            $reissue,
            $mail,
            $list,
            fn (): Invitation => InvitationRules::ofEngineer($invitation),
            fn (string $message) => redirect($list)->withErrors([EngineerInvitationController::ACTION_ERROR => $message]),
        );
    }
}
