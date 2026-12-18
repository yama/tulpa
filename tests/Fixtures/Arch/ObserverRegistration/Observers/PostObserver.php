<?php

namespace Tests\Fixtures\Arch\ObserverRegistration\Observers;

use Tests\Fixtures\Arch\ObserverRegistration\Models\Post;

// オブザーバーの登録の違反のフィクスチャが登録するオブザーバー
class PostObserver
{
    public function created(Post $post): void
    {
        $post->touch();
    }
}
