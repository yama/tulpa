<?php

namespace Tests\Support;

/**
 * デモ中かを見る問い合わせ（ExecPlan 040）。問い合わせの数や並びを固定したテストが、数える前に除くのに使う。除きすぎないよう、文の全部で比べる
 */
final class DemoQuery
{
    private const SQL = 'select exists(select * from `demo_runs`) as `exists`';

    public static function matches(string $sql): bool
    {
        return $sql === self::SQL;
    }
}
