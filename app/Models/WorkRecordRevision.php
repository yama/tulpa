<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

// 稼働記録の修正履歴。1回の修正を1件にし、修正の前と後の値を、変わっていない項目も含めて持つ（contract-work-record-design.md「3」）。
// 稼働記録を直す操作（CorrectWorkRecord）だけが作り、作った後は変えない・消さない。一括代入できる列を持たない（ExecPlan 015 U3）
/**
 * キャストした値（Larastan はマイグレーションから文字列と読むので、型を明示する）
 *
 * @property Carbon $previous_work_date
 * @property Carbon $new_work_date
 * @property Carbon $created_at
 */
#[Fillable([])]
class WorkRecordRevision extends Model
{
    /** 変えないので、更新の時刻を持たない */
    public const UPDATED_AT = null;

    /**
     * 直した稼働記録
     *
     * @return BelongsTo<WorkRecord, $this>
     */
    public function workRecord(): BelongsTo
    {
        return $this->belongsTo(WorkRecord::class);
    }

    /**
     * 修正者
     *
     * @return BelongsTo<User, $this>
     */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_user_id');
    }

    /**
     * 修正前の契約
     *
     * @return BelongsTo<Contract, $this>
     */
    public function previousContract(): BelongsTo
    {
        return $this->belongsTo(Contract::class, 'previous_contract_id');
    }

    /**
     * 修正後の契約
     *
     * @return BelongsTo<Contract, $this>
     */
    public function newContract(): BelongsTo
    {
        return $this->belongsTo(Contract::class, 'new_contract_id');
    }

    /**
     * 記録の画面に出す分だけを、新しい順に読む。修正者は氏名だけ、契約は期間・案件名・クライアント名だけ（単価などの条件は読まない）。
     * 同じ記録の修正はエンジニアの行のロックで1つずつ通るので、id の順が修正の順になる（修正日時は秒までで、同じになりうる）
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withNamesNewestFirst(Builder $query): void
    {
        $query->select([
            'id', 'changed_by_user_id', 'reason', 'created_at',
            'previous_contract_id', 'previous_work_date', 'previous_start_time', 'previous_end_time',
            'new_contract_id', 'new_work_date', 'new_start_time', 'new_end_time',
        ])->with([
            'changedBy:id,name',
            'previousContract:id,project_id,start_date,end_date',
            'previousContract.project:id,client_id,title',
            'previousContract.project.client:id,name',
            'newContract:id,project_id,start_date,end_date',
            'newContract.project:id,client_id,title',
            'newContract.project.client:id,name',
        ])->orderByDesc('id');
    }

    /**
     * 属性の型変換の定義
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'previous_work_date' => 'date',
            'new_work_date' => 'date',
        ];
    }
}
