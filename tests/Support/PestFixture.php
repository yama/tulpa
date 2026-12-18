<?php

namespace Tests\Support;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;

/**
 * tests/Fixtures/ のテストファイルを、本番と同じ phpunit.xml で別プロセスの Pest として実行する。
 *
 * 「失敗すること」を確かめるフィクスチャ（スキップなど）を、既定の実行（Unit と Feature）に混ぜずに走らせるため。
 */
final class PestFixture
{
    /**
     * @param  array<string, string>  $env  フィクスチャへ渡す環境変数（PAO_DISABLE は常に 1）
     */
    public static function run(string $relativePath, array $env = []): ProcessResult
    {
        return Process::path(base_path())
            ->timeout(120)
            ->env([...$env, 'PAO_DISABLE' => '1'])
            ->run([
                PHP_BINARY,
                'vendor/bin/pest',
                '--configuration=phpunit.xml',
                '--colors=never',
                $relativePath,
            ]);
    }
}
