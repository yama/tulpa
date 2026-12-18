<?php

namespace Tests\Fixtures\Arch\WhenBooted\Models;

use Illuminate\Database\Eloquent\Model;

// 違反: whenBooted で起動後の処理を登録する（規則「モデルのイベントとオブザーバーを登録しない」）
class Post extends Model
{
    public static function registerAfterBoot(): void
    {
        static::whenBooted(function (): void {
            //
        });
    }
}
