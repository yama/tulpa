<?php

namespace App\Services\Demo;

use Carbon\CarbonImmutable;

/**
 * サンプルの日付を、始めた日から決める（ExecPlan 040 U1）。月は、始めた月を 0 とし、前の月を負の数で数える。
 * 月の計算は、いつも月の1日から行う（31日や2月29日に始めても、月が飛ばないように）
 */
final readonly class SampleCalendar
{
    public CarbonImmutable $today;

    public function __construct(CarbonImmutable $now)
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
     * 行の作成日時。$day か、始めた日の $daysAgo 日前（1以上）の早いほうの、$hour 時。これから始まる契約の行も、始めた時刻より前に作ったことにする。
     * 始めた時刻は使わない（同じ日なら、いつ始めても同じ中身になるように）
     *
     * @param  positive-int  $daysAgo
     */
    public function recordedAt(CarbonImmutable $day, int $hour, int $daysAgo): string
    {
        return $day->min($this->today->subDays($daysAgo))->setTime($hour, 0)->toDateTimeString();
    }
}
