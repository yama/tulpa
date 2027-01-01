<?php

namespace App\Services;

use App\Models\DemoRun;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 今、デモ中か（access-control-and-roles.md「6.21」。ExecPlan 040 U1）。印を読むのはここだけにする。
 *
 * - 呼ぶたびに DB を読み、結果を覚えない。同じプロセスが要求をまたいで動いても、始めた後とリセットした後に、前の答えを返さない
 * - 読めないとき（DB の失敗）、isActive() と current() は例外をそのまま投げる（画面は止まり、登録は受け付けない）。sendingRefusal() だけは、読めなければ
 *   送らない側へ倒す
 */
final class DemoMode
{
    /** メールとプッシュ通知を、外へ送らない理由 */
    public const SENDING_REFUSAL = 'デモの間は、メールも通知も外へ送りません。送りたいときは、オーナーがデモをリセットしてください。';

    public const UNREADABLE_REFUSAL = 'デモ中かを確かめられないので、メールも通知も外へ送りません。データベースにつながるかと、php artisan migrate が済んでいるかを確かめてください。';

    public function isActive(): bool
    {
        return DemoRun::query()->exists();
    }

    /**
     * 今のデモの印（デモ中でなければ null）
     */
    public function current(): ?DemoRun
    {
        return DemoRun::query()->first();
    }

    /**
     * 送れない理由の並びが、デモに関わるものか（デモの間か、デモ中かを読めない）。.env を直しても送れるようにはならない
     *
     * @param  list<string>  $refusals  MailSettings::refusals() など
     */
    public static function isReasonOf(array $refusals): bool
    {
        return array_intersect([self::SENDING_REFUSAL, self::UNREADABLE_REFUSAL], $refusals) !== [];
    }

    /**
     * 外へ送らない理由（送ってよければ null）。メールもプッシュ通知も、送る前に、そのつどこれを見る
     */
    public function sendingRefusal(): ?string
    {
        try {
            return $this->isActive() ? self::SENDING_REFUSAL : null;
        } catch (Throwable $exception) {
            // ログも書けないことがある。送らないことは変えない
            rescue(fn () => Log::error('デモ中かを読めないので、メールも通知も送らない', ['exception' => $exception::class, 'code' => $exception->getCode()]), report: false);

            return self::UNREADABLE_REFUSAL;
        }
    }
}
