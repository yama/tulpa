<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * ログインとログアウト（ExecPlan 007 U3）
 *
 * - ログインの後は、直前に開こうとした画面でなく、常に home（ロールの入口へ送る）へ送る（ExecPlan 007 の Decision Log）
 * - 「ログインしたままにする」は持たない（同じく Decision Log）
 */
final class LoginController extends Controller
{
    public function create(): View
    {
        return view('auth.login');
    }

    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        // セッションの固定を防ぐため、ログインの前のセッション ID を使い続けない
        $request->session()->regenerate();

        return redirect()->route('home');
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
