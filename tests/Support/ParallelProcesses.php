<?php

namespace Tests\Support;

use RuntimeException;

/**
 * 同じ DB を使う、別々のプロセスで同時に動かす道具（ExecPlan 033 U2・U3）。動かすのは tests/Fixtures/registration/ の PHP（ほかの場所は、そこからの相対パスで渡す）で、標準入力の1行目に
 * 設定（JSON）を受け取り、「ready」と出して待ち、次の行で始め、結果を標準出力へ出す
 */
final class ParallelProcesses
{
    /**
     * @param  list<array{resource, array<int, resource>}>  $processes
     */
    private function __construct(private readonly array $processes) {}

    /**
     * 全部の用意ができてから、一斉に始める
     *
     * @param  list<array<string, mixed>>  $inputs  1つのプロセスに1つ
     * @param  array<string, mixed>  $config  DB のほかに替える設定
     * @param  list<string>  $options  PHP の起動の引数
     */
    public static function start(string $script, array $inputs, array $config = [], array $options = []): self
    {
        $name = config()->string('database.default');
        $config = ['database.default' => $name, "database.connections.{$name}" => config("database.connections.{$name}"), 'logging.default' => 'null', ...$config];
        $processes = [];
        foreach ($inputs as $input) {
            $process = proc_open([PHP_BINARY, ...$options, base_path("tests/Fixtures/registration/{$script}")], [['pipe', 'r'], ['pipe', 'w']], $pipes);
            if ($process === false) {
                throw new RuntimeException('プロセスを起動できない');
            }
            fwrite($pipes[0], json_encode([...$input, 'config' => $config], JSON_THROW_ON_ERROR)."\n");
            $processes[] = [$process, $pipes];
        }
        foreach ($processes as [, $pipes]) {
            $line = fgets($pipes[1]);
            if ($line !== "ready\n") {
                throw new RuntimeException('プロセスの用意ができない: '.$line.stream_get_contents($pipes[1]));
            }
        }
        foreach ($processes as [, $pipes]) {
            fwrite($pipes[0], "go\n");
        }

        return new self($processes);
    }

    /**
     * 全部が終わるのを待ち、それぞれの結果を返す。途中で落ちたものがあれば例外にする（結果の文字だけでは気づけないことがある）
     *
     * @return list<string>
     *
     * @throws RuntimeException 終了コードが 0 でない
     */
    public function finish(): array
    {
        $results = [];
        $failed = [];
        foreach ($this->processes as [$process, $pipes]) {
            $results[] = trim((string) stream_get_contents($pipes[1]));
            $code = proc_close($process);
            if ($code !== 0) {
                $failed[] = "終了コード {$code}: ".end($results);
            }
        }
        if ($failed !== []) {
            throw new RuntimeException('別のプロセスが失敗した: '.implode(' / ', $failed));
        }

        return $results;
    }
}
