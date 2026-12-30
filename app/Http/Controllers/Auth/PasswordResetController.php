<?php

namespace App\Http\Controllers\Auth;

use App\Actions\ResetPassword;
use App\Actions\SendPasswordChangedNotice;
use App\Exceptions\UnusableResetLinkException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ResetPasswordRequest;
use App\View\Notice;
use App\View\OldInputScreen;
use App\View\SecretUrlScreen;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

use function Illuminate\Support\defer;

/**
 * 再設定リンクの画面と、本人によるパスワードの決め直し（ExecPlan 026 U1。access-control-and-roles.md「6.9」）
 *
 * - 開いただけでは、使えるリンクかどうかを調べず、示さない
 * - 済んだ後は自動でログインさせず、ログイン画面へ送る。本人へ知らせるメールは、応答を返した後に送る
 */
final class PasswordResetController extends Controller
{
    /** 決め直せなかったときの誤りの名前（どの欄にも結び付けない。メールアドレスの誤りかどうかを伝えないため） */
    public const LINK_ERROR = 'link';

    public function show(Request $request, #[SensitiveParameter] string $token): Response
    {
        OldInputScreen::keepOnlyFor($request, route('password.reset', $token));

        return response()->view('auth.reset-password', ['token' => $token], headers: SecretUrlScreen::HEADERS);
    }

    public function store(ResetPasswordRequest $request, ResetPassword $reset, SendPasswordChangedNotice $notice, #[SensitiveParameter] string $token): RedirectResponse
    {
        try {
            $userId = $reset->handle($token, $request->string('email')->value(), $request->string('password')->value());
        } catch (UnusableResetLinkException $exception) {
            throw ValidationException::withMessages([self::LINK_ERROR => $exception->getMessage()])->redirectTo(route('password.reset', $token));
        }

        $changedAt = CarbonImmutable::now();
        defer(fn () => $notice->handle($userId, $changedAt));

        return redirect()->route('login')
            ->with(Notice::SESSION_KEY, 'パスワードを決め直しました。新しいパスワードでログインしてください。ほかの端末でログインしていた場合は、そちらでもログインし直してください。');
    }
}
