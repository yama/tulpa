<?php

namespace Tests\Fixtures\EnumCheck;

/**
 * 品質ゲートが対象を決められない（種類 4）値に引用符を含む Enum（SQL の文字列にそのまま書けない）
 */
enum QuotedStatus: string
{
    case First = "it's";
}
