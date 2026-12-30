<?php

namespace App\Http\Controllers\Agent;

use App\Actions\WriteInterviewNote;
use App\Http\Controllers\Controller;
use App\Http\Requests\WriteInterviewNoteRequest;
use App\Models\EngineerLead;
use App\Models\InterviewNote;
use App\Models\User;
use App\View\Notice;
use App\View\OldInputScreen;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * 見込みエンジニアの面談メモを書く（ExecPlan 029 U3。access-control-and-roles.md「6.11」）。読むのは見込みの詳細。直す操作は作らない。
 * 送信の権限（EngineerLeadPolicy::update と InterviewNotePolicy::create）は WriteInterviewNoteRequest が確かめる
 */
final class InterviewNoteController extends Controller
{
    public function create(Request $request, EngineerLead $engineerLead): View
    {
        Gate::authorize('update', $engineerLead);
        Gate::authorize('create', InterviewNote::class);
        OldInputScreen::keepOnlyFor($request, route('agent.engineers.leads.interview-notes.create', $engineerLead));

        return view('agent.engineers.leads.interview-notes.create', ['lead' => $engineerLead]);
    }

    public function store(WriteInterviewNoteRequest $request, #[CurrentUser] User $author, EngineerLead $engineerLead, WriteInterviewNote $write): RedirectResponse
    {
        $write->handle($author, $engineerLead, $request->noteContent());

        return redirect()->route('agent.engineers.leads.show', $engineerLead)->with(Notice::SESSION_KEY, '面談メモを保存しました。');
    }
}
