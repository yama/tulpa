<?php

use App\Enums\UserRole;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\HomeController;
use App\Http\Middleware\EnsureUserHasRole;
use Illuminate\Support\Facades\Route;

// ルートを足したら、tests/Support/RouteAccess.php の表に「誰が開けるか」の行を同じ変更で足す（表と違うとテストが落ちる）

// ログイン（ExecPlan 007 U3）。ログイン済みなら guest が home へ送る（bootstrap/app.php の redirectUsersTo）
Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->name('login.store');
});

Route::middleware('auth')->group(function () {
    // トップページ。ロールの入口へ送る
    Route::get('/', HomeController::class)->name('home');

    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    // ロールごとの入口（ExecPlan 007 U2 の仮のダッシュボード）。オーナーはエージェント用を使う（UserRole::homeRouteName()）
    Route::view('/agent', 'agent.dashboard')
        ->middleware(EnsureUserHasRole::any(UserRole::Agent, UserRole::Owner))
        ->name('agent.dashboard');

    Route::view('/engineer', 'engineer.dashboard')
        ->middleware(EnsureUserHasRole::any(UserRole::Engineer))
        ->name('engineer.dashboard');

    Route::view('/client', 'client.dashboard')
        ->middleware(EnsureUserHasRole::any(UserRole::ClientContact))
        ->name('client.dashboard');
});
