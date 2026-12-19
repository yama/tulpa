<?php

namespace Tests\Fixtures\Arch\RedisCluster\Services;

// 違反: グローバルの \RedisCluster（ext-redis のクラス）を型に使う（規則「Redis を直接使わない」）
class CacheWarmer
{
    public function __construct(private readonly \RedisCluster $cluster) {}

    public function cluster(): \RedisCluster
    {
        return $this->cluster;
    }
}
