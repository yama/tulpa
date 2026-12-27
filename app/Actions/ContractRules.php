<?php

namespace App\Actions;

use App\Enums\ContractPartyType;
use App\Enums\WorkReportStatus;
use App\Exceptions\ContractRuleViolationException;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\WorkReport;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * 契約の4つの操作（RegisterContract・ChangeContractTerms・EndContractEarly・CorrectContract）が共通で使う規則の検査とロック
 * （project-contract-lifecycle.md「4.3」「4.4」）。規則に反したら ContractRuleViolationException を投げる。
 *
 * 同時に来た操作が検査を両方すり抜けないよう、同じエンジニアの契約の操作はエンジニアの行を lockForUpdate() してから
 * 契約を読む（ExecPlan 010 の Decision Log）。ロックは、どの操作も「エンジニアの行（開始前の修正でエンジニアを替えるときは2人を id の小さい順に） → 契約の行（主キーで1件）」の順で取り、
 * 契約の範囲の読み取りはロックを取らない読み取りにする（範囲のロックは、別のエンジニアの挿入と互いの隙間のロックを待ち合い、
 * デッドロックを生みうるため）。ロックを取らない読み取りが最新の行を見るのは、操作のトランザクションが外側の
 * トランザクションの中で既に読み取りをしていない（REPEATABLE READ の読み取りの時点がロックの前に決まっていない）ときだけ。
 * 操作は外側のトランザクションの中から呼ばない
 */
final class ContractRules
{
    /**
     * 読み込んだ後に、別の操作が契約のエンジニアを替えていたときの文（画面を開き直して、今の内容から操作し直す）
     */
    public const ENGINEER_CHANGED = '契約を開いた後に、別の操作で契約のエンジニアが変わりました。画面を開き直して、今の内容を確かめてからやり直してください。';

    /**
     * 日付を、時刻を持たない変わらない日付にする（Contract の date のキャストは変わる Carbon なので、計算で元の値を書き換えない）
     */
    public static function date(CarbonInterface $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date->toDateString());
    }

    /**
     * 終了日は開始日以降（4.3。無期限の契約は持たないので、終了日は必須）
     */
    public static function assertPeriod(CarbonImmutable $start, CarbonImmutable $end): void
    {
        if ($end->lt($start)) {
            throw new ContractRuleViolationException('終了日が開始日より前です。終了日は開始日以降の日にしてください。');
        }
    }

    /**
     * 条件の値（4.4）を確かめてから契約に入れる（保存はしない。Contract は一括代入できる列を持たないので、1つずつ入れる）。
     * 単価は1円以上、精算幅は両方あるか両方無く、0時間以上で下限は上限以下、支払いサイトは0日以上
     */
    public static function applyTerms(Contract $contract, ContractTerms $terms): void
    {
        $rate = $terms->rate;
        $min = $terms->settlementMin;
        $max = $terms->settlementMax;
        $paymentTermsDays = $terms->paymentTermsDays;

        if ($rate < 1) {
            throw new ContractRuleViolationException('単価は1円以上にしてください。');
        }

        if ($paymentTermsDays < 0) {
            throw new ContractRuleViolationException('支払いサイトは0日以上にしてください。');
        }

        if ($min === null || $max === null) {
            if ($min !== $max) {
                throw new ContractRuleViolationException('精算幅は、下限と上限の両方を入れるか、両方とも空にしてください。');
            }

            // 精算幅の無い固定の月額
            $contract->settlement_min = null;
            $contract->settlement_max = null;
        } else {
            if ($min < 0 || $max < 0) {
                throw new ContractRuleViolationException('精算幅は0時間以上にしてください。');
            }

            if ($min > $max) {
                throw new ContractRuleViolationException('精算幅の下限は上限以下にしてください。');
            }

            $contract->settlement_min = $min;
            $contract->settlement_max = $max;
        }

        $contract->rate = $rate;
        $contract->payment_terms_days = $paymentTermsDays;
    }

    /**
     * 日付を契約の日付の属性の型（Contract の date のキャスト）にする
     */
    public static function attribute(CarbonImmutable $date): Carbon
    {
        return Carbon::instance($date);
    }

    /**
     * エンジニアの行をロックする（トランザクションの中で呼ぶ。同じエンジニアの契約の操作を1つずつ通す）
     */
    public static function lockEngineer(int $engineerId): void
    {
        Engineer::query()->whereKey($engineerId)->lockForUpdate()->firstOrFail();
    }

    /**
     * 渡された契約を、エンジニアの行をロックしてから読み直す（トランザクションの中で呼ぶ。渡された値は古いことがある）。
     *
     * ロックするのは渡された契約のエンジニアと、$alsoLockEngineerId（開始前の修正で替える先のエンジニア）。2人なら id の小さい順に
     * ロックする（2つの操作が逆の順でロックして待ち合わないように）。読み直した契約のエンジニアが、ロックしたエンジニア
     * （渡された契約のエンジニア）と違えば、別の操作が先にエンジニアを替えている。そのエンジニアの行はロックしていないので、
     * 何も変えずに拒否する（ExecPlan 011 の Decision Log）
     */
    public static function lockAndReload(Contract $contract, ?int $alsoLockEngineerId = null): Contract
    {
        $lockedEngineerId = $contract->engineer_id;
        $engineerIds = array_unique([$lockedEngineerId, $alsoLockEngineerId ?? $lockedEngineerId]);
        sort($engineerIds);
        foreach ($engineerIds as $engineerId) {
            self::lockEngineer($engineerId);
        }

        $current = Contract::query()->whereKey($contract->id)->lockForUpdate()->firstOrFail();

        if ($current->engineer_id !== $lockedEngineerId) {
            throw new ContractRuleViolationException(self::ENGINEER_CHANGED);
        }

        return $current;
    }

    /**
     * 契約を $lastUnchangedDay の翌日から変えても、確認済みの月に掛からないか確かめる（4.3。途中終了では新しい終了日、条件の変更では
     * 新しい条件の開始日の前日を渡す）。掛かるのは、月の末日が $lastUnchangedDay より後の月。提出済みと差戻しの月は止めない。
     * 拒否の文には、掛かる月をすべて挙げる（差し戻すたびに別の月で止まらないように）。
     * 確認と並行しても漏れないよう、エンジニアの行をロックした後に呼ぶ（ExecPlan 017 U4）
     */
    public static function assertNoConfirmedMonthAfter(Contract $contract, CarbonImmutable $lastUnchangedDay): void
    {
        $months = [];
        $reports = WorkReport::query()
            ->where('contract_id', $contract->id)
            ->where('status', WorkReportStatus::Confirmed)
            ->where('target_month', '>=', $lastUnchangedDay->addDay()->startOfMonth()->toDateString())
            ->orderBy('target_month')
            ->get(['id', 'target_month']);
        foreach ($reports as $report) {
            $months[] = self::date($report->target_month);
        }

        if ($months !== []) {
            $last = $months[count($months) - 1];
            $these = count($months) === 1 ? 'この' : 'これらの';

            throw new ContractRuleViolationException(
                'この契約の'.self::monthList($months)."の稼働報告は確認済みなので、{$last->endOfMonth()->format('Y年n月j日')}までの契約の期間と条件は変えられません。変えるには、先に{$these}稼働報告を差し戻してください。",
            );
        }
    }

    /**
     * 月を並べた表記。続く月は、数が多くても長くならないよう「2027年1月〜2027年3月」とまとめる（間の空いた月は「、」で分ける）
     *
     * @param  non-empty-list<CarbonImmutable>  $months  月の1日。古い順で、重ならない
     */
    private static function monthList(array $months): string
    {
        $ranges = [];
        foreach ($months as $month) {
            $last = array_key_last($ranges);
            if ($last !== null && $ranges[$last][1]->addMonth()->equalTo($month)) {
                $ranges[$last][1] = $month;
            } else {
                $ranges[] = [$month, $month];
            }
        }

        return implode('、', array_map(
            fn (array $range): string => implode('〜', array_unique([$range[0]->format('Y年n月'), $range[1]->format('Y年n月')])),
            $ranges,
        ));
    }

    /**
     * 同じ組み合わせ（案件・エンジニア・当事者の組み合わせ）のほかの契約と、期間が重ならず、同じ暦月に掛からない（4.3）。
     * 前後どちらの契約に対しても確かめる。$exceptId は条件の変更で閉じる旧契約（閉じた後は新しい期間の前の月で終わる）と、
     * 開始前の修正で直す契約自身
     */
    public static function assertNoConflict(
        int $projectId,
        int $engineerId,
        ContractPartyType $partyType,
        CarbonImmutable $start,
        CarbonImmutable $end,
        ?int $exceptId,
    ): void {
        $others = Contract::query()
            ->where('project_id', $projectId)
            ->where('engineer_id', $engineerId)
            ->where('contract_party_type', $partyType)
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->get();

        foreach ($others as $other) {
            $otherStart = self::date($other->start_date);
            $otherEnd = self::date($other->end_date);

            if ($otherStart->lte($end) && $start->lte($otherEnd)) {
                throw new ContractRuleViolationException('同じ案件・エンジニア・当事者の組み合わせで、期間の重なる契約があります。');
            }
        }

        foreach ($others as $other) {
            $otherStart = self::date($other->start_date);
            $otherEnd = self::date($other->end_date);

            if ($otherStart->startOfMonth()->lte($end->endOfMonth()) && $start->startOfMonth()->lte($otherEnd->endOfMonth())) {
                throw new ContractRuleViolationException(
                    '同じ案件・エンジニア・当事者の組み合わせの別の契約と、同じ月に掛かります。1つの月に掛けられる契約は、組み合わせごとに1つです。',
                );
            }
        }
    }
}
