<?php

namespace App\Http\Controllers\Auth;

use App\Actions\SendPasswordResetMail;
use App\Http\Controllers\Controller;
use App\Http\Requests\ForgotPasswordRequest;
use App\Services\MailSettings;
use App\View\OldInputScreen;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

use function Illuminate\Support\defer;

/**
 * ログイン画面から、再設定リンクをメールで頼む（ExecPlan 026 U3。access-control-and-roles.md「6.9」）
 *
 * - 答えは、登録の有無・間隔と上限・送信の失敗によらず同じ。登録を調べるのも送るのも、応答を返した後
 * - メールを送れない設定では、入力欄の代わりに、連絡するよう案内する。直接送られても、送る操作が何も作らず、同じ画面へ戻す
 */
final class ForgotPasswordController extends Controller
{
    /** 頼んだ直後の画面を1回だけ出す印 */
    private const REQUESTED = 'password_reset_requested';

    public function show(Request $request, MailSettings $settings): View
    {
        if (! $settings->isSendable()) {
            return view('auth.forgot-password-unavailable');
        }
        if ($request->session()->has(self::REQUESTED)) {
            return view('auth.forgot-password-requested');
        }
        OldInputScreen::keepOnlyFor($request, route('password.request'));

        return view('auth.forgot-password');
    }

    public function store(ForgotPasswordRequest $request, SendPasswordResetMail $send): RedirectResponse
    {
        $email = $request->string('email')->value();
        defer(fn () => $send->handle($email));

        return redirect()->route('password.request')->with(self::REQUESTED, true);
    }
}
