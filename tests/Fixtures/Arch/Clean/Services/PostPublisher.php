<?php

namespace Tests\Fixtures\Arch\Clean\Services;

use Illuminate\Support\Facades\Cache;
use Tests\Fixtures\Arch\Clean\Enums\PostStatus;
use Tests\Fixtures\Arch\Clean\Models\Post;
use Tests\Fixtures\Arch\Clean\Support\Redis;

/**
 * 対照: 規則の語に似たものを、違反にならない形で含むクラス
 *
 * コメントの中の Post::created( や Redis::get( と、文字列の 'observe' は読まない。自分の名前空間の Redis クラスと、
 * ->booted のようなメソッドの名前は違反にしない。
 */
class PostPublisher
{
    public function publish(Post $post): string
    {
        $post->setAttribute('status', PostStatus::Published);
        $post->save();
        Cache::forget('posts');
        $post->setAttribute('note', 'observe');

        return (new Redis)->name();
    }
}
