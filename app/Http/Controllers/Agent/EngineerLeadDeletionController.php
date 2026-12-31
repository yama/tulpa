<?php

namespace App\Http\Controllers\Agent;

use App\Actions\DeleteEngineerLead;
use App\Exceptions\EngineerLeadNotDeletableException;
use App\Http\Controllers\Controller;
use App\Models\EngineerLead;
use App\Models\User;
use App\View\Notice;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * 見込みエンジニアを、確認の画面を挟んで消す（ExecPlan 028 U4。access-control-and-roles.md「6.10」）。
 * 権限（EngineerLeadPolicy::delete）を、消せるかより先に確かめる。消せない見込みは、理由の出る詳細へ戻す
 */
final class EngineerLeadDeletionController extends Controller
{
    /** 詳細に出す誤りの名前（欄に結び付かない） */
    public const ERROR = 'lead_deletion';

    public function show(EngineerLead $engineerLead): View|RedirectResponse
    {
        Gate::authorize('delete', $engineerLead);

        // 理由は、移った先の詳細に、消す操作の代わりに出る
        return DeleteEngineerLead::blockedReason($engineerLead) === null
            ? view('agent.engineers.leads.delete', [
                'lead' => $engineerLead,
                'interviewNoteCount' => $engineerLead->interviewNotes()->count(),
                'supplementCount' => $engineerLead->interviewSupplements()->count(),
                'hasFile' => $engineerLead->file()->exists(),
            ])
            : redirect()->route('agent.engineers.leads.show', $engineerLead);
    }

    public function destroy(#[CurrentUser] User $actor, EngineerLead $engineerLead, DeleteEngineerLead $delete): RedirectResponse
    {
        Gate::authorize('delete', $engineerLead);

        try {
            $delete->handle($actor, $engineerLead);
        } catch (EngineerLeadNotDeletableException $exception) {
            return redirect()->route('agent.engineers.leads.show', $engineerLead)->withErrors([self::ERROR => $exception->getMessage()]);
        }

        return redirect()->route('agent.engineers.index')->with(Notice::SESSION_KEY, '見込みエンジニアを消しました。');
    }
}
