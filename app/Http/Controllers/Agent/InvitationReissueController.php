<?php

namespace App\Http\Controllers\Agent;

use App\Actions\InvitationRules;
use App\Actions\ReissueInvitation;
use App\Exceptions\InvitationGoneException;
use App\Exceptions\InvitationRefusedException;
use App\Exceptions\LinkNotIssuableException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ReissueInvitationRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * エンジニアの登録リンクの再発行（ExecPlan 023 U2。access-control-and-roles.md「6.7」）。新しいリンクは、発行と同じ画面に、応答としてそのまま出す。
 * クライアント担当者の招待は ClientContactReissueController
 */
final class InvitationReissueController extends Controller
{
    /**
     * 応答の画面の URL を開き直したとき。送信ではないので何も変えず、一覧へ送る
     */
    public function show(): RedirectResponse
    {
        return redirect()->route('agent.engineers.index');
    }

    public function store(ReissueInvitationRequest $request, string $invitation, ReissueInvitation $reissue): Response|RedirectResponse
    {
        try {
            $found = InvitationRules::ofEngineer($invitation);
            Gate::authorize('update', $found);
            $issued = $reissue->handle($found, $request->version());
        } catch (LinkNotIssuableException) {
            // 理由は、移った先の一覧の「招待中」に出る
            return redirect()->route('agent.engineers.index');
        } catch (InvitationGoneException|InvitationRefusedException $exception) {
            return redirect()->route('agent.engineers.index')->withErrors([EngineerInvitationController::ACTION_ERROR => $exception->getMessage()]);
        }

        return response()->view('agent.invitations.issued', ['issued' => $issued], headers: ['Cache-Control' => 'no-store']);
    }
}
