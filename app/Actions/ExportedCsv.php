<?php

namespace App\Actions;

/**
 * 書き終えた CSV（ExportData）。$stream は、閉じるとファイルごと消える
 */
final readonly class ExportedCsv
{
    /**
     * @param  resource  $stream  先頭に戻してある
     * @param  string  $fallbackName  全角の名前を読めない古い環境に渡す名前（半角だけ）
     */
    public function __construct(
        public mixed $stream,
        public int $bytes,
        public string $name,
        public string $fallbackName,
    ) {}
}
