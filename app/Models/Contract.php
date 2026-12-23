<?php

namespace App\Models;

use App\Enums\ContractPartyType;
use Carbon\CarbonImmutable;
use Database\Factories\ContractFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

// 契約（1エンジニア・1案件・1つの当事者の組み合わせの契約条件。project-contract-lifecycle.md「4」）。
// 登録・条件の変更・途中終了の操作（app/Actions）だけで作り変えるので、一括代入できる列を持たない（ExecPlan 010 の Decision Log）
/**
 * キャストした値（Larastan はマイグレーションから文字列と読むので、型を明示する）
 *
 * @property ContractPartyType $contract_party_type
 * @property Carbon $start_date
 * @property Carbon $end_date
 */
#[Fillable([])]
class Contract extends Model
{
    /** @use HasFactory<ContractFactory> */
    use HasFactory;

    /**
     * 契約の案件
     *
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * 契約のエンジニア
     *
     * @return BelongsTo<Engineer, $this>
     */
    public function engineer(): BelongsTo
    {
        return $this->belongsTo(Engineer::class);
    }

    /**
     * 契約の稼働記録（1区間1件）
     *
     * @return HasMany<WorkRecord, $this>
     */
    public function workRecords(): HasMany
    {
        return $this->hasMany(WorkRecord::class);
    }

    /**
     * 契約の月次稼働報告（1か月1件。提出した月だけ）
     *
     * @return HasMany<WorkReport, $this>
     */
    public function workReports(): HasMany
    {
        return $this->hasMany(WorkReport::class);
    }

    /**
     * エンジニア本人に見せる契約（そのエンジニアの、エンジニアが当事者の組み合わせの契約。agent_client を除く）に絞る
     * （access-control-and-roles.md「4」の補足。ExecPlan 011 U8 の本人の契約の一覧）。1件を見てよいかは ContractPolicy::view が決める
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function visibleToEngineer(Builder $query, Engineer $engineer): void
    {
        $query->where('engineer_id', $engineer->id)
            ->whereIn('contract_party_type', ContractPartyType::engineerParties());
    }

    /**
     * エンジニアのホームと作業開始・作業終了の選ぶ画面に出す契約に絞る（ExecPlan 013 U1）。本人の、エンジニアが当事者の
     * 組み合わせの契約（visibleToEngineer）のうち、$today を期間に含む契約（稼働中。project-contract-lifecycle.md「4.3」）と、
     * $today の作業中の区間を持つ契約（途中終了・条件の変更で期間外になっても作業終了で閉じられるように。open-questions.md「7.15」）。
     * 前日以前の作業中の区間は数えない。$today は日本時間の今日で、呼ぶ側が求めて渡す。
     * 読む列と並びは withNamesInPeriodOrder()。
     * 稼働中か（期間外で作業中の区間だけを持つか）は coversDay() で分ける
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function shownOnEngineerHome(Builder $query, Engineer $engineer, CarbonImmutable $today): void
    {
        $date = $today->toDateString();

        $query->visibleToEngineer($engineer)
            ->where(fn (Builder $shown) => $shown
                ->where(fn (Builder $active) => $active->where('start_date', '<=', $date)->where('end_date', '>=', $date))
                ->orWhereHas('workRecords', fn (Builder $records) => $records->onDay($today)->inProgress()))
            ->withNamesInPeriodOrder();
    }

    /**
     * エンジニアの稼働記録の画面（ホーム・「稼働」・手動入力）に出す分だけを読み（契約の id・期間、案件名、クライアント名。単価などの条件は
     * 読まない）、開始日の順に並べる（ExecPlan 013 U1、015 U1）
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withNamesInPeriodOrder(Builder $query): void
    {
        $query->select(['contracts.id', 'contracts.project_id', 'contracts.start_date', 'contracts.end_date'])
            ->with(['project:id,client_id,title', 'project.client:id,name'])
            ->orderBy('contracts.start_date')
            ->orderBy('contracts.id');
    }

    /**
     * $month（日本時間の月の中の日付）の月に区間のある契約に絞り、その月の区間を日付と開始の順に一緒に読む（ExecPlan 015 U1）。
     * 読んだ区間は workRecords の関連に入る
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withWorkRecordsIn(Builder $query, CarbonImmutable $month): void
    {
        $query->whereHas('workRecords', fn (Builder $records) => $records->inMonth($month))
            ->with(['workRecords' => fn (HasMany $records) => $records
                ->select(['id', 'contract_id', 'work_date', 'start_time', 'end_time'])
                ->inMonth($month)
                ->orderBy('work_date')
                ->inStartOrder()]);
    }

    /**
     * 契約ごとの $month（日本時間の月の中の日付）の月の稼働報告（無いか1件）を、状態と合計だけ一緒に読む（ExecPlan 016 U2・U3）。
     * 読んだ報告は workReports の関連に入る
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withWorkReportIn(Builder $query, CarbonImmutable $month): void
    {
        $query->with(['workReports' => fn (HasMany $reports) => $reports
            ->select(['id', 'contract_id', 'target_month', 'status', 'total_minutes'])
            ->forMonth($month)]);
    }

    /**
     * 契約ごとの $day（日本時間の日付）の区間を、開始の順に一緒に読む（複数の契約の分を1回の問い合わせで読む。ExecPlan 013 U1）。
     * 読んだ区間は workRecords の関連に入る
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withWorkRecordsOn(Builder $query, CarbonImmutable $day): void
    {
        $query->with(['workRecords' => fn (HasMany $records) => $records
            ->select(['id', 'contract_id', 'start_time', 'end_time'])
            ->onDay($day)
            ->inStartOrder()]);
    }

    /**
     * 期間が $day（日本時間の日付）を含むか（開始日と終了日の当日を含む）。エンジニアが当事者の組み合わせの契約なら、
     * 含むことが稼働中（project-contract-lifecycle.md「4.3」）
     */
    public function coversDay(CarbonImmutable $day): bool
    {
        $date = $day->toDateString();

        return $this->start_date->toDateString() <= $date && $date <= $this->end_date->toDateString();
    }

    /**
     * 次回更新日。終了日の翌日とみなし、属性を持たない（project-contract-lifecycle.md「4.3」。ExecPlan 011 U4）
     */
    public function nextRenewalDate(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->end_date->toDateString())->addDay();
    }

    /**
     * 続きを始められる日。同じ組み合わせの次の契約を始められる最も早い日で、終了日の翌月の1日
     * （終了日の翌日が月の1日ならその日、月の途中なら翌月1日。project-contract-lifecycle.md「4.3」。ExecPlan 011 U4）
     */
    public function earliestFollowingStartDate(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->end_date->toDateString())->startOfMonth()->addMonthNoOverflow();
    }

    /**
     * 開始前の修正（登録内容の修正）ができるか。$today が開始日より前の日のときだけ（開始日の当日からは直せない）。
     * $today は日本時間の今日（project-contract-lifecycle.md「4.3」。ExecPlan 011 U6）。呼ぶ側が求めて渡す
     */
    public function canBeCorrectedOn(CarbonImmutable $today): bool
    {
        return $today->toDateString() < $this->start_date->toDateString();
    }

    /**
     * 同じ組み合わせ（案件・エンジニア・当事者の組み合わせ）の続きの契約。終了日より後に始まる最初の契約（無ければ null）。
     * 取り出すのは id と開始日だけ（ExecPlan 011 の Decision Log。契約の詳細に開始日とリンクを出す）
     */
    public function followingContract(): ?self
    {
        return self::query()
            ->where('project_id', $this->project_id)
            ->where('engineer_id', $this->engineer_id)
            ->where('contract_party_type', $this->contract_party_type)
            ->where('start_date', '>', $this->end_date->toDateString())
            ->orderBy('start_date')
            ->first(['id', 'start_date']);
    }

    /**
     * 属性の型変換の定義
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'contract_party_type' => ContractPartyType::class,
            'start_date' => 'date',
            'end_date' => 'date',
        ];
    }
}
