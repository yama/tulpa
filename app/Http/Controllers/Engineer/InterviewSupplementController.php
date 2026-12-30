<?php

namespace App\Http\Controllers\Engineer;

use App\Actions\WriteInterviewSupplement;
use App\Http\Controllers\Controller;
use App\Http\Requests\WriteInterviewSupplementRequest;
use App\Models\InterviewSupplement;
use App\Models\User;
use App\Services\OwnEngineerLead;
use App\View\Notice;
use App\View\OldInputScreen;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * エンジニア本人が、面談の補足を書く（ExecPlan 034 U3。access-control-and-roles.md「6.16」）。読むのは「プロフィール」。直す操作は作らない。本文を消すのは InterviewSupplementErasureController。
 * どの見込みへの補足かは、送られた値でなくログインしている人から決める。自分の登録の無い人には 404。
 * 画面の文は、面談の記録と見込みの状態によらず同じにする（ビューに見込みを渡さない）
 */
final class InterviewSupplementController extends Controller
{
    public function create(Request $request, #[CurrentUser] User $user): View
    {
        $lead = OwnEngineerLead::find($user) ?? abort(404);
        Gate::authorize('create', [InterviewSupplement::class, $lead]);
        OldInputScreen::keepOnlyFor($request, route('engineer.profile.interview-supplements.create'));

        return view('engineer.profile.interview-supplements.create');
    }

    public function store(WriteInterviewSupplementRequest $request, WriteInterviewSupplement $write): RedirectResponse
    {
        $write->handle($request->ownLead(), $request->supplementContent());

        return redirect()->route('engineer.profile.index')->with(Notice::SESSION_KEY, '面談の補足を保存しました。');
    }
}
