<?php

namespace Tests\Fixtures\Arch\RedisStore\Services;

use Illuminate\Cache\RedisStore;

// 違反: キャッシュの Redis のストアに依存する（規則「Redis を直接使わない」）
class CacheWarmer
{
    public function __construct(private readonly RedisStore $store) {}

    public function store(): RedisStore
    {
        return $this->store;
    }
}
