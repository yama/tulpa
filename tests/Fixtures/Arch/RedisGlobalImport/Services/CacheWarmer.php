<?php

namespace Tests\Fixtures\Arch\RedisGlobalImport\Services;

use Redis;

// 違反: グローバルの Redis（Facade のエイリアスか ext-redis のクラス）を use して使う（規則「Redis を直接使わない」）
class CacheWarmer
{
    public function warm(): void
    {
        (new Redis)->set('posts', 'warm');
    }
}
