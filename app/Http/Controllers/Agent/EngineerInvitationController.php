<?php

namespace App\Http\Controllers\Agent;

use App\Actions\InviteEngineer;
use App\Exceptions\InvitationRefusedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\InviteEngineerRequest;
use App\Models\Invitation;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * エンジニアの招待（ExecPlan 023 U1。access-control-and-roles.md「6.7」）。
 *
 * 登録リンクは、送信への応答の画面にそのまま出す。ほかの画面のように保存の後に別の画面へ送ると、元の値をセッションに入れることになり、
 * セッションを DB に置く構成では DB に残る（ExecPlan 023 の Decision Log）
 */
final class EngineerInvitationController extends Controller
{
    public function create(): View
    {
        Gate::authorize('create', Invitation::class);

        return view('agent.engineers.invitations.create');
    }

    public function store(InviteEngineerRequest $request, InviteEngineer $invite): Response
    {
        try {
            $issued = $invite->handle($request->string('name')->value(), $request->string('email')->value());
        } catch (InvitationRefusedException $exception) {
            throw ValidationException::withMessages(['email' => $exception->getMessage()])
                ->redirectTo(route('agent.engineers.invitations.create'));
        }

        return response()->view('agent.engineers.invitations.issued', [
            'invitation' => $issued->invitation,
            'url' => route('invitations.show', $issued->token),
        ], headers: ['Cache-Control' => 'no-store']);
    }
}
