<?php

namespace App\Models;

use Database\Factories\PushSubscriptionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

// 差戻しの通知を受け取ると選んだ端末（ExecPlan 037 U2。access-control-and-roles.md「6.19」、data-model.md「3.1」）。登録の操作（RegisterPushSubscription）だけが作り、
// 作った後は変えずに、行ごと消す。一括代入できる列を持たない。配信先の URL と端末の鍵は、配列と JSON にも出さない
#[Fillable([])]
#[Hidden(['endpoint', 'p256dh', 'auth'])]
class PushSubscription extends Model
{
    /** @use HasFactory<PushSubscriptionFactory> */
    use HasFactory;

    /** 1人が受け取れる端末の数 */
    public const MAX_PER_USER = 5;

    public const UPDATED_AT = null;

    /**
     * 配信先の URL・公開の鍵・端末を見分ける乱数を、比べるためのハッシュにする
     */
    public static function fingerprint(#[\SensitiveParameter] string $value): string
    {
        return hash('sha256', $value);
    }
}
