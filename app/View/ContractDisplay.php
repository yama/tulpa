<?php

namespace App\View;

use App\Enums\ContractPartyType;
use App\Models\Contract;
use App\Models\Engineer;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use LogicException;

/**
 * 契約の画面に出す値（ExecPlan 011 U4）。日付・金額・精算幅・支払いサイトの表記と、選択欄の選択肢を返す
 */
final class ContractDisplay
{
    /**
     * 当事者の組み合わせの選択肢（値 => 表記。ContractPartyType の並び順）
     *
     * @return array<string, string>
     */
    public static function partyTypeOptions(): array
    {
        $options = [];
        foreach (ContractPartyType::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }

    /**
     * エンジニアの選択肢（id => 「氏名（メールアドレス）」。同じ氏名の人を見分けられるようにメールアドレスを添える）
     *
     * @param  Collection<int, Engineer>  $engineers  user（name・email）を読み込んだもの
     * @return array<int, string>
     */
    public static function engineerOptions(Collection $engineers): array
    {
        $options = [];
        foreach ($engineers as $engineer) {
            // users への外部キーがあるので、読み込んだ user は必ずある
            $user = $engineer->user ?? throw new LogicException("エンジニア {$engineer->id} のユーザーが無い");
            $options[$engineer->id] = $user->name.'（'.$user->email.'）';
        }

        return $options;
    }

    /**
     * 日付の表記（例: 2027年4月1日）
     */
    public static function date(CarbonInterface $date): string
    {
        return $date->format('Y年n月j日');
    }

    /**
     * 期間の表記（開始日〜終了日）
     */
    public static function period(Contract $contract): string
    {
        return self::date($contract->start_date).'〜'.self::date($contract->end_date);
    }

    /**
     * 単価の表記（月額・税抜の円。項目名の側に「月額・税抜」を出す）
     */
    public static function rate(Contract $contract): string
    {
        return number_format($contract->rate).'円';
    }

    /**
     * 精算幅の表記。無い契約は固定の月額（project-contract-lifecycle.md「4.4」）
     */
    public static function settlement(Contract $contract): string
    {
        if ($contract->settlement_min === null || $contract->settlement_max === null) {
            return 'なし（固定の月額）';
        }

        return $contract->settlement_min.'〜'.$contract->settlement_max.'時間';
    }

    /**
     * 支払いサイトの表記（月末締めの日数。0 は月末払い。project-contract-lifecycle.md「4.4」）
     */
    public static function paymentTerms(Contract $contract): string
    {
        return $contract->payment_terms_days.'日（月末締め'.($contract->payment_terms_days === 0 ? '・月末払い）' : '）');
    }
}
