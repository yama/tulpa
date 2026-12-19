<?php

namespace Tests\Fixtures\Arch\ModelBooted\Models;

use Illuminate\Database\Eloquent\Model;

// 違反: booted でモデルのイベントを登録する（規則「モデルで boot・booted・booting を書かない」）
class Post extends Model
{
    protected static function booted(): void
    {
        static::created(function (Post $post): void {
            $post->touch();
        });
    }
}
