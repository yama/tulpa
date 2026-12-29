<?php

namespace App\Http\Controllers\Agent;

use App\Actions\InvitationRules;
use App\Actions\ReissueInvitation;
use App\Exceptions\InvitationGoneException;
use App\Exceptions\InvitationRefusedException;
use App\Exceptions\LinkNotIssuableException;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * 登録リンクの再発行（ExecPlan 023 U2。access-control-and-roles.md「6.7」）。新しいリンクは、発行と同じ画面に、応答としてそのまま出す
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

    public function store(Request $request, string $invitation, ReissueInvitation $reissue): Response|RedirectResponse
    {
        // 版の無い・数でない送信は、どの版とも合わない値（0）にして、版の違いと同じに断る
        $version = filter_var($request->input('version'), FILTER_VALIDATE_INT);

        try {
            $found = InvitationRules::byUuid($invitation);
            Gate::authorize('update', $found);
            $issued = $reissue->handle($found, $version === false ? 0 : $version);
        } catch (LinkNotIssuableException) {
            // 理由は、移った先の一覧の「招待中」に出る
            return redirect()->route('agent.engineers.index');
        } catch (InvitationGoneException|InvitationRefusedException $exception) {
            return redirect()->route('agent.engineers.index')->withErrors([EngineerInvitationController::ACTION_ERROR => $exception->getMessage()]);
        }

        return response()->view('agent.engineers.invitations.issued', ['issued' => $issued], headers: ['Cache-Control' => 'no-store']);
    }
}
