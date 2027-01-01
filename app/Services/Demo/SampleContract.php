<?php

namespace App\Services\Demo;

use App\Enums\ContractPartyType;
use Carbon\CarbonImmutable;

/**
 * サンプルの契約1件（ExecPlan 040 U1）。エンジニアと案件は、サンプルの中の番号（1から）で指す
 */
final readonly class SampleContract
{
    public function __construct(
        public int $engineer,
        public int $project,
        public ContractPartyType $party,
        public CarbonImmutable $start,
        public CarbonImmutable $end,
        public int $rate,
        public ?int $settlementMin,
        public ?int $settlementMax,
        public int $paymentTermsDays,
        public string $createdAt,
    ) {}
}
