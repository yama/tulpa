<?php

namespace Tests\Fixtures\Arch\ObservedByQualified\Observers;

use Tests\Fixtures\Arch\ObservedByQualified\Models\Post;

// 完全修飾の #[ObservedBy] の違反のフィクスチャが参照するオブザーバー
class PostObserver
{
    public function created(Post $post): void
    {
        $post->touch();
    }
}
