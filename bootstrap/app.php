<?php

use App\Http\Middleware\EnsureContactIsActive;
use App\Http\Middleware\EnsureUserHasRole;
use App\Services\FailureNotices;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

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
        // 無効の人を止める判定は、さらにその前。後だと、ログイン画面へ戻る前に 403 や 404 が返る（ExecPlan 024 U3、032 U1）
        $middleware->prependToPriorityList(EnsureUserHasRole::class, EnsureContactIsActive::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // 予期しないエラーを控え、応答を返した後にオーナーへメールで知らせる（ExecPlan 041 U2）。元のログはそのまま書かれる
        $exceptions->report(function (Throwable $exception): void {
            FailureNotices::capture($exception);
        });

        // 最初のオーナーを作る画面の合言葉は、入力の誤りで戻っても欄に戻さない。セッションにも残さない（ExecPlan 043）。パスワードは Laravel が除く
        $exceptions->dontFlash(['passphrase']);

        $rendersJson = fn (Request $request): bool => $request->is('api/*') || $request->expectsJson();
        $exceptions->shouldRenderJsonWhen($rendersJson);

        // JSON の 404 は、どれも同じ文にする。既定では、無い番号はモデルのクラス名の入った文、開いてよくない番号は Not Found になり、
        // その番号のものがあるかが漏れる（access-control-and-roles.md「6.4」）。Gate の 404 は NotFoundHttpException でないので、状態で見る
        $exceptions->render(fn (HttpExceptionInterface $exception, Request $request): ?JsonResponse => $exception->getStatusCode() === Response::HTTP_NOT_FOUND
            && $rendersJson($request) && config('app.debug') !== true
                ? response()->json(['message' => 'Not Found'], Response::HTTP_NOT_FOUND, $exception->getHeaders(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
                : null);
    })->create();
