<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use SensitiveParameter;
use Throwable;

/**
 * 同じメールアドレスへ自動で送る受付完了メールの上限（ExecPlan 033 U2。access-control-and-roles.md「6.15」、open-questions.md「2.20」）。
 * 最初の登録から24時間に2通まで。送れなかった分も数え、送れない設定の間の登録は数えない。
 *
 * - 登録のロックの中で呼ぶ（RegisterEngineerLead）。既定の file のキャッシュは、足す操作が「読んでから書く」形で、同時に足すと数え落とすため
 * - メールアドレスはハッシュだけをキーにし、大文字と小文字は区別しない。見込みエンジニアと User は調べない
 */
final class RegistrationAcknowledgementLimit
{
    public const MAX = 2;

    private const DECAY_SECONDS = 86400;

    public function __construct(private readonly MailSettings $mail) {}

    /**
     * 登録を1件数え、足した後の数を返す。上限に達したかは、ここでは判定しない（応答の後に見る）
     *
     * @return int|null 送れない設定で数えなかったときは 0。数えられなかったときは null（登録は確定しているので、例外にしない）
     */
    public function count(#[SensitiveParameter] string $email): ?int
    {
        try {
            if (! $this->mail->isSendable()) {
                return 0;
            }
            $count = RateLimiter::hit(self::key($email), self::DECAY_SECONDS);

            // キャッシュの種類によっては、足せなかったときに例外にならず 0 になる。上限を素通りさせない
            return $count > 0 ? $count : null;
        } catch (Throwable $exception) {
            // 例外の文には、キャッシュの場所などが入りうるので、種類だけを残す
            Log::error('受付完了メールの回数を数えられなかった', ['exception_type' => $exception::class]);

            return null;
        }
    }

    /**
     * 回数のキー
     */
    public static function key(#[SensitiveParameter] string $email): string
    {
        return 'registration-acknowledgement|'.hash('sha256', Str::lower($email));
    }
}
