<?php

namespace App\Models;

use App\Enums\EngineerLeadMailReason;
use App\Enums\EngineerLeadMailResult;
use App\Enums\EngineerLeadMailType;
use Database\Factories\EngineerLeadMailFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

// 見込みエンジニアに結ぶメールの記録（ExecPlan 033 U1。access-control-and-roles.md「6.15」、data-model.md「3.1」）。1通が1行。
// 送る前に「送信前」で作り、結果は1回だけ付ける。見込みを消す操作（DeleteEngineerLead）が一緒に消す。宛先・件名・本文・送信サーバーの応答は
// 持たない。手で送った分だけが、送った人を持つ（U3。空なら自動）。面談のリマインダーは、どの日時の面談の知らせかも持つ（ExecPlan 038 U1。access-control-and-roles.md「6.20」）。その日時は、
// 見込みの行と同じく、配列と JSON に出さない。一括代入できる列を持たない
/**
 * キャストした値（Larastan はマイグレーションから文字列と読むので、型を明示する）
 *
 * @property EngineerLeadMailType $type
 * @property EngineerLeadMailResult $result
 * @property EngineerLeadMailReason|null $reason 送れなかったか、送らなかったときだけ
 * @property Carbon $recorded_at
 * @property Carbon|null $interview_scheduled_at 面談のリマインダーが知らせた、面談の確定日時（登録のメールでは空）
 */
#[Fillable([])]
#[Hidden(['interview_scheduled_at'])]
class EngineerLeadMail extends Model
{
    /** @use HasFactory<EngineerLeadMailFactory> */
    use HasFactory;

    /** 「送信前」のまま、この分数を過ぎたら、送れたか分からないとする（open-questions.md「2.20」） */
    public const UNKNOWN_AFTER_MINUTES = 10;

    /** 日時は recorded_at だけを持つ */
    public $timestamps = false;

    /**
     * どの見込みに結ぶメールか
     *
     * @return BelongsTo<EngineerLead, $this>
     */
    public function engineerLead(): BelongsTo
    {
        return $this->belongsTo(EngineerLead::class);
    }

    /**
     * 「送信前」の記録を1件残す。自動の分は、登録と同じトランザクションの中で呼び、登録と同じ日時にする。手で送る分は、送った人と今の日時を残す
     */
    public static function recordPending(EngineerLead $lead, EngineerLeadMailType $type, ?User $sentBy = null): self
    {
        return self::appendPending($lead, $type, ['recorded_at' => $sentBy === null ? $lead->created_at : now(), 'sent_by_user_id' => $sentBy?->id]);
    }

    /**
     * 面談のリマインダーの「送信前」の記録を1件残す。見込みの行をロックして読んだ $lead を渡す
     *
     * @param  User|null  $sentBy  手で送った人（自動なら null）
     */
    public static function recordPendingReminder(EngineerLead $lead, EngineerLeadMailType $type, ?User $sentBy): self
    {
        return self::appendPending($lead, $type, ['recorded_at' => now(), 'sent_by_user_id' => $sentBy?->id, 'interview_scheduled_at' => $lead->interview_scheduled_at]);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private static function appendPending(EngineerLead $lead, EngineerLeadMailType $type, array $values): self
    {
        $mail = new self;
        $mail->forceFill(['engineer_lead_id' => $lead->id, 'type' => $type, 'result' => EngineerLeadMailResult::Pending, ...$values])->save();

        return $mail;
    }

    /**
     * まだ「送信前」の記録が残っているか。見込みと一緒に消されていれば false
     */
    public function isStillPending(): bool
    {
        return self::query()->whereKey($this->id)->where('result', EngineerLeadMailResult::Pending)->exists();
    }

    /**
     * 結果を付ける。見込みと一緒に消されていれば、何もしない（作り直さない）
     */
    public function finish(EngineerLeadMailResult $result, ?EngineerLeadMailReason $reason = null): void
    {
        self::query()->whereKey($this->id)->where('result', EngineerLeadMailResult::Pending)->update(['result' => $result, 'reason' => $reason]);
    }

    /**
     * 「送信前」のまま時間がたち、送れたか分からないか
     */
    public function isUnknown(): bool
    {
        return $this->result === EngineerLeadMailResult::Pending && $this->recorded_at->lt(now()->subMinutes(self::UNKNOWN_AFTER_MINUTES));
    }

    /**
     * まだ結果が付かず、送っている途中と見なすか
     */
    public function isSending(): bool
    {
        return $this->result === EngineerLeadMailResult::Pending && ! $this->isUnknown();
    }

    /**
     * 送れなかったか、送れたか分からないか（ダッシュボードで知らせる。open-questions.md「2.20」）。送ろうとしなかった分は含まない
     */
    public function isUndelivered(): bool
    {
        return $this->result === EngineerLeadMailResult::Failed || $this->isUnknown();
    }

    /**
     * いちばん新しい、新規登録の通知（無ければ null）
     */
    public static function latestNotice(): ?self
    {
        return self::query()->where('type', EngineerLeadMailType::RegistrationNotice)->orderByDesc('id')->first();
    }

    /**
     * 手で送った人
     *
     * @return BelongsTo<User, $this>
     */
    public function sentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by_user_id');
    }

    /**
     * 新しい順
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function newestFirst(Builder $query): void
    {
        $query->orderByDesc('recorded_at')->orderByDesc('id');
    }

    /**
     * 属性の型変換の定義
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => EngineerLeadMailType::class,
            'result' => EngineerLeadMailResult::class,
            'reason' => EngineerLeadMailReason::class,
            'recorded_at' => 'datetime',
            'interview_scheduled_at' => 'datetime',
        ];
    }
}
