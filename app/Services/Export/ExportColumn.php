<?php

namespace App\Services\Export;

use Closure;
use LogicException;

/**
 * 書き出しの CSV の1列（ExecPlan 042。access-control-and-roles.md「6.23」）。見出しと、値の元になる DB の列と、書き方を持つ。
 *
 * 何も指定しなければ、表計算ソフトの式として動かない形で書く（CsvWriter）。数・日付・時刻・決まった語の列だけが、その守りを外す
 */
final readonly class ExportColumn
{
    /**
     * @param  non-empty-list<string>  $sources  「表.列」。1つ目が値で、2つ目からは書き方を決めるのに使う
     * @param  (Closure(array<string, string|null>): (string|null))|null  $format  「表.列」 => 値 を受け取る。null なら1つ目の値のまま
     * @param  bool  $isFormulaSafe  式になりうる値が入らないと、型で言える列か
     */
    public function __construct(
        public string $heading,
        public array $sources,
        private ?Closure $format = null,
        public bool $isFormulaSafe = false,
    ) {}

    /**
     * 人が入れた文字の列
     */
    public static function text(string $heading, string $source): self
    {
        return new self($heading, [$source]);
    }

    /**
     * 整数の列。$isShown を渡すと、false を返す行を空にする
     *
     * @param  list<string>  $others  $isShown が見る「表.列」
     * @param  (Closure(array<string, string|null>): bool)|null  $isShown
     */
    public static function number(string $heading, string $source, array $others = [], ?Closure $isShown = null): self
    {
        return new self($heading, [$source, ...$others], function (array $row) use ($source, $isShown): ?string {
            $value = $row[$source];
            if ($value === null || ($isShown !== null && ! $isShown($row))) {
                return null;
            }

            return preg_match('/\A-?\d+\z/', $value) === 1 ? $value : throw new LogicException("整数でない値が入っている: {$source}");
        }, isFormulaSafe: true);
    }

    /**
     * 日付（2027-02-12）か日時（2027-02-12 10:00:00。日本時間）の列。DB の書き方のまま出す
     */
    public static function date(string $heading, string $source): self
    {
        return new self($heading, [$source], isFormulaSafe: true);
    }

    /**
     * 対象月の列（2027-02）。画面の URL と同じ書き方
     */
    public static function month(string $heading, string $source): self
    {
        return new self($heading, [$source], fn (array $row): string => substr((string) $row[$source], 0, 7), isFormulaSafe: true);
    }

    /**
     * 時刻の列（09:00）。秒はいつも 00 なので出さない
     */
    public static function time(string $heading, string $source): self
    {
        return new self($heading, [$source], fn (array $row): string => substr((string) $row[$source], 0, 5), isFormulaSafe: true);
    }

    /**
     * 決まった語だけが入る列（状態など）。$word は、コードに書いた語だけを返す
     *
     * @param  non-empty-list<string>  $sources
     * @param  Closure(array<string, string|null>): (string|null)  $word
     */
    public static function word(string $heading, array $sources, Closure $word): self
    {
        return new self($heading, $sources, $word, isFormulaSafe: true);
    }

    /**
     * @param  array<string, string|null>  $row  「表.列」 => 値
     */
    public function value(array $row): string
    {
        return ($this->format === null ? $row[$this->sources[0]] : ($this->format)($row)) ?? '';
    }
}
