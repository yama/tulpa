<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\InterviewSupplementLinkFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// 正式登録の前の人が、面談の補足を書くリンク（ExecPlan 036 U2。access-control-and-roles.md「6.18」）。見込み1人に1行。招待（Invitation）とは分け、登録には使えない。
// 使えるかの判定は InterviewSupplementLinkRules に置く。どの列も操作が決めるので、一括代入できる列を持たない
/**
 * @property CarbonImmutable $expires_at この時刻ちょうどから使えない
 * @property int $received_count このリンクで届いた通数
 */
#[Fillable([])]
#[Hidden(['token_hash'])]
class InterviewSupplementLink extends Model
{
    /** @use HasFactory<InterviewSupplementLinkFactory> */
    use HasFactory;

    /**
     * どの見込みに渡すリンクか
     *
     * @return BelongsTo<EngineerLead, $this>
     */
    public function engineerLead(): BelongsTo
    {
        return $this->belongsTo(EngineerLead::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        // 数を文字列で返す DB の構成でも、上限と比べられるようにする
        return ['expires_at' => 'immutable_datetime', 'received_count' => 'integer'];
    }
}
