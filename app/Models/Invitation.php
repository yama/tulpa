<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\InvitationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// エンジニアの招待（access-control-and-roles.md「6.7」）。登録も取り消しもされていないものだけが行として残る。
// uuid・token_hash・expires_at・version・engineer_lead_id は一括代入の対象にしない（リクエストの値で決めない）
/**
 * @property CarbonImmutable $expires_at
 */
#[Fillable(['name', 'email'])]
#[Hidden(['token_hash'])]
class Invitation extends Model
{
    /** @use HasFactory<InvitationFactory> */
    use HasFactory;

    /**
     * 元の見込みエンジニア（見込みからの招待だけが持つ）
     *
     * @return BelongsTo<EngineerLead, $this>
     */
    public function engineerLead(): BelongsTo
    {
        return $this->belongsTo(EngineerLead::class);
    }

    /**
     * 期限が切れているか。期限の時刻ちょうどから使えない
     */
    public function isExpired(): bool
    {
        return $this->expires_at->lessThanOrEqualTo(CarbonImmutable::now());
    }

    /**
     * 期限が切れていないものだけにする（isExpired() と同じ境目）
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function unexpired(Builder $query): void
    {
        $query->where('expires_at', '>', CarbonImmutable::now());
    }

    /**
     * 属性の型変換の定義
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
            // 数を文字列で返す DB の構成でも、画面から送られた版と比べられるようにする
            'version' => 'integer',
        ];
    }
}
