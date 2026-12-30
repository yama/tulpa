<?php

namespace App\Http\Controllers\Agent;

use App\Actions\EraseInterviewNote;
use App\Exceptions\InterviewNoteAlreadyErasedException;
use App\Http\Controllers\Controller;
use App\Models\EngineerLead;
use App\Models\InterviewNote;
use App\Models\User;
use App\View\Notice;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * 面談メモの本文を、確認の画面を挟んで消す（ExecPlan 029 U3。access-control-and-roles.md「6.11」）。
 * ほかの見込みの面談メモは、ルートの結び付けが 404 にする。権限（InterviewNotePolicy::erase）を、もう消してあるかより先に確かめる
 */
final class InterviewNoteErasureController extends Controller
{
    /** 詳細に出す誤りの名前（欄に結び付かない） */
    public const ERROR = 'interview_note_erasure';

    public function show(EngineerLead $engineerLead, InterviewNote $interviewNote): View|RedirectResponse
    {
        Gate::authorize('erase', $interviewNote);

        if ($interviewNote->isErased()) {
            return self::backWithError($engineerLead, InterviewNoteAlreadyErasedException::MESSAGE);
        }

        return view('agent.engineers.leads.interview-notes.erase', [
            'lead' => $engineerLead,
            'note' => $interviewNote->load('author:id,name'),
        ]);
    }

    public function destroy(#[CurrentUser] User $actor, EngineerLead $engineerLead, InterviewNote $interviewNote, EraseInterviewNote $erase): RedirectResponse
    {
        Gate::authorize('erase', $interviewNote);

        try {
            $erase->handle($actor, $interviewNote);
        } catch (InterviewNoteAlreadyErasedException $exception) {
            return self::backWithError($engineerLead, $exception->getMessage());
        }

        return redirect()->route('agent.engineers.leads.show', $engineerLead)->with(Notice::SESSION_KEY, '面談メモの本文を消しました。');
    }

    private static function backWithError(EngineerLead $lead, string $message): RedirectResponse
    {
        return redirect()->route('agent.engineers.leads.show', $lead)->withErrors([self::ERROR => $message]);
    }
}
