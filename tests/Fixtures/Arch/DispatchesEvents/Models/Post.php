<?php

namespace Tests\Fixtures\Arch\DispatchesEvents\Models;

use Illuminate\Database\Eloquent\Model;
use Tests\Fixtures\Arch\DispatchesEvents\Events\PostCreated;

// 違反: $dispatchesEvents でモデルのイベントを発行する（規則「モデルで $dispatchesEvents・$observables を使わない」）
class Post extends Model
{
    /**
     * @var array<string, class-string>
     */
    protected $dispatchesEvents = [
        'created' => PostCreated::class,
    ];
}
