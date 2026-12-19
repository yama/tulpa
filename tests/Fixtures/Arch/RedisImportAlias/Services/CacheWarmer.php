<?php

namespace Tests\Fixtures\Arch\RedisImportAlias\Services;

use Illuminate\Support\Facades\Redis as KeyValueStore;

// 違反: Redis のファサードを as の別名で使う（規則「Redis を直接使わない」）
class CacheWarmer
{
    public function warm(): void
    {
        KeyValueStore::set('posts', 'warm');
    }
}
