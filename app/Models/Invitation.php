<?php

namespace App\Models;

use App\Enums\InvitationType;
use Carbon\CarbonImmutable;
use Database\Factories\InvitationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// エンジニア・クライアント担当者・エージェントの招待（access-control-and-roles.md「6.7」「6.8」「6.12」）。種類は type で決まり、DB の CHECK が相手の列との組を確かめる。
// 登録も取り消しもされていないものだけが行として残る。
// uuid・type・token_hash・expires_at・version・engineer_lead_id・client_contact_id は一括代入の対象にしない（リクエストの値で決めない）
/**
 * @property CarbonImmutable $expires_at
 * @property InvitationType $type キャストした値（列は SQL で足したので、Larastan がマイグレーションから読めない。次も同じ）
 * @property int|null $client_contact_id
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
     * 招待するクライアント担当者の行（担当者の招待だけが持つ）
     *
     * @return BelongsTo<ClientContact, $this>
     */
    public function clientContact(): BelongsTo
    {
        return $this->belongsTo(ClientContact::class);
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
            'type' => InvitationType::class,
            'expires_at' => 'immutable_datetime',
            // 数を文字列で返す DB の構成でも、画面から送られた版と比べられるようにする
            'version' => 'integer',
            // 同じく、担当者の id と !== で比べられるようにする
            'client_contact_id' => 'integer',
        ];
    }
}
