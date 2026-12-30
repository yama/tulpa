<?php

namespace App\Http\Controllers\Engineer;

use App\Actions\EraseInterviewSupplement;
use App\Exceptions\InterviewSupplementAlreadyErasedException;
use App\Http\Controllers\Controller;
use App\Models\InterviewSupplement;
use App\View\Notice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * エンジニア本人が、自分の面談の補足の本文を、確認の画面を挟んで消す（ExecPlan 034 U4。access-control-and-roles.md「6.16」）。
 * 権限（InterviewSupplementPolicy::erase。ほかの人の補足は 404）を、もう消してあるかより先に確かめる。担当者が消すルートは作らない
 */
final class InterviewSupplementErasureController extends Controller
{
    /** プロフィールに出す誤りの名前（欄に結び付かない） */
    public const ERROR = 'interview_supplement_erasure';

    public function show(InterviewSupplement $interviewSupplement): View|RedirectResponse
    {
        Gate::authorize('erase', $interviewSupplement);

        if ($interviewSupplement->isErased()) {
            return self::backWithError(InterviewSupplementAlreadyErasedException::MESSAGE);
        }

        return view('engineer.profile.interview-supplements.erase', ['supplement' => $interviewSupplement]);
    }

    public function destroy(InterviewSupplement $interviewSupplement, EraseInterviewSupplement $erase): RedirectResponse
    {
        Gate::authorize('erase', $interviewSupplement);

        try {
            $erase->handle($interviewSupplement);
        } catch (InterviewSupplementAlreadyErasedException $exception) {
            return self::backWithError($exception->getMessage());
        }

        return redirect()->route('engineer.profile.index')->with(Notice::SESSION_KEY, '面談の補足の本文を消しました。');
    }

    private static function backWithError(string $message): RedirectResponse
    {
        return redirect()->route('engineer.profile.index')->withErrors([self::ERROR => $message]);
    }
}
