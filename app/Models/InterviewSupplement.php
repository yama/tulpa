<?php

namespace App\Models;

use App\Enums\InterviewSupplementSource;
use Database\Factories\InterviewSupplementFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

// 面談の補足。正式登録したエンジニア本人がログインして書いた文（ExecPlan 034 U3。access-control-and-roles.md「6.16」）と、正式登録の前にリンクから
// 届いた文（ExecPlan 036。同「6.18」）を持ち、どちらかは source で見分ける。本人の画面と操作には、前者だけを出す（writtenByEngineer・isFromLink）。
// 内部メモ（InterviewNote）とは分ける。書く操作（WriteInterviewSupplement・SendInterviewSupplement）だけが作り、直さない。
// ログインして書いた文の本文は本人が消せて、行と日時が残る（EraseInterviewSupplement）。リンクから届いた文の本文は、エージェントとオーナーが正式登録の
// 前に消せて、消した人も残る（EraseLinkedInterviewSupplement）。一括代入できる列を持たない。本文は、配列と JSON にも出さない
/**
 * キャストした値（Larastan はマイグレーションから文字列と読むので、型を明示する）
 *
 * @property InterviewSupplementSource $source どこから届いたか
 * @property string|null $content 本文。消した後は null
 * @property Carbon $logged_at 書いた日時（リンクから届いた文では、届いた日時）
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
     * リンクから届いた文の本文を消した人（ログインした本人が消したものでは無い）
     *
     * @return BelongsTo<User, $this>
     */
    public function erasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'erased_by_user_id');
    }

    /**
     * 本文を消してあるか
     */
    public function isErased(): bool
    {
        return $this->erased_at !== null;
    }

    /**
     * リンクから届いた文か（本人が書いたかは確かめていない）
     */
    public function isFromLink(): bool
    {
        return $this->source === InterviewSupplementSource::Link;
    }

    /**
     * 正式登録した本人が、ログインして書いた補足。本人の画面には、これだけを出す
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function writtenByEngineer(Builder $query): void
    {
        $query->where('source', InterviewSupplementSource::Engineer);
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
        return ['source' => InterviewSupplementSource::class, 'logged_at' => 'datetime', 'erased_at' => 'datetime'];
    }
}
