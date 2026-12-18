<?php

namespace Tests\Fixtures\Arch\InitializeAttribute\Models;

use Illuminate\Database\Eloquent\Attributes\Initialize;
use Illuminate\Database\Eloquent\Model;

// 違反: #[Initialize] で生成時の処理を足す（規則「イベントを登録する属性を使わない」）
class Post extends Model
{
    #[Initialize]
    protected function prepare(): void
    {
        //
    }
}
