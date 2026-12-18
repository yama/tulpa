<?php

namespace Tests\Fixtures\Arch\ModelBoot\Models;

use Illuminate\Database\Eloquent\Model;

// 違反: boot を上書きする（規則「モデルで boot・booted・booting を書かない」）
class Post extends Model
{
    protected static function boot(): void
    {
        parent::boot();
    }
}
