<?php

namespace App\Http\Controllers\Agent;

use App\Actions\ResendRegistrationAcknowledgement;
use App\Enums\EngineerLeadMailResult;
use App\Exceptions\AcknowledgementNotResentException;
use App\Http\Controllers\Controller;
use App\Models\EngineerLead;
use App\Models\User;
use App\View\EngineerLeadDisplay;
use App\View\Notice;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * 見込みエンジニアの詳細から、受付完了メールを送り直す（ExecPlan 033 U3。access-control-and-roles.md「6.15」）。
 * その場で送り、結果を詳細に出す。受け取るのは、画面を開いたときの記録の id だけ。宛先と文は受け取らない
 */
final class EngineerLeadAcknowledgementController extends Controller
{
    /** 詳細に出す誤りの名前（欄に結び付かない） */
    public const ERROR = 'acknowledgement';

    /** 画面を開いたときの、いちばん新しい受付完了メールの記録の id */
    public const SEEN_FIELD = 'opened_acknowledgement';

    public function store(Request $request, #[CurrentUser] User $actor, EngineerLead $engineerLead, ResendRegistrationAcknowledgement $resend): RedirectResponse
    {
        Gate::authorize('update', $engineerLead);

        $seen = filter_var($request->input(self::SEEN_FIELD), FILTER_VALIDATE_INT);
        try {
            $mail = $resend->handle($actor, $engineerLead, $seen === false ? null : $seen);
        } catch (AcknowledgementNotResentException $exception) {
            return self::backWithError($engineerLead, $exception->getMessage());
        }

        if ($mail === null) {
            return redirect()->route('agent.engineers.index')->with(Notice::SESSION_KEY, '受付完了メールを送っている間に、この見込みエンジニアは消されました。送った結果は残っていません。');
        }

        return match ($mail->result) {
            EngineerLeadMailResult::Sent => redirect()->route('agent.engineers.leads.show', $engineerLead)->with(Notice::SESSION_KEY, '受付完了メールを送りました。'),
            EngineerLeadMailResult::Pending => self::backWithError($engineerLead, '受付完了メールを送れたか分かりません。結果を記録できませんでした。'),
            default => self::backWithError($engineerLead, '受付完了メールを送り直せませんでした。結果: '.EngineerLeadDisplay::mailResult($mail)),
        };
    }

    private static function backWithError(EngineerLead $lead, string $message): RedirectResponse
    {
        return redirect()->route('agent.engineers.leads.show', $lead)->withErrors([self::ERROR => $message]);
    }
}
