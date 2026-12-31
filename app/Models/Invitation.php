<?php

namespace App\Models;

use App\Enums\InvitationMailReason;
use App\Enums\InvitationMailResult;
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
// uuid・type・token_hash・expires_at・version・engineer_lead_id・client_contact_id・mail_ で始まる列は一括代入の対象にしない（リクエストの値で決めない）
/**
 * @property CarbonImmutable $expires_at
 * @property InvitationType $type キャストした値（列は SQL で足したので、Larastan がマイグレーションから読めない。次も同じ）
 * @property int|null $client_contact_id
 * @property InvitationMailResult|null $mail_result 登録リンクのメールの、いちばん新しい1回分の結果（前からある招待は空）
 * @property InvitationMailReason|null $mail_reason 送れなかったか、送らなかったときだけ
 * @property CarbonImmutable|null $mail_recorded_at
 */
#[Fillable(['name', 'email'])]
#[Hidden(['token_hash'])]
class Invitation extends Model
{
    /** @use HasFactory<InvitationFactory> */
    use HasFactory;

    /** メールの記録が「送信前」のまま、この分数を過ぎたら、送れたか分からないとする（open-questions.md「2.22」） */
    public const MAIL_UNKNOWN_AFTER_MINUTES = 10;

    /** 「招待中」の画面が読む列。登録リンクのハッシュは読まない */
    public const LISTED_COLUMNS = ['id', 'uuid', 'name', 'email', 'expires_at', 'version', 'mail_result', 'mail_reason', 'mail_recorded_at'];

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
     * メールの記録が「送信前」のまま時間がたち、送れたか分からないか
     */
    public function isMailUnknown(): bool
    {
        return $this->mail_result === InvitationMailResult::Pending
            && $this->mail_recorded_at?->lessThan(CarbonImmutable::now()->startOfSecond()->subMinutes(self::MAIL_UNKNOWN_AFTER_MINUTES)) === true;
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
            'mail_result' => InvitationMailResult::class,
            'mail_reason' => InvitationMailReason::class,
            'mail_recorded_at' => 'immutable_datetime',
            // 同じく、担当者の id と !== で比べられるようにする
            'client_contact_id' => 'integer',
        ];
    }
}
