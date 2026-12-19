<?php

namespace Tests\Fixtures\Arch\DispatchesEvents\Events;

use Tests\Fixtures\Arch\DispatchesEvents\Models\Post;

// $dispatchesEvents の違反のフィクスチャが参照するイベント
class PostCreated
{
    public function __construct(public readonly Post $post) {}
}
