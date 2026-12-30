<?php

namespace App\Models;

use Database\Factories\InterviewSupplementFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

// 正式登録したエンジニア本人が書く、面談の補足（ExecPlan 034 U3。access-control-and-roles.md「6.16」）。内部メモ（InterviewNote）とは分ける。
// 書く操作（WriteInterviewSupplement）だけが作り、直さない。
// 本文は本人が消せて、行と日時が残る（EraseInterviewSupplement）。一括代入できる列を持たない。本文は、配列と JSON にも出さない
/**
 * キャストした値（Larastan はマイグレーションから文字列と読むので、型を明示する）
 *
 * @property string|null $content 本文。消した後は null
 * @property Carbon $logged_at 書いた日時
 * @property Carbon|null $erased_at 本文を消した日時
 */
#[Fillable([])]
#[Hidden(['content'])]
class InterviewSupplement extends Model
{
    /** @use HasFactory<InterviewSupplementFactory> */
    use HasFactory;

    /** 日時は logged_at と erased_at だけを持つ */
    public $timestamps = false;

    /**
     * どの見込みへの補足か
     *
     * @return BelongsTo<EngineerLead, $this>
     */
    public function engineerLead(): BelongsTo
    {
        return $this->belongsTo(EngineerLead::class);
    }

    /**
     * 本文を消してあるか
     */
    public function isErased(): bool
    {
        return $this->erased_at !== null;
    }

    /**
     * 本文のある補足（消した跡を除く）
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function notErased(Builder $query): void
    {
        $query->whereNull('erased_at');
    }

    /**
     * 新しい順に読む（同じ秒に書いたものは、後に入った順）
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function newestFirst(Builder $query): void
    {
        $query->orderByDesc('logged_at')->orderByDesc('id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['logged_at' => 'datetime', 'erased_at' => 'datetime'];
    }
}
