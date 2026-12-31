<?php

namespace Tests\Support;

use App\Services\Base64Url;
use App\Services\PushDevice;
use App\Services\WebPushPrivateKey;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Arr;
use Illuminate\Testing\TestResponse;
use Minishlink\WebPush\VAPID;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpFoundation\Response;

use function Pest\Laravel\call;

/**
 * 差戻しの通知を受け取る端末のテストの道具（ExecPlan 037 U2）。鍵は、書き込まずにその場で作る
 */
final class PushDevices
{
    public const PATH = '/engineer/profile/push-subscription';

    public const ALL_PATH = '/engineer/profile/push-subscriptions';

    /**
     * 通知を使える設定にし、公開の鍵を返す
     */
    public static function configure(): string
    {
        $keys = VAPID::createVapidKeys();
        $public = Arr::string($keys, 'publicKey');
        config(['web_push' => ['public_key' => $public, 'private_key' => new WebPushPrivateKey(Arr::string($keys, 'privateKey'))]]);

        return $public;
    }

    /**
     * ブラウザが送る、登録の内容
     *
     * @return array{endpoint: string, p256dh: string, auth: string, server_key: string}
     */
    public static function input(string $endpoint = 'https://fcm.googleapis.com/fcm/send/x'): array
    {
        return [
            'endpoint' => $endpoint,
            'p256dh' => Base64Url::encode("\x04".random_bytes(64)),
            'auth' => Base64Url::encode(random_bytes(16)),
            'server_key' => config()->string('web_push.public_key'),
        ];
    }

    /**
     * この端末のクッキー（$token）を付けて、登録を送る
     *
     * @param  array<string, mixed>|string  $input  文字列なら、本文をそのまま送る
     * @return TestResponse<Response>
     */
    public static function register(array|string $input, ?string $token = null): TestResponse
    {
        return self::send('POST', self::PATH, $token, is_string($input) ? $input : json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /**
     * どの文字列も入っていないこと。Pest の not->toContain() に並べると、全部が入っているときしか落ちない
     *
     * @param  list<string>  $needles
     */
    public static function assertHasNone(string $text, array $needles): void
    {
        foreach ($needles as $needle) {
            Assert::assertStringNotContainsString($needle, $text);
        }
    }

    /**
     * @return TestResponse<Response>
     */
    public static function stop(string $path, ?string $token = null): TestResponse
    {
        return self::send('DELETE', $path, $token);
    }

    /**
     * @return TestResponse<Response>
     */
    public static function logout(?string $token = null): TestResponse
    {
        return self::send('POST', '/logout', $token);
    }

    /**
     * @return TestResponse<Response>
     */
    public static function profile(?string $token = null): TestResponse
    {
        return self::send('GET', '/engineer/profile', $token);
    }

    /**
     * 応答が置いた、この端末の乱数
     *
     * @param  TestResponse<Response>  $response
     */
    public static function token(TestResponse $response): string
    {
        return (string) $response->getCookie(PushDevice::COOKIE)?->getValue();
    }

    /**
     * @return TestResponse<Response>
     */
    private static function send(string $method, string $path, ?string $token, ?string $body = null): TestResponse
    {
        $cookies = $token === null ? [] : [PushDevice::COOKIE => encrypt(CookieValuePrefix::create(PushDevice::COOKIE, app(Encrypter::class)->getKey()).$token, false)];
        $headers = $body === null ? [] : ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

        return call($method, $path, [], $cookies, [], $headers, $body);
    }
}
