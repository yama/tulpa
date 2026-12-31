<?php

namespace Tests\Support;

use Symfony\Component\Process\Process;

/**
 * 別の人の要求の代わりに動かす、別のプロセス（tests/Fixtures/supplement-link/process.php）。同じ DB の別の接続になり、行のロックを本当に待つ
 */
final class SupplementLinkProcess
{
    private function __construct(private readonly Process $process) {}

    /**
     * @param  array{token?: string, content?: string, lead?: int, stamp?: string, supplement?: int, actor?: int}  $input
     */
    public static function start(string $action, array $input): self
    {
        $default = config()->string('database.default');
        $process = new Process([PHP_BINARY, base_path('tests/Fixtures/supplement-link/process.php')], base_path(), ['APP_ENV' => 'testing']);
        $process->setInput(json_encode([
            // このテストの設定（つなぐ DB・会社名など）をそのまま渡す
            'config' => [
                'database.default' => $default,
                "database.connections.{$default}" => config("database.connections.{$default}"),
                'engineer_registration' => config('engineer_registration'),
                'session.driver' => 'array',
                'cache.default' => 'array',
                'logging.default' => 'null',
            ],
            'action' => $action, 'token' => '', 'content' => '', 'lead' => 0, 'stamp' => '', 'supplement' => 0, 'actor' => 0, ...$input,
        ], JSON_THROW_ON_ERROR));
        $process->setTimeout(60);
        $process->start();

        return new self($process);
    }

    /**
     * 見込みの行をロックしにいって、待たされているか（待たずに終わったら false）
     */
    public function isBlocked(): bool
    {
        $this->process->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'LOCKING') || str_contains($output, 'DONE'));
        // ロックしにいってから、待たされていなければ終わっているはずの時間
        usleep(700_000);

        return $this->process->isRunning() && ! str_contains($this->process->getOutput(), 'DONE');
    }

    /**
     * 終わりまで待った結果（送ったときは応答の状態コード、出した・出し直したときは元の値か refused、取り消したときは cancelled か gone、本文を消したときは erased・already・registered・missing、ほかは registered・deleted）
     */
    public function result(): string
    {
        $this->process->wait();

        return preg_match('/^DONE (\w+)$/m', $this->process->getOutput(), $matches) === 1 ? $matches[1] : '結果なし: '.$this->process->getOutput().$this->process->getErrorOutput();
    }
}
