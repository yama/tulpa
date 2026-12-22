<?php

namespace Tests\Fixtures\EnumCheck;

/**
 * 品質ゲートが対象を決められない（種類 4）値を持たない Enum
 */
enum PureStatus
{
    case First;
    case Second;
}
