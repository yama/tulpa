<?php

namespace App\Services\Export;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * 書き出しの CSV の1種類（ExecPlan 042）。DB から読むのは、列（ExportColumn）が元にする列だけ
 */
final readonly class ExportSheet
{
    /** 1回に読む行の数。メモリが、全部の行の数に比例しないようにする */
    private const CHUNK = 2000;

    /**
     * @param  string  $type  URL に入れる名前
     * @param  string  $label  画面とファイルの名前に出す名前
     * @param  string  $table  1行が CSV の1行になる表
     * @param  non-empty-list<ExportColumn>  $columns
     * @param  (Closure(Builder): Builder)|null  $join  名前を添えるための表をつなぐ。行が減らないよう、leftJoin だけを使う。増えない（1件だけに当たる）つなぎ方にする
     */
    public function __construct(
        public string $type,
        public string $label,
        private string $table,
        public array $columns,
        private ?Closure $join = null,
    ) {}

    /**
     * 画面に出す件数（CSV の行の数と同じ）
     */
    public function count(): int
    {
        return DB::table($this->table)->count();
    }

    /**
     * @return list<string> 元にする「表.列」
     */
    public function sources(): array
    {
        return array_values(array_unique(array_merge(...array_map(fn (ExportColumn $column): array => $column->sources, $this->columns))));
    }

    /**
     * 番号の順に、少しずつ読む。途中の更新が混ざらないよう、1つのトランザクションの中で呼ぶ（ExportData）
     *
     * 読む番号の範囲を先に決めてから、ほかの表をつなぐ。「次の2000件」を、つなぐ文の limit で読むと、つなぐ表の行が少ないときに、
     * DB が残りの全部の行をつないで並べ替えてから切り、件数の2乗で遅くなる（30万件で70秒かかった）
     *
     * @return iterable<int, array<string, string|null>> 「表.列」 => 値
     */
    public function rows(): iterable
    {
        $sources = $this->sources();
        $query = DB::table($this->table)->select(array_map(fn (string $source, int $index): string => "{$source} as value_{$index}", $sources, array_keys($sources)));
        if ($this->join !== null) {
            $query = ($this->join)($query);
        }
        $query->orderBy("{$this->table}.id");

        for ($after = 0; ($last = $this->lastIdAfter($after)) !== null; $after = $last) {
            foreach ($query->clone()->where("{$this->table}.id", '>', $after)->where("{$this->table}.id", '<=', $last)->get() as $row) {
                yield self::read($sources, (array) $row);
            }
        }
    }

    /**
     * $after の次から数えて CHUNK 件目の番号。足りなければ最後の番号で、もう無ければ null
     */
    private function lastIdAfter(int $after): ?int
    {
        $last = DB::query()->fromSub(DB::table($this->table)->select('id')->where('id', '>', $after)->orderBy('id')->limit(self::CHUNK), 'page')->max('id');

        return is_numeric($last) ? (int) $last : null;
    }

    /**
     * @param  list<string>  $sources
     * @param  array<mixed>  $row
     * @return array<string, string|null>
     */
    private static function read(array $sources, array $row): array
    {
        $values = [];
        foreach ($sources as $index => $source) {
            $value = $row["value_{$index}"];
            // DB の設定によって、数は整数でも文字列でも届く
            $values[$source] = match (true) {
                $value === null, is_string($value) => $value,
                is_int($value) => (string) $value,
                default => throw new LogicException("書き出せない型の値: {$source}"),
            };
        }

        return $values;
    }
}
