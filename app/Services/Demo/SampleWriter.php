<?php

namespace App\Services\Demo;

use Illuminate\Support\Facades\DB;

/**
 * サンプルの行を、まとめて入れる（ExecPlan 040 U1）。1つの INSERT の大きさを、レンタルサーバーの DB の上限（max_allowed_packet と、
 * 1つの文に埋め込める値の数）よりずっと小さく保つ。入れた件数を、表ごとに数える
 */
final class SampleWriter
{
    private const MAX_ROWS = 500;

    /** 値の長さの合計の目安。1つの文の上限（256KB）の半分 */
    private const MAX_BYTES = 128 * 1024;

    /** 値1つごとに、文に足される長さの見積もり */
    private const BYTES_PER_VALUE = 4;

    /** @var array<string, int> */
    private array $counts = [];

    /**
     * 並びのとおりに入れる。どの行も、同じ列を同じ順に持つ
     *
     * @param  list<array<string, int|string|null>>  $rows
     */
    public function insert(string $table, array $rows): void
    {
        $chunk = [];
        $bytes = 0;
        foreach ($rows as $row) {
            $size = array_sum(array_map(fn (int|string|null $value): int => strlen((string) $value) + self::BYTES_PER_VALUE, $row));
            if ($chunk !== [] && (count($chunk) === self::MAX_ROWS || $bytes + $size > self::MAX_BYTES)) {
                DB::table($table)->insert($chunk);
                $chunk = [];
                $bytes = 0;
            }
            $chunk[] = $row;
            $bytes += $size;
        }
        if ($chunk !== []) {
            DB::table($table)->insert($chunk);
        }
        $this->counts[$table] = ($this->counts[$table] ?? 0) + count($rows);
    }

    /**
     * 入れた行の番号を、重ならない列の値から引く。番号は DB が決めるので（飛ぶこともある）、計算しない
     *
     * @return array<int|string, int>
     */
    public function ids(string $table, string $column): array
    {
        /** @var array<int|string, int> */
        return DB::table($table)->pluck('id', $column)->all();
    }

    /**
     * @return array<string, int> 表ごとの、入れた件数
     */
    public function counts(): array
    {
        return $this->counts;
    }
}
