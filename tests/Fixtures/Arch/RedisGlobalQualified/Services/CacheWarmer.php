<?php

namespace Tests\Fixtures\Arch\RedisGlobalQualified\Services;

// 違反: use せずに完全修飾のグローバルの \Redis を使う（規則「Redis を直接使わない」）
class CacheWarmer
{
    public function warm(): void
    {
        (new \Redis)->set('posts', 'warm');
    }
}
