<?php

namespace Tests\Fixtures\Arch\ObservedByQualified\Models;

use Illuminate\Database\Eloquent\Model;
use Tests\Fixtures\Arch\ObservedByQualified\Observers\PostObserver;

// 違反: use せずに完全修飾の #[ObservedBy] でオブザーバーを付ける（規則「イベントを登録する属性を使わない」）
#[\Illuminate\Database\Eloquent\Attributes\ObservedBy([PostObserver::class])]
class Post extends Model {}
