<?php

namespace Tests\Fixtures\Arch\RedisManager\Services;

use Illuminate\Redis\RedisManager;

// 違反: Illuminate\Redis の名前空間のクラスに依存する（規則「Redis を直接使わない」）
class CacheWarmer
{
    public function __construct(private readonly RedisManager $redis) {}

    public function manager(): RedisManager
    {
        return $this->redis;
    }
}
