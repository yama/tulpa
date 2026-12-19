<?php

use App\Enums\UserRole;
use App\Http\Middleware\EnsureUserHasRole;
use Illuminate\Support\Facades\Route;

// ルートを足したら、tests/Support/RouteAccess.php の表に「誰が開けるか」の行を同じ変更で足す（表と違うとテストが落ちる）

Route::view('/', 'welcome');

// ロールごとの入口（ExecPlan 007 U2 の仮のダッシュボード）。オーナーはエージェント用を使う（UserRole::homeRouteName()）
Route::middleware('auth')->group(function () {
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
