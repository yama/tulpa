<?php

namespace Tests\Fixtures\Arch\ModelBooting\Models;

use Illuminate\Database\Eloquent\Model;

// 違反: booting を書く（規則「モデルで boot・booted・booting を書かない」）
class Post extends Model
{
    protected static function booting(): void
    {
        //
    }
}
