<?php

namespace App\Http\Controllers\Auth;

use App\Actions\InvitationRules;
use App\Actions\RegisterInvitedAgent;
use App\Actions\RegisterInvitedClientContact;
use App\Actions\RegisterInvitedEngineer;
use App\Enums\InvitationType;
use App\Exceptions\UnusableInvitationException;
use App\Http\Controllers\Controller;
use App\Http\Requests\RegisterInvitedUserRequest;
use App\View\Notice;
use App\View\OldInputScreen;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use SensitiveParameter;

/**
 * 登録リンクの画面と、招待された本人の登録（ExecPlan 023 U1、024 U1、030 U1。access-control-and-roles.md「6.7」「6.8」「6.12」）
 *
 * - 画面はどの種類の招待も同じで、招待した会社の名前も出さない。登録の操作だけを、招待の種類で分ける（送られた値では決めない）
 * - 開いただけでは招待は使われない
 * - 使えないリンクは、どの操作でも UnusableInvitationException が同じ画面を返す
 * - 登録の後は自動でログインさせず、ログイン画面へ送る
 */
final class InvitationController extends Controller
{
    public function show(Request $request, #[SensitiveParameter] string $token): Response
    {
        $invitation = InvitationRules::usable($token);
        OldInputScreen::keepOnlyFor($request, route('invitations.show', $token));

        return response()->view('auth.invitation', [
            'invitation' => $invitation,
            'token' => $token,
        ], headers: UnusableInvitationException::HEADERS);
    }

    public function store(
        RegisterInvitedUserRequest $request,
        RegisterInvitedEngineer $registerEngineer,
        RegisterInvitedClientContact $registerClientContact,
        RegisterInvitedAgent $registerAgent,
        #[SensitiveParameter] string $token,
    ): RedirectResponse {
        $register = match (InvitationRules::usable($token)->type) {
            InvitationType::Engineer => $registerEngineer,
            InvitationType::ClientContact => $registerClientContact,
            InvitationType::Agent => $registerAgent,
        };
        $register->handle($token, $request->string('name')->value(), $request->string('password')->value());

        return redirect()->route('login')
            ->with(Notice::SESSION_KEY, '登録が済みました。メールアドレスと、決めたパスワードでログインしてください。');
    }
}
