<?php

namespace Tests\Fixtures\Arch\Observables\Models;

use Illuminate\Database\Eloquent\Model;

// 違反: $observables で独自のモデルのイベントを足す（規則「モデルで $dispatchesEvents・$observables を使わない」）
class Post extends Model
{
    /**
     * @var string[]
     */
    protected $observables = ['published'];
}
