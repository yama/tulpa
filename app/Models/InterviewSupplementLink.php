<?php

namespace App\Models;

use App\Actions\InterviewSupplementLinkRules;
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
     * 期限が切れているか（期限の時刻ちょうどから切れている）
     */
    public function isExpired(): bool
    {
        return $this->expires_at->lessThanOrEqualTo(CarbonImmutable::now());
    }

    /**
     * 送れる通数に達しているか
     */
    public function isFull(): bool
    {
        return $this->received_count >= InterviewSupplementLinkRules::MAX_SUPPLEMENTS;
    }

    /**
     * 担当者の画面に埋めて、開いた時点のリンクと今のリンクが同じかを比べる印（ExecPlan 036 U3）。
     * 出し直すか、取り消して新しく出すと変わる。元の値にも、表に残すハッシュにも戻せない
     */
    public function stamp(): string
    {
        return hash('sha256', 'interview-supplement-link:'.$this->token_hash);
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
