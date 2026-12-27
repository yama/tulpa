<?php

namespace App\Models;

use App\Enums\WorkReportEventType;
use Database\Factories\WorkReportEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

// 稼働報告の履歴。提出・差戻し・確認の1回を1件にし、日時・行った人・そのときの合計（分）・差戻しのコメントを持つ（data-model.md「3.3」「5」）。
// 稼働報告の操作（WorkReportRules::recordEvent）だけが作り、作った後は変えない・消さない。一括代入できる列を持たない（ExecPlan 017 U1）
/**
 * キャストした値（Larastan はマイグレーションから文字列と読むので、型を明示する）
 *
 * @property WorkReportEventType $type
 * @property Carbon $occurred_at
 */
#[Fillable([])]
class WorkReportEvent extends Model
{
    /** @use HasFactory<WorkReportEventFactory> */
    use HasFactory;

    /** 日時は occurred_at だけを持つ */
    public $timestamps = false;

    /**
     * 履歴の稼働報告
     *
     * @return BelongsTo<WorkReport, $this>
     */
    public function workReport(): BelongsTo
    {
        return $this->belongsTo(WorkReport::class);
    }

    /**
     * 行った人
     *
     * @return BelongsTo<User, $this>
     */
    public function actedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acted_by_user_id');
    }

    /**
     * クライアント担当者に見せる差戻しのコメントを、新しい順に読む。書いた人が $clientId の会社の担当者のものだけに絞る
     * （エージェントとオーナーが書いたものは見せない。access-control-and-roles.md「4」の補足）。
     * ほかの担当者の氏名も見せないので、書いた人は読まない。
     * 同じ報告の操作はエンジニアの行のロックで1つずつ通るので、id の順が操作の順になる（日時は秒までで、同じになりうる）
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function commentsForClient(Builder $query, int $clientId): void
    {
        $query->select(['id', 'work_report_id', 'comment', 'occurred_at'])
            ->where('type', WorkReportEventType::Returned)
            ->whereHas('actedBy.clientContact', fn (Builder $contacts) => $contacts->where('client_id', $clientId))
            ->orderByDesc('id');
    }

    /**
     * 属性の型変換の定義
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => WorkReportEventType::class,
            'occurred_at' => 'datetime',
        ];
    }
}
