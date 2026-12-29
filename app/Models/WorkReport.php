<?php

namespace App\Models;

use App\Enums\ContractPartyType;
use App\Enums\WorkReportStatus;
use Carbon\CarbonImmutable;
use Database\Factories\WorkReportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

// 月次稼働報告。1つの契約の1か月分を1件にする（work-record-and-report-design.md「5.4」）。行は提出のときに作り、行の無い月は下書きとみなす。
// 稼働報告の操作（SubmitWorkReport・SubmitWorkReportWithFile・ConfirmWorkReport・ReturnWorkReport）だけで作り変えるので、一括代入できる列を持たない（ExecPlan 016 U1）
/**
 * キャストした値（Larastan はマイグレーションから文字列と読むので、型を明示する）
 *
 * @property Carbon $target_month 対象月の1日
 * @property WorkReportStatus $status
 * @property Carbon $submitted_at
 */
#[Fillable([])]
class WorkReport extends Model
{
    /** @use HasFactory<WorkReportFactory> */
    use HasFactory;

    /** 確認・差戻しの画面と操作が読む列（作成と更新の日時は読まない） */
    private const COLUMNS = ['work_reports.id', 'work_reports.contract_id', 'work_reports.target_month', 'work_reports.status', 'work_reports.total_minutes', 'work_reports.submitted_at'];

    /**
     * 報告の契約
     *
     * @return BelongsTo<Contract, $this>
     */
    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    /**
     * 提出・差戻し・確認の履歴（ExecPlan 017 より前に提出した報告には、提出の分が無い）
     *
     * @return HasMany<WorkReportEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(WorkReportEvent::class);
    }

    /**
     * 今の提出の現場指定のファイル（稼働記録の和で出した報告には無い。ExecPlan 022 U1）
     *
     * @return BelongsTo<WorkReportFile, $this>
     */
    public function file(): BelongsTo
    {
        return $this->belongsTo(WorkReportFile::class, 'work_report_file_id');
    }

    /**
     * 今の提出の現場指定のファイルを、自社のクライアント担当者に渡せるか（ExecPlan 025 U1。work-record-and-report-design.md「7」）。work_report_file_id を読んでおく。
     * 差戻しの間も、報告は前の提出のファイルを指したままなので、状態を見る。間違ったファイルを見せるのを止める手段は、差戻しだけ
     */
    public function isFileAvailableToClient(): bool
    {
        return $this->work_report_file_id !== null && match ($this->status) {
            WorkReportStatus::Submitted, WorkReportStatus::Confirmed => true,
            WorkReportStatus::Draft, WorkReportStatus::Returned => false,
        };
    }

    /**
     * 確認・差戻しに要る値を、最後の履歴の id（WorkReportRules::openedKey が使う）と一緒に読む（ExecPlan 017 U1）
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withLatestEventId(Builder $query): void
    {
        $query->addSelect(self::COLUMNS)->withMax('events', 'id');
    }

    /**
     * クライアント担当者の画面に出す分だけを読む（ExecPlan 017 U1。access-control-and-roles.md「4」の補足）。確認・差戻しの受け付けにも使う。契約は、
     * WorkReportPolicy と操作が見る列だけ（単価などの条件は読まない）、案件は案件名、エンジニアは氏名だけ。現場指定のファイルは、
     * 一覧に出さないので読まない（詳細と取り出しが、work_report_file_id を足して読む。ExecPlan 025 U1）
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withClientNames(Builder $query): void
    {
        $query->addSelect(self::COLUMNS)->with([
            'contract:id,project_id,engineer_id,contract_party_type,start_date,end_date',
            'contract.project:id,client_id,title',
            'contract.engineer:id,user_id',
            'contract.engineer.user:id,name',
        ]);
    }

    /**
     * エージェントとオーナーのダッシュボードに出す、確認待ちの報告を、提出の古い順に読む（ExecPlan 017 U3。requirements.md「5.3.1」）。
     * 報告の画面を開ける契約（WorkReportPolicy::view）の分だけに絞る。契約の条件は読まない
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function waitingOnAgentDashboard(Builder $query): void
    {
        $query->select(self::COLUMNS)
            ->where('work_reports.status', WorkReportStatus::Submitted)
            ->whereHas('contract', fn (Builder $contracts) => $contracts->whereIn('contract_party_type', ContractPartyType::engineerParties()))
            ->with([
                'contract:id,project_id,engineer_id',
                'contract.project:id,client_id,title',
                'contract.project.client:id,name',
                'contract.engineer:id,user_id',
                'contract.engineer.user:id,name',
            ])
            ->orderBy('work_reports.submitted_at')
            ->orderBy('work_reports.id');
    }

    /**
     * エンジニアのホームに出す、差し戻された報告を、対象月の古い順に読む（ExecPlan 017 U2。work-record-and-report-design.md「5.5」）。
     * 本人の、エンジニアが当事者の組み合わせの契約（終わった契約も含む）の報告のうち、出し直せるもの。その月の記録が1件でも残るか、
     * 前の提出が現場指定のファイルで、契約の期間に掛かる月（記録が無くても出し直せる。ExecPlan 022 U4。同「7」）。契約は、期間・案件名・クライアント名だけを読む
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function returnedOnEngineerHome(Builder $query, Engineer $engineer): void
    {
        $query->select(['work_reports.id', 'work_reports.contract_id', 'work_reports.target_month'])
            ->where('work_reports.status', WorkReportStatus::Returned)
            ->whereHas('contract', fn (Builder $contracts) => $contracts
                ->visibleToEngineer($engineer)
                ->where(fn (Builder $resubmittable) => $resubmittable
                    ->whereHas('workRecords', fn (Builder $records) => $records
                        ->whereRaw('work_records.work_date between work_reports.target_month and last_day(work_reports.target_month)'))
                    ->orWhereRaw('work_reports.work_report_file_id is not null and contracts.start_date <= last_day(work_reports.target_month) and contracts.end_date >= work_reports.target_month')))
            ->with(['contract:id,project_id,start_date,end_date', 'contract.project:id,client_id,title', 'contract.project.client:id,name'])
            ->orderBy('work_reports.target_month')
            ->orderBy('work_reports.id');
    }

    /**
     * クライアントの案件の報告に絞る。1件を見てよいかは WorkReportPolicy::viewSubmitted が決める
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function ofClient(Builder $query, int $clientId): void
    {
        $query->whereHas('contract.project', fn (Builder $projects) => $projects->where('client_id', $clientId));
    }

    /**
     * $month（日本時間の月の中の日付）の月の報告に絞る
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function forMonth(Builder $query, CarbonImmutable $month): void
    {
        $query->where('target_month', $month->startOfMonth()->toDateString());
    }

    /**
     * 属性の型変換の定義
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'target_month' => 'date',
            'status' => WorkReportStatus::class,
            'submitted_at' => 'datetime',
        ];
    }
}
