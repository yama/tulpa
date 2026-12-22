<?php

namespace App\View;

use App\Enums\ContractPartyType;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use LogicException;

/**
 * 契約の画面に出す値（ExecPlan 011 U4・U5・U6）。日付・金額・精算幅・支払いサイト・見出しの表記と、選択欄の選択肢を返す
 */
final class ContractDisplay
{
    /**
     * 契約の画面（詳細・条件の変更・途中終了・開始前の修正）の見出しと項目に出す関連を読み込む（出す列だけ）。渡した契約に読み込んで返す
     */
    public static function loadForScreen(Contract $contract): Contract
    {
        return $contract->load([
            'project' => fn ($query) => $query->select(['id', 'client_id', 'title']),
            'project.client' => fn ($query) => $query->select(['id', 'name']),
            'engineer' => fn ($query) => $query->select(['id', 'user_id']),
            'engineer.user' => fn ($query) => $query->select(['id', 'name']),
        ]);
    }

    /**
     * 契約の画面の見出し（「案件名の契約（エンジニアの氏名）」。loadForScreen() で読み込んだ契約）
     */
    public static function heading(Contract $contract): string
    {
        $project = $contract->project ?? throw new LogicException("契約 {$contract->id} の案件が無い");
        $user = $contract->engineer->user ?? throw new LogicException("契約 {$contract->id} のエンジニアのユーザーが無い");

        return $project->title.'の契約（'.$user->name.'）';
    }

    /**
     * エンジニア本人の契約の画面の見出し（「案件名の契約」。本人の画面なので氏名を添えない。project（title）を読み込んだ契約。ExecPlan 011 U8）
     */
    public static function projectHeading(Contract $contract): string
    {
        $project = $contract->project ?? throw new LogicException("契約 {$contract->id} の案件が無い");

        return $project->title.'の契約';
    }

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
     * 選択欄に出すエンジニア（登録と開始前の修正。user の氏名とメールアドレスだけを読み込む。id の順）
     *
     * @return Collection<int, Engineer>
     */
    public static function loadEngineersForOptions(): Collection
    {
        return Engineer::query()
            ->with(['user' => fn ($query) => $query->select(['id', 'name', 'email'])])
            ->orderBy('id')
            ->get(['id', 'user_id']);
    }

    /**
     * 選択欄に出す案件（開始前の修正。件名とクライアントの名前だけを読み込む。id の順）
     *
     * @return Collection<int, Project>
     */
    public static function loadProjectsForOptions(): Collection
    {
        return Project::query()
            ->with(['client' => fn ($query) => $query->select(['id', 'name'])])
            ->orderBy('id')
            ->get(['id', 'client_id', 'title']);
    }

    /**
     * 案件の選択肢（id => 「件名（クライアントの名前）」。別のクライアントの同じ件名の案件を見分けられるように名前を添える）
     *
     * @param  Collection<int, Project>  $projects  client（name）を読み込んだもの
     * @return array<int, string>
     */
    public static function projectOptions(Collection $projects): array
    {
        $options = [];
        foreach ($projects as $project) {
            // clients への外部キーがあるので、読み込んだ client は必ずある
            $client = $project->client ?? throw new LogicException("案件 {$project->id} のクライアントが無い");
            $options[$project->id] = $project->title.'（'.$client->name.'）';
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
