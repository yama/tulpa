<?php

namespace Tests\Fixtures\Arch\StaticEventRegistration\Providers;

use Illuminate\Support\ServiceProvider;
use Tests\Fixtures\Arch\StaticEventRegistration\Models\Post;

// 違反: モデルの外から静的メソッドでモデルのイベントを登録する（規則「モデルのイベントとオブザーバーを登録しない」）
class EventServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Post::saved(function (Post $post): void {
            $post->touch();
        });
    }
}
