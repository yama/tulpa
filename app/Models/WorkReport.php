<?php

namespace App\Models;

use App\Enums\WorkReportStatus;
use Carbon\CarbonImmutable;
use Database\Factories\WorkReportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

// 月次稼働報告。1つの契約の1か月分を1件にする（work-record-and-report-design.md「5.4」）。行は提出のときに作り、行の無い月は下書きとみなす。
// 稼働報告の操作（SubmitWorkReport）だけで作るので、一括代入できる列を持たない（ExecPlan 016 U1）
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
