<?php

namespace Tests\Fixtures\EnumCheck;

/**
 * 数として読むと同じになる値（'1' と '01'）を持つ Enum。値の並べ替えを文字列として比べることの確かめに使う
 * （既定の sort() は '1' と '01' を同じ順位にし、並びだけが違う制約を食い違いと誤報する）
 */
enum NumericLikeStatus: string
{
    case One = '1';
    case ZeroOne = '01';
    case Letter = 'a';
}
