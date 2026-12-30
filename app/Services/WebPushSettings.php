<?php

namespace App\Services;

use App\Exceptions\LinkNotIssuableException;
use SensitiveParameter;

/**
 * 差戻しのプッシュ通知を「使える設定」かの判定（ExecPlan 037 U1。access-control-and-roles.md「6.19」）。
 *
 * - 鍵の形と、本番の APP_URL だけを見る。公開と秘密の鍵が組になっているかは見ない
 * - 本番以外でも、鍵の形が正しければ「使える」。本番以外で外へ送らない守りは、送信の側が持つ
 */
final class WebPushSettings
{
    public const HTTPS_REFUSAL = '本番の URL が https:// で始まる設定になっていないので、差戻しの通知を使えません。HTTPS で公開し、.env の APP_URL を https:// で始まる URL に直してください。';

    public const LOCALHOST_REFUSAL = '本番の URL のホストが localhost のままなので、差戻しの通知を使えません。.env の APP_URL を、実際に公開している URL に直してください。';

    private const PUBLIC_KEY_BYTES = 65;

    private const PRIVATE_KEY_BYTES = 32;

    public function __construct(private readonly LinkIssuance $links) {}

    public function isUsable(): bool
    {
        return $this->refusals() === [];
    }

    /**
     * 使えない理由と直し方のすべて。使えるなら空。鍵の値は含まない
     *
     * @return list<string>
     */
    public function refusals(): array
    {
        return array_values(array_filter([
            $this->keyRefusal('WEB_PUSH_PUBLIC_KEY', $this->publicKey(), self::PUBLIC_KEY_BYTES),
            $this->keyRefusal('WEB_PUSH_PRIVATE_KEY', $this->privateKey(), self::PRIVATE_KEY_BYTES),
            $this->links->refusal() === null ? null : self::HTTPS_REFUSAL,
            $this->isLocalhost() ? self::LOCALHOST_REFUSAL : null,
        ]));
    }

    /**
     * 鍵がどちらか1つでも書かれているか（形は問わない）。鍵を作り直す前の確認に使う
     */
    public function hasAnyKey(): bool
    {
        return ! $this->isBlank($this->publicKey()) || ! $this->isBlank($this->privateKey());
    }

    private function publicKey(): mixed
    {
        return config('web_push.public_key');
    }

    private function privateKey(): mixed
    {
        $key = config('web_push.private_key');

        return $key instanceof WebPushPrivateKey ? $key->reveal() : null;
    }

    private function keyRefusal(string $name, #[SensitiveParameter] mixed $key, int $bytes): ?string
    {
        if ($this->isBlank($key)) {
            return ".env の {$name} が空です。php artisan tulpa:web-push-keys で鍵を作り、出た2行を .env に貼ってください。";
        }
        if (! $this->isBase64UrlOf($key, $bytes)) {
            return ".env の {$name} の形が正しくありません（{$bytes} バイトの値を base64url で書いたものではありません）。鍵を作ったときに出た2行を、欠けや空白が無いように貼り直してください。";
        }

        return null;
    }

    private function isBlank(#[SensitiveParameter] mixed $key): bool
    {
        return $key === null || $key === '';
    }

    /**
     * 戻してから書き直し、元と同じになるものだけを通す（+ / = や空白の混じったものと、同じ鍵の別の綴りを断る）
     */
    private function isBase64UrlOf(#[SensitiveParameter] mixed $key, int $bytes): bool
    {
        if (! is_string($key)) {
            return false;
        }
        $decoded = base64_decode(strtr($key, '-_', '+/'), true);

        return $decoded !== false
            && strlen($decoded) === $bytes
            && rtrim(strtr(base64_encode($decoded), '+/', '-_'), '=') === $key;
    }

    private function isLocalhost(): bool
    {
        try {
            $this->links->assertNotLocalhost();
        } catch (LinkNotIssuableException) {
            return true;
        }

        return false;
    }
}
