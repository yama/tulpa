<?php

namespace App\Actions;

use App\Enums\PushFailureKind;
use App\Enums\UserRole;
use App\Models\Engineer;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\PushEndpoint;
use App\Services\PushSender;
use App\Services\WebPushSettings;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;
use Throwable;

/**
 * 稼働報告を差し戻された契約のエンジニア本人へ、受け取ると選んだ端末に通知を送る（ExecPlan 037 U4。access-control-and-roles.md「6.19」）。
 *
 * - 差戻しが確定した後、応答を返した後に呼ぶ。トランザクションの中から呼ばない。失敗しても例外を投げず、差戻しは成功のまま
 * - 本番以外では、設定によらず外へ送らない
 * - 1台ずつ順に、1通だけ送る。送り直さない。始めて TIME_LIMIT 秒を過ぎたら、残りへは送り始めない
 * - 登録は、送る直前に1件ずつ読み直して確かめる。もう届かない登録は消す
 * - ログに残すのは、登録の id・失敗の種類・状態の番号だけ
 */
final class SendReturnNotice
{
    private const TIME_LIMIT = 10;

    public function __construct(private readonly Application $app, private readonly WebPushSettings $settings, private readonly PushSender $sender) {}

    /**
     * @param  int  $contractId  差し戻された稼働報告の契約
     */
    public function handle(int $contractId): void
    {
        try {
            $vapid = $this->settings->vapid();
            $userId = $vapid === null ? null : Engineer::query()->whereRelation('contracts', 'id', $contractId)->value('user_id');
            if ($vapid === null || ! is_int($userId)) {
                return;
            }

            $subscriptions = PushSubscription::query()->where('user_id', $userId)->orderBy('id')->get(['id']);
            if ($subscriptions->isNotEmpty() && ! $this->app->isProduction()) {
                Log::info('本番の環境でないので、差戻しの通知を送らなかった');

                return;
            }

            $startedAt = hrtime(true);
            foreach ($subscriptions as $subscription) {
                if (hrtime(true) - $startedAt >= self::TIME_LIMIT * 1_000_000_000) {
                    self::log($subscription->id, PushFailureKind::OutOfTime, null);

                    continue;
                }
                $this->notify($subscription->id, $userId, $vapid);
            }
        } catch (Throwable $exception) {
            Log::error('差戻しの通知を送る処理が途中で止まった', ['exception' => $exception::class, 'code' => $exception->getCode()]);
        }
    }

    /**
     * @param  array{subject: string, publicKey: string, privateKey: string}  $vapid
     */
    private function notify(int $id, int $userId, #[SensitiveParameter] array $vapid): void
    {
        try {
            $subscription = PushSubscription::query()->whereKey($id)->where('user_id', $userId)->first();
            $user = User::query()->whereKey($userId)->first(['id', 'role', 'is_active']);
            // エンジニアは今の規則では無効にならない。isDeactivated() は、規則が変わったときの備え
            if ($subscription === null || $user?->role !== UserRole::Engineer || $user->isDeactivated()) {
                return;
            }

            [$failure, $status] = match (true) {
                $subscription->server_key_hash !== PushSubscription::fingerprint($vapid['publicKey']) => [PushFailureKind::OldKey, null],
                ! PushEndpoint::isAllowed($subscription->endpoint) => [PushFailureKind::NotAllowed, null],
                default => $this->sender->send($subscription, $vapid),
            };
            if ($failure === null) {
                return;
            }

            self::log($id, $failure, $status);
            if ($failure->isPermanent()) {
                // 通信の間に持ち主が替わったものは残す。登録し直した端末は、新しい id になる
                PushSubscription::query()->whereKey($id)->where('user_id', $userId)->delete();
            }
        } catch (Throwable) {
            // DB の例外の文には、値が入りうる。残りの端末へは続ける
            self::log($id, PushFailureKind::Error, null);
        }
    }

    private static function log(int $id, PushFailureKind $kind, ?int $status): void
    {
        Log::warning('差戻しの通知を送れなかった', ['push_subscription_id' => $id, 'kind' => $kind->name, 'status' => $status]);
    }
}
