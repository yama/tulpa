<?php

namespace App\Http\Controllers;

use App\Actions\CancelInvitation;
use App\Actions\ReissueInvitation;
use App\Actions\SendInvitationMail;
use App\Exceptions\InvitationGoneException;
use App\Exceptions\InvitationRefusedException;
use App\Exceptions\LinkNotIssuableException;
use App\Http\Requests\ReissueInvitationRequest;
use App\Models\Invitation;
use App\View\Notice;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * 招待中の人の再発行と取り消しの、権限の判定と応答（ExecPlan 023 U2、024 U2、030 U2。access-control-and-roles.md「6.7」「6.8」「6.12」）。どの種類の招待も同じ。
 *
 * - 新しいリンクは、発行と同じ画面に、応答としてそのまま出す。再発行が確定した後に、本人へメールでも送り、結果を同じ画面に出す（SendInvitationMail。同「6.17」）
 * - 探し方（$find）は種類ごとに違う。ほかの種類の招待を 404 にするのは、探す側（InvitationRules）
 */
trait OperatesListedInvitations
{
    /**
     * @param  string  $list  招待中の人が載る画面の URL
     * @param  Closure(): Invitation  $find
     * @param  Closure(string): RedirectResponse  $refused  できなかった理由を受け取り、載る画面へ戻す（誤りをセッションに入れるので、要るときだけ作る）
     *
     * @param-immediately-invoked-callable $find
     */
    private static function reissueInvitation(ReissueInvitationRequest $request, ReissueInvitation $reissue, SendInvitationMail $mail, string $list, Closure $find, Closure $refused): Response|RedirectResponse
    {
        try {
            $found = $find();
            Gate::authorize('update', $found);
            $issued = $reissue->handle($found, $request->version());
        } catch (LinkNotIssuableException) {
            // 理由は、移った先の「招待中」に出る
            return redirect($list);
        } catch (InvitationGoneException|InvitationRefusedException $exception) {
            return $refused($exception->getMessage());
        }

        return response()->view('agent.invitations.issued', ['issued' => $issued, 'mail' => $mail->handle($issued)], headers: ['Cache-Control' => 'no-store']);
    }

    /**
     * @param  string  $list  招待中の人が載る画面の URL
     * @param  Closure(): Invitation  $find
     * @param  Closure(string): RedirectResponse  $refused  reissueInvitation() と同じ
     *
     * @param-immediately-invoked-callable $find
     */
    private static function cancelInvitation(CancelInvitation $cancel, string $list, Closure $find, Closure $refused): RedirectResponse
    {
        try {
            $found = $find();
            Gate::authorize('delete', $found);
            $cancel->handle($found);
        } catch (InvitationGoneException $exception) {
            return $refused($exception->getMessage());
        }

        return redirect($list)->with(Notice::SESSION_KEY, '招待を取り消しました。渡した登録リンクは、もう使えません。');
    }
}
