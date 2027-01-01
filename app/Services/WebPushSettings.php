<?php

namespace App\Services;

use Jose\Component\Core\JWK;
use Jose\Component\Core\Util\ECKey;
use SensitiveParameter;

/**
 * 差戻しのプッシュ通知を「使える設定」かの判定（ExecPlan 037 U1。access-control-and-roles.md「6.19」）。
 *
 * - 鍵の形、公開と秘密の鍵が組になっているか、本番の APP_URL を見る。組かは、署名して確かめる（通信はしない。1回に数ミリ秒）
 * - 本番以外でも、鍵の形が正しければ「使える」。本番以外で外へ送らない守りは、送信の側が持つ
 * - デモの間は、鍵があっても使えない（ExecPlan 040 U2。同「6.21」）。送信も、受け取りの登録も、ここで止まる
 */
final class WebPushSettings
{
    public const HTTPS_REFUSAL = '本番の URL が https:// で始まる設定になっていないので、差戻しの通知を使えません。HTTPS で公開し、.env の APP_URL を https:// で始まる URL に直してください。';

    public const LOCALHOST_REFUSAL = '本番の URL のホストが localhost のままなので、差戻しの通知を使えません。.env の APP_URL を、実際に公開している URL に直してください。';

    public const PAIR_REFUSAL = '.env の WEB_PUSH_PUBLIC_KEY と WEB_PUSH_PRIVATE_KEY が、同じ回に作った組ではありません。鍵を作ったときに一緒に出た2行を、両方とも貼り直してください。';

    private const PUBLIC_KEY_BYTES = 65;

    private const PRIVATE_KEY_BYTES = 32;

    public function __construct(private readonly LinkIssuance $links, private readonly DemoMode $demo) {}

    public function isUsable(): bool
    {
        return $this->refusals() === [];
    }

    /**
     * ブラウザに渡す公開の鍵。使えない設定なら null
     */
    public function usablePublicKey(): ?string
    {
        $key = $this->publicKey();

        return is_string($key) && $this->isUsable() ? $key : null;
    }

    /**
     * 送るときに、配信先へ名乗る値（連絡先と鍵）。使えない設定なら null。秘密の鍵を含む
     *
     * @return array{subject: string, publicKey: string, privateKey: string}|null
     */
    public function vapid(): ?array
    {
        $public = $this->publicKey();
        $private = $this->privateKey();

        return is_string($public) && is_string($private) && $this->isUsable()
            ? ['subject' => config()->string('app.url'), 'publicKey' => $public, 'privateKey' => $private]
            : null;
    }

    /**
     * 使えない理由と直し方のすべて。使えるなら空。鍵の値は含まない
     *
     * @return list<string>
     */
    public function refusals(): array
    {
        $demoRefusal = $this->demo->sendingRefusal();
        if ($demoRefusal !== null) {
            return [$demoRefusal];
        }

        return array_values(array_filter([
            ...$this->keyRefusals(),
            $this->links->refusal() === null ? null : self::HTTPS_REFUSAL,
            $this->links->localhostRefusal() === null ? null : self::LOCALHOST_REFUSAL,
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

    /**
     * 組かは、両方の形が正しいときだけ見る
     *
     * @return list<string>
     */
    private function keyRefusals(): array
    {
        $public = $this->publicKey();
        $private = $this->privateKey();
        $refusals = array_values(array_filter([
            $this->keyRefusal('WEB_PUSH_PUBLIC_KEY', $public, self::PUBLIC_KEY_BYTES),
            $this->keyRefusal('WEB_PUSH_PRIVATE_KEY', $private, self::PRIVATE_KEY_BYTES),
        ]));

        return $refusals === [] && ! $this->isPair($public, $private) ? [self::PAIR_REFUSAL] : $refusals;
    }

    private function keyRefusal(string $name, #[SensitiveParameter] mixed $key, int $bytes): ?string
    {
        if ($this->isBlank($key)) {
            return ".env の {$name} が空です。php artisan tulpa:web-push-keys で鍵を作り、出た2行を .env に貼ってください。";
        }
        if (Base64Url::decode($key, $bytes) === null) {
            return ".env の {$name} の形が正しくありません（{$bytes} バイトの値を base64url で書いたものではありません）。鍵を作ったときに出た2行を、欠けや空白が無いように貼り直してください。";
        }

        return null;
    }

    private function isBlank(#[SensitiveParameter] mixed $key): bool
    {
        return $key === null || $key === '';
    }

    /**
     * 秘密の鍵で署名し、公開の鍵で検証できるか
     */
    private function isPair(mixed $public, #[SensitiveParameter] mixed $private): bool
    {
        $point = Base64Url::decode($public, self::PUBLIC_KEY_BYTES);
        // 先頭の1バイトは、X と Y の両方を書いた点である印
        if ($point === null || $point[0] !== "\x04") {
            return false;
        }

        $values = ['kty' => 'EC', 'crv' => 'P-256', 'x' => Base64Url::encode(substr($point, 1, 32)), 'y' => Base64Url::encode(substr($point, 33))];
        $signingKey = openssl_pkey_get_private(ECKey::convertPrivateKeyToPEM(new JWK([...$values, 'd' => $private])));
        $verifyingKey = openssl_pkey_get_public(ECKey::convertPublicKeyToPEM(new JWK($values)));

        return $signingKey !== false && $verifyingKey !== false
            && openssl_sign('tulpa', $signature, $signingKey, OPENSSL_ALGO_SHA256)
            && is_string($signature)
            && openssl_verify('tulpa', $signature, $verifyingKey, OPENSSL_ALGO_SHA256) === 1;
    }
}
