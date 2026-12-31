<?php

namespace Tests\Support;

use App\Models\PushSubscription;
use App\Services\Base64Url;
use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * 通知を受け取る端末の役（ExecPlan 037 U4）。端末の鍵を持ち、届いた中身を解く（RFC 8291、RFC 8188 の aes128gcm）
 */
final class PushReceiver
{
    /** P-256 の公開の点（65バイト）の前に付けると、OpenSSL が読める公開の鍵になる */
    private const SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    private function __construct(public readonly PushSubscription $subscription, private readonly OpenSSLAsymmetricKey $key, private readonly string $point, private readonly string $auth) {}

    /**
     * その人の端末を、今の公開の鍵で登録する
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function register(int $userId, string $endpoint, array $attributes = []): self
    {
        $receiver = self::make($userId, $endpoint, $attributes);
        $receiver->subscription->save();

        return $receiver;
    }

    /**
     * 登録を保存しない。画面から登録させるときに使う
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function make(int $userId, string $endpoint, array $attributes = []): self
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        if ($key === false || ! is_array($details) || ! is_array($details['ec'] ?? null) || ! is_string($details['ec']['x'] ?? null) || ! is_string($details['ec']['y'] ?? null)) {
            throw new RuntimeException('端末の鍵を作れない');
        }
        $point = "\x04".str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT).str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
        $auth = random_bytes(16);
        $subscription = PushSubscription::factory()->makeOne([
            'user_id' => $userId,
            'endpoint' => $endpoint,
            'endpoint_hash' => PushSubscription::fingerprint($endpoint),
            'p256dh' => Base64Url::encode($point),
            'auth' => Base64Url::encode($auth),
            'server_key_hash' => PushSubscription::fingerprint(config()->string('web_push.public_key')),
            ...$attributes,
        ]);

        return new self($subscription, $key, $point, $auth);
    }

    /**
     * ブラウザが画面に渡す、端末の鍵（FakePushBrowser の keys）
     *
     * @return array{p256dh: string, auth: string}
     */
    public function browserKeys(): array
    {
        return ['p256dh' => $this->subscription->p256dh, 'auth' => $this->subscription->auth];
    }

    /**
     * 届いた本文を解いた中身
     */
    public function decrypt(string $body): string
    {
        $salt = substr($body, 0, 16);
        $sender = substr($body, 21, ord($body[20]));
        $peer = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode(hex2bin(self::SPKI_PREFIX).$sender))."-----END PUBLIC KEY-----\n");
        $shared = $peer === false ? false : openssl_pkey_derive($peer, $this->key, 32);
        if ($shared === false) {
            throw new RuntimeException('送り手の鍵を読めない');
        }
        $material = hash_hkdf('sha256', $shared, 32, "WebPush: info\0".$this->point.$sender, $this->auth);
        $key = hash_hkdf('sha256', $material, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $material, 12, "Content-Encoding: nonce\0", $salt);
        $sealed = substr($body, 21 + strlen($sender));
        $plain = openssl_decrypt(substr($sealed, 0, -16), 'aes-128-gcm', $key, OPENSSL_RAW_DATA, $nonce, substr($sealed, -16));
        if ($plain === false) {
            throw new RuntimeException('中身を解けない');
        }

        // 末尾は、終わりの印（0x02）と、長さを隠す詰め物
        return substr(rtrim($plain, "\0"), 0, -1);
    }
}
