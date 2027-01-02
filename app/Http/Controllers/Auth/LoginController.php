<?php

namespace App\Http\Controllers\Auth;

use App\Actions\CreateFirstOwner;
use App\Actions\RemovePushDevice;
use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Services\PushDevice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * ログインとログアウト（ExecPlan 007 U3）
 *
 * - ログインの後は、直前に開こうとした画面でなく、常に home（ロールの入口へ送る）へ送る（ExecPlan 007 の Decision Log）
 * - 「ログインしたままにする」は持たない（同じく Decision Log）
 * - 差戻しの通知を受け取る端末なら、ログアウトのときと、別の人がログインしたときに、その端末の登録を消す（ExecPlan 037 U3）。
 *   ログアウトのルートはログインの要るまとまりの外にあり、セッションが切れた後でも動く
 */
final class LoginController extends Controller
{
    /** ログアウトの直後のログイン画面だけで、ブラウザの側の購読を解く印（1回だけの値） */
    public const LOGGED_OUT = 'logged_out';

    public function create(CreateFirstOwner $createFirstOwner): View
    {
        // オーナーがいない間だけ、作る画面への案内を出す（ExecPlan 043）。DB を読めなければ、例外のまま 500 にする
        return view('auth.login', ['needsFirstOwner' => ! $createFirstOwner->ownerExists()]);
    }

    public function store(LoginRequest $request, PushDevice $device, RemovePushDevice $remove): RedirectResponse
    {
        // ログインの前のセッション ID は使い続けない（セッションの固定を防ぐ）。SessionGuard::login() が
        // セッションを作り直すので、ここで regenerate() は呼ばない（tests/Feature/LoginTest.php が ID の変化を確かめる）
        $request->authenticate();

        $response = redirect()->route('home');
        $deviceToken = PushDevice::token($request);
        if ($deviceToken === null) {
            return $response;
        }
        $remove->handle($deviceToken, keepFor: $request->user());

        // 端末を見分けられる期限を、使っている間は延ばす
        return $response->withCookie($device->cookie($request, $deviceToken));
    }

    public function destroy(Request $request, PushDevice $device, RemovePushDevice $remove): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $response = redirect()->route('login')->with(self::LOGGED_OUT, true);
        $deviceToken = PushDevice::token($request);

        // 消せなかったら、次のログインで消せるように、クッキーを残す
        return $deviceToken !== null && $remove->handle($deviceToken)
            ? $response->withCookie($device->forget())
            : $response;
    }
}
