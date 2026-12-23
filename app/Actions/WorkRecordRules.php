<?php

namespace App\Actions;

use App\Exceptions\WorkRecordRuleViolationException;
use App\Models\Contract;
use App\Models\Engineer;
use Carbon\CarbonImmutable;

/**
 * 作業開始・作業終了の操作（StartWork・EndWork）が共通で使う、時刻の扱いとロック（ExecPlan 013 U2）
 *
 * - 日付と時刻は、呼ぶ側が受け付けた時点で1回だけ求めた $now から、日本時間（アプリの時間帯）で決める。秒は捨てて分にする
 * - ロックは契約の操作（ContractRules）と同じ順で、エンジニアの行を lockForUpdate() してから、契約と稼働記録を読む。
 *   契約と稼働記録の読み取りはロックを取らない読み取りにする。同じエンジニアの契約の操作も稼働記録の操作も同じ行のロックで
 *   1つずつ通るので、作業中の区間の有無（一意の制約で守れない）と契約の期間・エンジニアを、ロックの中で読んだ最新の値で判定できる。
 *   操作は外側のトランザクションの中から呼ばない（読み取りの時点がロックの前に決まらないように。ContractRules）
 */
final class WorkRecordRules
{
    /**
     * 本人の、エンジニアが当事者の組み合わせの契約でないときの文（画面は先に 404 にする。ここに来るのは、開いた後に別の操作で
     * 契約のエンジニアが替わったときなど）
     */
    public const NOT_OWN = 'この契約には、稼働記録を付けられません。ホームを開き直して、契約を確かめてください。';

    /**
     * $now を日本時間（アプリの時間帯）の日付と、秒を捨てた時刻（'H:i:00'）に分ける
     *
     * @return array{0: CarbonImmutable, 1: string}
     */
    public static function dayAndMinute(CarbonImmutable $now): array
    {
        $local = $now->setTimezone(date_default_timezone_get());

        return [$local->startOfDay(), $local->format('H:i:00')];
    }

    /**
     * エンジニアの行をロックしてから契約を読み直し、本人の、エンジニアが当事者の組み合わせの契約か確かめる（トランザクションの中で呼ぶ。
     * 渡された $contract は古いことがあり、id だけを使う）
     *
     * @throws WorkRecordRuleViolationException 本人の、エンジニアが当事者の組み合わせの契約でない
     */
    public static function lockAndLoadOwnContract(Engineer $engineer, Contract $contract): Contract
    {
        ContractRules::lockEngineer($engineer->id);

        $current = Contract::query()
            ->whereKey($contract->id)
            ->first(['id', 'engineer_id', 'contract_party_type', 'start_date', 'end_date']);

        if ($current === null || $current->engineer_id !== $engineer->id || ! $current->contract_party_type->hasEngineerAsParty()) {
            throw new WorkRecordRuleViolationException(self::NOT_OWN);
        }

        return $current;
    }
}
