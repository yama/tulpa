<?php

namespace Tests\Fixtures\Arch\TraitBooted\Models;

use Illuminate\Database\Eloquent\Model;
use Tests\Fixtures\Arch\TraitBooted\Concerns\RegistersEvents;

// 違反: トレイトから booted を取り込む（規則「モデルで boot・booted・booting を書かない」）
class Post extends Model
{
    use RegistersEvents;
}
