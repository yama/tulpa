<?php

namespace App\Services\Demo;

use App\Enums\ContractPartyType;
use App\Models\Contract;
use Carbon\CarbonImmutable;

/**
 * サンプルの契約（ExecPlan 040 U1）。規則は project-contract-lifecycle.md「4.3」「4.4」。エンジニア側42件（うち直接契約4件）とクライアント側22件。
 *
 * - 始めた月の12か月前より前には始めない（稼働記録を、契約の期間の全部に入れられるように）
 * - 始めた日から30日以内に終わるのは、ENDING_SOON の4件だけ。ほかの今の契約は、2か月後の末日か、それより後に終わる（翌月の末日は、
 *   始める日によって30日以内に入る）
 */
final class SampleContracts
{
    /** いちばん早い契約が始まる月 */
    public const EARLIEST_MONTH = -12;

    /** エンジニア側と、エージェント - クライアント間の両方の契約を持つ */
    private const BOTH = 'both';

    /** エージェント - エンジニア間だけ */
    private const AGENT = 'agent';

    /** クライアント - エンジニア間の直接契約だけ */
    private const DIRECT = 'direct';

    /** エンジニアの番号・案件の番号・始める月・終える月（始めた月を 0 とする）・組み合わせ */
    private const ASSIGNMENTS = [
        // 稼働中の26人の、今の契約
        [1, 1, -12, 5, self::BOTH], [2, 2, -12, 5, self::BOTH], [3, 3, -7, 4, self::BOTH], [4, 4, -5, 6, self::BOTH], [5, 2, -9, 2, self::BOTH],
        [6, 7, -11, 6, self::BOTH], [7, 9, -11, 0, self::BOTH], [8, 10, -6, 5, self::BOTH], [9, 12, -10, 7, self::DIRECT], [10, 13, -8, 3, self::BOTH],
        [11, 15, -12, 5, self::BOTH], [12, 16, -7, 4, self::BOTH], [13, 17, -4, 7, self::DIRECT], [14, 18, -10, 0, self::BOTH], [15, 19, -9, 2, self::BOTH],
        [16, 21, -12, 11, self::BOTH], [17, 22, -3, 2, self::BOTH], [18, 23, -11, 6, self::DIRECT], [19, 25, -8, 3, self::BOTH], [20, 27, -5, 6, self::AGENT],
        [21, 28, -10, 7, self::AGENT], [22, 29, -12, 5, self::AGENT], [23, 31, -6, 5, self::DIRECT], [24, 33, -1, 4, self::AGENT], [25, 35, -9, 2, self::AGENT],
        [26, 36, -2, 3, self::AGENT],
        // 並行する2つ目の契約
        [1, 6, -6, 5, self::AGENT], [10, 37, -4, 7, self::AGENT], [15, 39, -3, 2, self::AGENT],
        // 今の案件の前に入っていた案件
        [3, 5, -12, -8, self::AGENT], [8, 8, -11, -8, self::AGENT], [20, 14, -9, -7, self::AGENT],
        // 来月から
        [27, 11, 1, 12, self::BOTH], [28, 24, 1, 6, self::BOTH],
        // 契約が終わった人
        [29, 20, -12, -5, self::BOTH], [30, 26, -10, -3, self::BOTH], [31, 30, -9, -4, self::AGENT], [32, 34, -8, -2, self::AGENT],
    ];

    /** 条件を変えた月（エンジニアの番号 => 新しい条件が始まる月と、クライアント側も変えたか）。エンジニアの最初の割り当てに掛かる */
    private const TERM_CHANGES = [2 => [-6, true], 6 => [-5, true], 11 => [-3, false], 16 => [-6, false]];

    /** 30日以内に終わる契約（エンジニアの番号 => 始めた日から何日後か） */
    private const ENDING_SOON = [7 => 12, 14 => 25];

    /** 月の途中から入った人（エンジニアの番号 => 日） */
    private const STARTS_ON_DAY = [17 => 16];

    /** 月の途中で終わった人（エンジニアの番号 => 日） */
    private const ENDS_ON_DAY = [31 => 20];

    /** 精算幅の無い、固定の月額の契約（エンジニアの番号と案件の番号） */
    private const FIXED_FEE = [[1, 6], [12, 16]];

    private const CLIENT_PAYMENT_TERMS = [30, 45, 60];

    private const ENGINEER_PAYMENT_TERMS = 30;

    /**
     * 契約を、エンジニアの番号の順に組み立てる（まだ入れない）
     *
     * @return list<SampleContract>
     */
    public static function plan(SampleCalendar $calendar): array
    {
        $contracts = [];
        $changed = [];
        foreach (self::ASSIGNMENTS as [$engineer, $project, $from, $to, $parties]) {
            $start = $calendar->firstDay($from)->addDays((self::STARTS_ON_DAY[$engineer] ?? 1) - 1);
            $end = match (true) {
                isset(self::ENDING_SOON[$engineer]) => $calendar->today->addDays(self::ENDING_SOON[$engineer]),
                isset(self::ENDS_ON_DAY[$engineer]) => $calendar->firstDay($to)->addDays(self::ENDS_ON_DAY[$engineer] - 1),
                default => $calendar->lastDay($to),
            };
            [$changeMonth, $isClientChanged] = isset($changed[$engineer]) ? [null, false] : self::TERM_CHANGES[$engineer] ?? [null, false];
            $changed[$engineer] = true;
            $changeDay = $changeMonth === null ? null : $calendar->firstDay($changeMonth);

            $engineerParty = $parties === self::DIRECT ? ContractPartyType::ClientEngineerDirect : ContractPartyType::AgentEngineer;
            array_push($contracts, ...self::withHistory($calendar, $engineer, $project, $engineerParty, $start, $end, $changeDay));
            if ($parties === self::BOTH) {
                array_push($contracts, ...self::withHistory($calendar, $engineer, $project, ContractPartyType::AgentClient, $start, $end, $isClientChanged ? $changeDay : null));
            }
        }

        return $contracts;
    }

    /**
     * エンジニアの、最初の契約が始まる日（契約の無い人は null）
     *
     * @param  list<SampleContract>  $plan
     */
    public static function firstStart(array $plan, ?int $engineer = null, ?int $project = null): ?CarbonImmutable
    {
        $starts = array_map(
            fn (SampleContract $contract): CarbonImmutable => $contract->start,
            array_filter($plan, fn (SampleContract $contract): bool => ($engineer === null || $contract->engineer === $engineer) && ($project === null || $contract->project === $project)),
        );

        return $starts === [] ? null : min($starts);
    }

    /**
     * @param  list<SampleContract>  $plan
     * @param  array<int, int>  $engineerIds  エンジニアの番号 => engineers の id
     * @param  array<int, int>  $projectIds  案件の番号 => projects の id
     * @return array<string, int> SampleContract::key() => contracts の id
     */
    public static function insert(SampleWriter $writer, array $plan, array $engineerIds, array $projectIds): array
    {
        $writer->insert('contracts', array_map(fn (SampleContract $contract): array => [
            'project_id' => $projectIds[$contract->project],
            'engineer_id' => $engineerIds[$contract->engineer],
            'contract_party_type' => $contract->party->value,
            'start_date' => $contract->start->toDateString(),
            'end_date' => $contract->end->toDateString(),
            'rate' => $contract->rate,
            'settlement_min' => $contract->settlementMin,
            'settlement_max' => $contract->settlementMax,
            'payment_terms_days' => $contract->paymentTermsDays,
            'created_at' => $contract->createdAt,
            'updated_at' => $contract->createdAt,
        ], $plan));

        $stored = [];
        foreach (Contract::query()->get(['id', 'engineer_id', 'project_id', 'contract_party_type', 'start_date']) as $contract) {
            $stored["{$contract->engineer_id}-{$contract->project_id}-{$contract->contract_party_type->value}-{$contract->start_date->toDateString()}"] = $contract->id;
        }
        $ids = [];
        foreach ($plan as $contract) {
            $ids[$contract->key()] = $stored["{$engineerIds[$contract->engineer]}-{$projectIds[$contract->project]}-{$contract->party->value}-{$contract->start->toDateString()}"];
        }

        return $ids;
    }

    /**
     * 1つの組み合わせの契約。途中で条件を変えていれば、前の条件の契約（前の月の末日まで）と、新しい条件の契約の2件
     *
     * @return list<SampleContract>
     */
    private static function withHistory(SampleCalendar $calendar, int $engineer, int $project, ContractPartyType $party, CarbonImmutable $start, CarbonImmutable $end, ?CarbonImmutable $changeDay): array
    {
        $rate = self::rate($project, $party);
        if ($changeDay === null) {
            return [self::contract($calendar, $engineer, $project, $party, $start, $end, $rate)];
        }

        return [
            self::contract($calendar, $engineer, $project, $party, $start, $changeDay->subDay(), $rate - 30000),
            self::contract($calendar, $engineer, $project, $party, $changeDay, $end, $rate),
        ];
    }

    private static function contract(SampleCalendar $calendar, int $engineer, int $project, ContractPartyType $party, CarbonImmutable $start, CarbonImmutable $end, int $rate): SampleContract
    {
        $utilization = SampleClients::utilization($project);
        $isFixedFee = in_array([$engineer, $project], self::FIXED_FEE, true);

        return new SampleContract(
            $engineer, $project, $party, $start, $end, $rate,
            settlementMin: $isFixedFee ? null : intdiv(140 * $utilization, 100),
            settlementMax: $isFixedFee ? null : intdiv(180 * $utilization, 100),
            paymentTermsDays: $party === ContractPartyType::AgentClient ? self::CLIENT_PAYMENT_TERMS[$project % 3] : self::ENGINEER_PAYMENT_TERMS,
            createdAt: $calendar->recordedAt($start->subDays(10), 11, daysAgo: 3),
        );
    }

    /**
     * 月額（円）。クライアント側は案件の単価の上限、エンジニア側はそれより低く、1万円の単位にする
     */
    private static function rate(int $project, ContractPartyType $party): int
    {
        $max = SampleClients::maximumRate($project);

        return match ($party) {
            ContractPartyType::AgentClient => $max,
            ContractPartyType::AgentEngineer => intdiv($max * 88, 1000000) * 10000,
            ContractPartyType::ClientEngineerDirect => intdiv($max * 95, 1000000) * 10000,
        };
    }
}
