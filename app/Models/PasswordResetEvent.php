<?php

namespace App\Models;

use App\Enums\PasswordResetEventType;
use Database\Factories\PasswordResetEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

// パスワードの再設定の記録（access-control-and-roles.md「6.9」）。再設定の操作（IssuePasswordResetLink・ResetPassword・DeliverPasswordResetMail）だけが作り、
// 作った後は変えない・消さない。リンクの値・ハッシュ・メールアドレスは持たない。一括代入できる列を持たない（ExecPlan 026 U1）
/**
 * キャストした値（Larastan はマイグレーションから文字列と読むので、型を明示する）
 *
 * @property PasswordResetEventType $type
 * @property Carbon $occurred_at
 */
#[Fillable([])]
class PasswordResetEvent extends Model
{
    /** @use HasFactory<PasswordResetEventFactory> */
    use HasFactory;

    /** 日時は occurred_at だけを持つ */
    public $timestamps = false;

    /**
     * 画面で代わりにリンクを出した人（端末から出した記録と、ほかの種類の記録には無い）
     *
     * @return BelongsTo<User, $this>
     */
    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_user_id');
    }

    /**
     * 今の時刻で1件残す。残せなければ例外になるので、記録と一緒に成り立たせる操作のトランザクションの中で呼ぶ
     */
    public static function record(User $user, PasswordResetEventType $type, ?User $issuedBy = null): self
    {
        $event = new self;
        $event->forceFill(['user_id' => $user->id, 'type' => $type, 'issued_by_user_id' => $issuedBy?->id, 'occurred_at' => now()])->save();

        return $event;
    }

    /**
     * この人へ、オーナーか端末が代わりにリンクを出した最後の記録の番号（無ければ 0）
     */
    public static function lastIssuedId(User $user): int
    {
        return self::query()->where('user_id', $user->id)->where('type', PasswordResetEventType::LinkIssued)->orderByDesc('id')->first(['id'])->id ?? 0;
    }

    /**
     * 人と種類ごとに、最後の1件だけを、出した人の氏名と一緒に読む（人数が増えても、問い合わせの数は同じ）
     *
     * @return Collection<int, self>
     */
    public static function latestOfEachType(): Collection
    {
        return self::query()->whereIn('id', self::query()->selectRaw('MAX(id)')->groupBy('user_id', 'type'))
            ->with(['issuedBy' => fn ($query) => $query->select(['id', 'name'])])->get();
    }

    /**
     * 属性の型変換の定義
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => PasswordResetEventType::class,
            'occurred_at' => 'datetime',
        ];
    }
}
