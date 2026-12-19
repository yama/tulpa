<?php

namespace Tests\Fixtures\Arch\ObservedBy\Observers;

use Tests\Fixtures\Arch\ObservedBy\Models\Post;

// #[ObservedBy] の違反のフィクスチャが参照するオブザーバー
class PostObserver
{
    public function created(Post $post): void
    {
        $post->touch();
    }
}
