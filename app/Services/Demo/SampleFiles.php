<?php

namespace App\Services\Demo;

use App\Actions\StoredFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * デモを始めるときに置いたファイル（ExecPlan 040 U3）。始められなかったら、置いた分をここから消す（StartDemo）。
 * 名前は乱数にする。前から残るファイルに、重ねて書かないように
 */
final class SampleFiles
{
    /** @var list<array{string, string}> ディスクと場所 */
    private array $placed = [];

    /**
     * ファイルを置き、場所を返す
     *
     * @throws RuntimeException 置けなかった
     */
    public function place(string $disk, string $directory, string $extension, string $content): string
    {
        $path = $directory.'/'.Str::random(40).'.'.$extension;
        // 書きかけも消せるよう、書く前に覚える
        $this->placed[] = [$disk, $path];
        if (StoredFile::put($disk, $path, $content) !== strlen($content)) {
            throw new RuntimeException('サンプルのファイルを置けない');
        }

        return $path;
    }

    /**
     * 置いた分を消す。別の失敗の後始末で呼ぶので、例外は投げない。消せなければ、場所をログに残す（どこからも指されず、公開もされない）
     */
    public function discard(): void
    {
        $left = array_filter($this->placed, fn (array $file): bool => ! StoredFile::delete(...$file));
        if ($left !== []) {
            rescue(fn () => Log::error('始められなかったデモのファイルを消せなかった。消してよい', ['paths' => array_column($left, 1)]), report: false);
        }
        $this->placed = [];
    }

    /**
     * @return list<string> 置いたファイルの場所
     */
    public function paths(): array
    {
        return array_column($this->placed, 1);
    }
}
