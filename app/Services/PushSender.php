<?php

namespace App\Services;

use App\Enums\PushFailureKind;
use App\Models\PushSubscription;
use GuzzleHttp\Psr7\HttpFactory;
use Minishlink\WebPush\ContentEncoding;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use SensitiveParameter;
use Throwable;

/**
 * 1台の端末へ、差戻しの通知を1通送る（ExecPlan 037 U4。access-control-and-roles.md「6.19」）。
 *
 * - 送る中身は、暗号化した種類だけ。文は端末の側（public/push-worker.js）が持つ
 * - 失敗は例外でなく、種類と番号で返す。ライブラリと HTTP クライアントの例外の文・トレース・応答には、配信先の URL・端末の鍵・秘密の鍵が入りうるので、外へ出さない
 */
final class PushSender
{
    /** 送る中身。通知の種類を足すときに、端末の側が見分けるための印 */
    private const PAYLOAD = '{"type":"work_report_returned"}';

    /** 端末につながらないとき、配信先が預かる長さ（秒） */
    private const TTL = 24 * 60 * 60;

    /** まだ届いていない前の通知があれば、新しい1通に置き換えてもらう印 */
    private const TOPIC = 'work-report-returned';

    public function __construct(private readonly PushHttpClient $client) {}

    /**
     * @param  array{subject: string, publicKey: string, privateKey: string}  $vapid  WebPushSettings::vapid()
     * @return array{PushFailureKind|null, int|null} 失敗の種類（届いたなら null）と、応答の状態の番号（応答が無ければ null）
     */
    public function send(PushSubscription $subscription, #[SensitiveParameter] array $vapid): array
    {
        try {
            $factory = new HttpFactory;
            $report = (new WebPush(['VAPID' => $vapid], ['TTL' => self::TTL, 'topic' => self::TOPIC], $this->client, $factory, $factory))->sendOneNotification(
                new Subscription($subscription->endpoint, $subscription->p256dh, $subscription->auth, ContentEncoding::aes128gcm),
                self::PAYLOAD,
            );
            $status = $report->getResponse()?->getStatusCode();

            return [$status === null ? PushFailureKind::Undelivered : PushFailureKind::fromStatus($status), $status];
        } catch (Throwable) {
            return [PushFailureKind::Error, null];
        }
    }
}
