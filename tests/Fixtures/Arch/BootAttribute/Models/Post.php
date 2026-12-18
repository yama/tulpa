<?php

namespace Tests\Fixtures\Arch\BootAttribute\Models;

use Illuminate\Database\Eloquent\Attributes\Boot;
use Illuminate\Database\Eloquent\Model;

// 違反: #[Boot] で起動時の処理を足す（規則「イベントを登録する属性を使わない」）
class Post extends Model
{
    #[Boot]
    protected static function registerHooks(): void
    {
        //
    }
}
