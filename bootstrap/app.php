<?php

use App\Http\Middleware\EnsureContactIsActive;
use App\Http\Middleware\EnsureUserHasRole;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // 未ログインはログイン画面へ、ログイン済みで guest のルート（ログイン画面）を開いたら home（ロールの入口へ送る）へ。
        // 既定は名前が dashboard のルートを先に探すので、後で足すルートに左右されないよう明示する（ExecPlan 007 U3）
        $middleware->redirectGuestsTo(fn (): string => route('login'));
        $middleware->redirectUsersTo(fn (): string => route('home'));

        // ロールの制限を、ルートのモデルの結び付け（SubstituteBindings）より先にかける。後だと、範囲外のロールが存在しない id を
        // 開くと 404、存在する id だと 403 になり、id の有無が漏れる（access-control-and-roles.md「6.4」。ExecPlan 011 U2）。
        // 認証（AuthenticatesRequests）は既定の優先順でこれより前のまま
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureUserHasRole::class);
        // 無効の担当者を止める判定は、さらにその前。後だと、ログイン画面へ戻る前に 403 や 404 が返る（ExecPlan 024 U3）
        $middleware->prependToPriorityList(EnsureUserHasRole::class, EnsureContactIsActive::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
