<?php

namespace Tests\Fixtures\Arch\RedisContract\Services;

use Illuminate\Contracts\Redis\Factory;

// 違反: Redis の契約（Illuminate\Contracts\Redis の下）に依存する（規則「Redis を直接使わない」）
class CacheWarmer
{
    public function __construct(private readonly Factory $redis) {}

    public function factory(): Factory
    {
        return $this->redis;
    }
}
