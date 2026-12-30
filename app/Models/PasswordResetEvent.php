<?php

namespace App\Models;

use App\Enums\PasswordResetEventType;
use Database\Factories\PasswordResetEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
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
     * 今の時刻で1件残す。残せなければ例外になるので、記録と一緒に成り立たせる操作のトランザクションの中で呼ぶ
     */
    public static function record(User $user, PasswordResetEventType $type): self
    {
        $event = new self;
        $event->forceFill(['user_id' => $user->id, 'type' => $type, 'occurred_at' => now()])->save();

        return $event;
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
