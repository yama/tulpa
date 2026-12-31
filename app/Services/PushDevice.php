<?php

namespace App\Services;

use App\Models\PushSubscription;
use Illuminate\Contracts\Cookie\Factory as CookieFactory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * 端末（ブラウザ1つか、ホーム画面に追加したアプリ1つ）を見分けるクッキー（ExecPlan 037 U2。access-control-and-roles.md「6.19」）。
 *
 * セッションが切れた後にも、その端末の登録を見つけるために置く。値は登録のときに作る乱数で、DB にはハッシュだけを持つ。
 * 端末を見分けるだけで、これで誰かとしてログインできることは無い
 */
final class PushDevice
{
    public const COOKIE = 'push_device';

    private const TOKEN_LENGTH = 64;

    /** クッキーの期限（分）。400日は、ブラウザが認める上限 */
    private const LIFETIME_MINUTES = 400 * 24 * 60;

    public function __construct(private readonly CookieFactory $cookies) {}

    public static function newToken(): string
    {
        return Str::random(self::TOKEN_LENGTH);
    }

    /**
     * 要求に付いた、この端末の乱数（無いか、形が違えば null）
     */
    public static function token(Request $request): ?string
    {
        $token = $request->cookie(self::COOKIE);

        return is_string($token) && strlen($token) === self::TOKEN_LENGTH && ctype_alnum($token) ? $token : null;
    }

    /**
     * この端末の登録を探すためのハッシュ（乱数が無ければ null）
     */
    public static function hash(Request $request): ?string
    {
        $token = self::token($request);

        return $token === null ? null : PushSubscription::fingerprint($token);
    }

    /**
     * 応答に付けるクッキー。画面の JavaScript からは読めない。パスとドメインは、セッションのクッキーと同じ
     */
    public function cookie(Request $request, #[SensitiveParameter] string $token): Cookie
    {
        // HTTPS をプロキシが終端する環境では、要求が HTTPS と分からないので、公開の URL も見る
        $secure = $request->isSecure() || config('session.secure') === true || str_starts_with(config()->string('app.url'), 'https://');

        return $this->cookies->make(self::COOKIE, $token, self::LIFETIME_MINUTES, null, null, $secure, true, false, 'lax');
    }

    /**
     * 本人がこの端末でやめた後の応答に、クッキーの消去を付ける。前の人の登録が残っていれば（ログインのときに消せなかった）、ログアウトか次のログインで
     * 消せるように、クッキーを残す
     */
    public function release(Request $request, RedirectResponse $response): RedirectResponse
    {
        $hash = self::hash($request);

        return $hash !== null && PushSubscription::query()->where('device_hash', $hash)->exists() ? $response : $response->withCookie($this->forget());
    }

    /**
     * クッキーを消す応答
     */
    public function forget(): Cookie
    {
        return $this->cookies->forget(self::COOKIE);
    }
}
