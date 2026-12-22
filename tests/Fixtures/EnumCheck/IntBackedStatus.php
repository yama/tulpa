<?php

namespace Tests\Fixtures\EnumCheck;

/**
 * 品質ゲートが対象を決められない（種類 4）int の BackedEnum
 */
enum IntBackedStatus: int
{
    case First = 1;
    case Second = 2;
}
