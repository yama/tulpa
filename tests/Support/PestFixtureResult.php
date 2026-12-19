<?php

namespace Tests\Support;

/**
 * PestFixture::run の結果（終了コードと標準出力・標準エラー）
 */
final readonly class PestFixtureResult
{
    public function __construct(
        private int $exitCode,
        private string $output,
        private string $errorOutput,
    ) {}

    public function exitCode(): int
    {
        return $this->exitCode;
    }

    public function output(): string
    {
        return $this->output;
    }

    public function errorOutput(): string
    {
        return $this->errorOutput;
    }
}
