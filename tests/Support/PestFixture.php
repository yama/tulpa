<?php

namespace Tests\Support;

use Symfony\Component\Process\Process;

/**
 * tests/Fixtures/ のテストファイルを、本番と同じ phpunit.xml で別プロセスの Pest として実行する。
 *
 * 「失敗すること」を確かめるフィクスチャ（スキップなど）を、既定の実行（Unit と Feature）に混ぜずに走らせるため。
 * Laravel のアプリを起動しない Arch のテストからも使うので、Laravel のファサードやヘルパーを使わない（Symfony の Process と
 * リポジトリのルートを直接使う）。環境変数は今のプロセスのものを引き継ぎ、$env と PAO_DISABLE=1 を足す。
 */
final class PestFixture
{
    /**
     * @param  array<string, string>  $env  フィクスチャへ渡す環境変数（PAO_DISABLE は常に 1）
     */
    public static function run(string $relativePath, array $env = []): PestFixtureResult
    {
        $process = new Process(
            [PHP_BINARY, 'vendor/bin/pest', '--configuration=phpunit.xml', '--colors=never', $relativePath],
            RepositoryFiles::root(),
            [...$env, 'PAO_DISABLE' => '1'],
            null,
            120,
        );
        $process->run();

        $exitCode = $process->getExitCode();
        if ($exitCode === null) {
            throw new \RuntimeException("{$relativePath} の終了コードを取れない");
        }

        return new PestFixtureResult($exitCode, $process->getOutput(), $process->getErrorOutput());
    }
}
