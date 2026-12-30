<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * 無効にした人（クライアント担当者とエージェント）を、ログイン中でも次の要求から止める（ExecPlan 024 U3、032 U1。
 * access-control-and-roles.md「6.8」「6.14」）。名前は、担当者だけを止めていたときのまま。
 *
 * - 誰を止めるかは User::isDeactivated() が決める。クライアント担当者の分だけ、要求のたびに DB を読む（エージェントの分は、認証が読んだ User にある）
 * - セッションを捨ててから、未ログインと同じ認証の例外にする（ログイン画面へ戻す）。捨てないと、ログイン画面が入口へ送り返して転送が
 *   繰り返され、有効に戻したときに前のログインが生き返る。無効であることは、応答に出さない
 * - ログインの要るルートのまとまり（routes/web.php）にかけ、かけ忘れは tests/Support/RouteAccess.php が見つける
 * - ロールの制限とモデルの結び付けより先にかける（bootstrap/app.php）。後だと、403 や 404 が先に返る
 * - Livewire の更新の通信でもかかるよう、AppServiceProvider で Livewire の persistent middleware に登録する
 */
final class EnsureContactIsActive
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user instanceof User && $user->isDeactivated()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            throw new AuthenticationException;
        }

        return $next($request);
    }
}
