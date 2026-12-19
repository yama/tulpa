<?php

namespace App\Providers;

use App\Http\Middleware\EnsureUserHasRole;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use LogicException;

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

        // 訳の書き漏れ（lang/ja/ と lang/ja.json に無いキー）を、本番以外では例外にする（ExecPlan 007 U3）。
        // 本番ではキーをそのまま出す。検査の規則が任意の上書きを探すキー（validation.custom・validation.values）は除く
        if (! $this->app->isProduction()) {
            Lang::handleMissingKeysUsing(function (string $key, array $replace, ?string $locale): string {
                if (preg_match('/\Avalidation\.(custom|values)(\.|\z)/', $key) === 1) {
                    return $key;
                }

                throw new LogicException("訳が無い: {$key}（ロケール: {$locale}。lang/ja/ か lang/ja.json に足す）");
            });
        }
    }
}
