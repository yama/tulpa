<?php

namespace Tests\Fixtures\EnumCheck;

/**
 * 品質ゲートが対象を決められない（種類 4）値が英小文字・数字・下線だけでない Enum
 */
enum MixedCaseStatus: string
{
    case First = 'first';
    case Second = 'Second';
}
