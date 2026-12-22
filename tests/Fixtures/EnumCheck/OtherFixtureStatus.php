<?php

namespace Tests\Fixtures\EnumCheck;

/**
 * 品質ゲートのテストが、2つのモデルが同じ列を別の Enum で cast する食い違いに使う Enum
 */
enum OtherFixtureStatus: string
{
    case First = 'first';
}
