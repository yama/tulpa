<?php

namespace App\Providers;

use App\Http\Middleware\EnsureUserHasRole;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * アプリのサービスを登録する
     */
    public function register(): void
    {
        //
    }

    /**
     * アプリのサービスを起動する
     */
    public function boot(): void
    {
        // Livewire の更新の通信は画面のルートと別の URL へ届き、ここに登録したミドルウェアだけが画面のルートから
        // もう一度かかる（標準の auth は Livewire が登録済み）。登録しないとロールの制限が素通りする（ExecPlan 007 U2）
        Livewire::addPersistentMiddleware([EnsureUserHasRole::class]);
    }
}
