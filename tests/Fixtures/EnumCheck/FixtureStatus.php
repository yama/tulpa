<?php

namespace Tests\Fixtures\EnumCheck;

/**
 * Enum の CHECK 制約の品質ゲートのテスト（tests/Feature/EnumCheckGateTest.php）が使う、対象にできる文字列の Enum
 */
enum FixtureStatus: string
{
    case First = 'first';
    case Second = 'second';
    case Third = 'third';
}
