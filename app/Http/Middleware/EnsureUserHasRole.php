<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Models\User;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * ルートを開けるロールを制限する（ExecPlan 007 U2）。ロールの判定はここの1か所だけで行う。
 *
 * - 開けるロールはすべて並べる。オーナーを素通しする特例は持たない（ExecPlan 007 の Decision Log）
 * - ログインしていなければ認証の例外（ログイン画面へ戻す。access-control-and-roles.md「6.4」）
 * - ロールの指定が無い・知らない値は、ルートの書き誤りとして例外にする（誰も通さない）
 * - ロールが合わなければ 403（ロールの範囲は秘密ではないため。同じく「6.4」）
 * - Livewire の更新の通信でもかかるよう、AppServiceProvider で Livewire の persistent middleware に登録する
 */
final class EnsureUserHasRole
{
    /**
     * ルートに書く指定を作る（例: EnsureUserHasRole::any(UserRole::Agent, UserRole::Owner)）
     */
    public static function any(UserRole ...$roles): string
    {
        if ($roles === []) {
            throw new LogicException('開けるロールを1つ以上指定する');
        }

        return self::class.':'.implode(',', array_map(fn (UserRole $role): string => $role->value, $roles));
    }

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        if ($roles === []) {
            throw new LogicException('ロールの制限に、開けるロールの指定が無い（EnsureUserHasRole::any() で書く）');
        }
        $allowed = array_map(fn (string $value): UserRole => UserRole::from($value), $roles);

        $user = $request->user();
        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        if (! in_array($user->role, $allowed, true)) {
            abort(Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
