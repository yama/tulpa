<?php

namespace App\Http\Controllers\Agent;

use App\Actions\EraseLinkedInterviewSupplement;
use App\Actions\InterviewSupplementLinkRules;
use App\Exceptions\LinkedInterviewSupplementNotErasableException;
use App\Http\Controllers\Controller;
use App\Models\EngineerLead;
use App\Models\InterviewSupplement;
use App\Models\User;
use App\View\Notice;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * リンクから届いた面談の補足の本文を、確認の画面を挟んで消す（ExecPlan 036 U4。access-control-and-roles.md「6.18」）。
 * ほかの見込みの補足は、ルートの結び付けが 404 にする。ログインした本人が書いた補足も 404（InterviewSupplementPolicy::eraseLinked）で、
 * 消せない理由より先に確かめる
 */
final class InterviewSupplementErasureController extends Controller
{
    /** 詳細に出す誤りの名前（欄に結び付かない） */
    public const ERROR = 'interview_supplement_erasure';

    public function show(EngineerLead $engineerLead, InterviewSupplement $interviewSupplement): View|RedirectResponse
    {
        Gate::authorize('eraseLinked', $interviewSupplement);

        if (InterviewSupplementLinkRules::isRegistered($engineerLead->id)) {
            return self::backWithError($engineerLead, LinkedInterviewSupplementNotErasableException::REGISTERED);
        }
        if ($interviewSupplement->isErased()) {
            return self::backWithError($engineerLead, LinkedInterviewSupplementNotErasableException::ALREADY_ERASED);
        }

        return view('agent.engineers.leads.supplement-erase', ['lead' => $engineerLead, 'supplement' => $interviewSupplement]);
    }

    public function destroy(#[CurrentUser] User $actor, EngineerLead $engineerLead, InterviewSupplement $interviewSupplement, EraseLinkedInterviewSupplement $erase): RedirectResponse
    {
        Gate::authorize('eraseLinked', $interviewSupplement);

        try {
            $erase->handle($actor, $interviewSupplement);
        } catch (LinkedInterviewSupplementNotErasableException $exception) {
            return self::backWithError($engineerLead, $exception->getMessage());
        }

        return redirect()->route('agent.engineers.leads.show', $engineerLead)->with(Notice::SESSION_KEY, 'リンクから届いた文の本文を消しました。');
    }

    private static function backWithError(EngineerLead $lead, string $message): RedirectResponse
    {
        return redirect()->route('agent.engineers.leads.show', $lead)->withErrors([self::ERROR => $message]);
    }
}
