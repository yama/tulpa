<?php

namespace Tests\Fixtures\Arch\ObservedBy\Models;

use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Tests\Fixtures\Arch\ObservedBy\Observers\PostObserver;

// 違反: #[ObservedBy] でオブザーバーを付ける（規則「#[ObservedBy] を使わない」）
#[ObservedBy([PostObserver::class])]
class Post extends Model {}
