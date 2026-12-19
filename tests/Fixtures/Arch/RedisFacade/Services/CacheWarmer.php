<?php

namespace Tests\Fixtures\Arch\RedisFacade\Services;

use Illuminate\Support\Facades\Redis;

// 違反: Redis のファサードを使う（規則「Redis を直接使わない」）
class CacheWarmer
{
    public function warm(): void
    {
        Redis::set('posts', 'warm');
    }
}
