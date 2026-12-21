<?php

namespace App\Actions;

/**
 * 契約の条件の値（project-contract-lifecycle.md「4.4」）。値の規則は、契約に入れるときに ContractRules::applyTerms() が確かめる
 *
 * - rate: 単価（月額・税抜の円）
 * - settlementMin・settlementMax: 精算幅の下限と上限（時間）。両方とも null なら固定の月額
 * - paymentTermsDays: 支払いサイト（月末締めの日数。0 は月末払い）
 */
final readonly class ContractTerms
{
    public function __construct(
        public int $rate,
        public ?int $settlementMin,
        public ?int $settlementMax,
        public int $paymentTermsDays,
    ) {}

}
