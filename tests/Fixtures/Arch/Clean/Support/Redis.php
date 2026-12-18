<?php

namespace Tests\Fixtures\Arch\Clean\Support;

/**
 * 対照: 名前が Redis でも、自分の名前空間のクラスは Redis の規則に当たらない（名前の解決を確かめる）
 */
class Redis
{
    public function name(): string
    {
        return 'not redis';
    }
}
