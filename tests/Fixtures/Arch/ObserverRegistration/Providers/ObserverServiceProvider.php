<?php

namespace Tests\Fixtures\Arch\ObserverRegistration\Providers;

use Illuminate\Support\ServiceProvider;
use Tests\Fixtures\Arch\ObserverRegistration\Models\Post;
use Tests\Fixtures\Arch\ObserverRegistration\Observers\PostObserver;

// 違反: observe でオブザーバーを登録する（規則「モデルのイベントとオブザーバーを登録しない」）
class ObserverServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Post::observe(PostObserver::class);
    }
}
