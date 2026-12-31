<?php

namespace App\Http\Controllers\Agent;

use App\Actions\SendInterviewReminder;
use App\Enums\EngineerLeadMailResult;
use App\Exceptions\InterviewReminderNotSentException;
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
 * 見込みエンジニアの詳細から、面談のリマインダーを手で送る（ExecPlan 038 U1。access-control-and-roles.md「6.20」）。
 * その場で送り、結果を詳細に出す。受け取るのは、画面を開いたときの内容を表す文字列だけ。宛先と文は受け取らない
 */
final class EngineerLeadInterviewReminderController extends Controller
{
    /** 詳細に出す誤りの名前（欄に結び付かない） */
    public const ERROR = 'interview_reminder';

    /** 画面を開いたときの InterviewReminderPlan::$openedKey */
    public const OPENED_FIELD = 'opened_reminder';

    public function store(Request $request, #[CurrentUser] User $actor, EngineerLead $engineerLead, SendInterviewReminder $send): RedirectResponse
    {
        Gate::authorize('update', $engineerLead);

        $opened = $request->input(self::OPENED_FIELD);
        try {
            $mail = $send->byHand($actor, $engineerLead, is_string($opened) ? $opened : '');
        } catch (InterviewReminderNotSentException $exception) {
            return self::backWithError($engineerLead, $exception->getMessage());
        }

        if ($mail === null) {
            return redirect()->route('agent.engineers.index')->with(Notice::SESSION_KEY, '面談のリマインダーを送っている間に、この見込みエンジニアは消されました。送った結果は残っていません。');
        }

        return match ($mail->result) {
            EngineerLeadMailResult::Sent => redirect()->route('agent.engineers.leads.show', $engineerLead)->with(Notice::SESSION_KEY, '面談のリマインダーを送りました。'),
            EngineerLeadMailResult::Pending => self::backWithError($engineerLead, '面談のリマインダーを送れたか分かりません。結果を記録できませんでした。'),
            default => self::backWithError($engineerLead, '面談のリマインダーを送れませんでした。結果: '.EngineerLeadDisplay::mailResult($mail)),
        };
    }

    private static function backWithError(EngineerLead $lead, string $message): RedirectResponse
    {
        return redirect()->route('agent.engineers.leads.show', $lead)->withErrors([self::ERROR => $message]);
    }
}
