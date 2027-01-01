<?php

namespace App\Services\Demo;

use Carbon\CarbonImmutable;

/**
 * サンプルの日付を、始めた時刻から決める（ExecPlan 040 U1）。月は、始めた月を 0 とし、前の月を負の数で数える。
 * 月の計算は、いつも月の1日から行う（31日や2月29日に始めても、月が飛ばないように）
 */
final readonly class SampleCalendar
{
    public CarbonImmutable $today;

    public function __construct(public CarbonImmutable $now)
    {
        $this->today = $now->startOfDay();
    }

    /** $offset か月後の1日 */
    public function firstDay(int $offset): CarbonImmutable
    {
        return $this->today->startOfMonth()->addMonthsNoOverflow($offset);
    }

    /** $offset か月後の末日 */
    public function lastDay(int $offset): CarbonImmutable
    {
        return $this->firstDay($offset)->endOfMonth()->startOfDay();
    }

    /**
     * 行の作成日時。$day の $hour 時か、始めた時刻の $daysAgo 日前の、早いほう（これから始まる契約の行も、始めた時刻より前に作ったことにする）
     */
    public function recordedAt(CarbonImmutable $day, int $hour, int $daysAgo): string
    {
        return $day->setTime($hour, 0)->min($this->now->subDays($daysAgo))->toDateTimeString();
    }
}
