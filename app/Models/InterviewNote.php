<?php

namespace App\Models;

use App\Enums\InterviewNoteAudience;
use Database\Factories\InterviewNoteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

// 見込みエンジニアの面談メモ（ExecPlan 029 U3。access-control-and-roles.md「6.11」）。書く操作（WriteInterviewNote）だけが作り、直さない。
// 本文は消せて、行と、消した人・日時が残る（EraseInterviewNote）。一括代入できる列を持たない。本文は、配列と JSON にも出さない
/**
 * キャストした値（Larastan はマイグレーションから文字列と読むので、型を明示する）
 *
 * @property InterviewNoteAudience $audience
 * @property string|null $content 本文。消した後は null
 * @property Carbon $logged_at 書いた日時
 * @property Carbon|null $erased_at 本文を消した日時
 */
#[Fillable([])]
#[Hidden(['content'])]
class InterviewNote extends Model
{
    /** @use HasFactory<InterviewNoteFactory> */
    use HasFactory;

    /** 日時は logged_at と erased_at だけを持つ */
    public $timestamps = false;

    /**
     * どの見込みの面談メモか
     *
     * @return BelongsTo<EngineerLead, $this>
     */
    public function engineerLead(): BelongsTo
    {
        return $this->belongsTo(EngineerLead::class);
    }

    /**
     * 書いた人
     *
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id');
    }

    /**
     * 本文を消した人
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
     * 書いた人と消した人の氏名と一緒に、新しい順に読む（同じ秒に書いたものは、後に入った順）
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withNamesNewestFirst(Builder $query): void
    {
        $query->with(['author:id,name', 'erasedBy:id,name'])->orderByDesc('logged_at')->orderByDesc('id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'audience' => InterviewNoteAudience::class,
            'logged_at' => 'datetime',
            'erased_at' => 'datetime',
        ];
    }
}
