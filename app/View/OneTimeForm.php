<?php

namespace App\View;

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;

/**
 * 1回だけ受け付けるフォームの印（ExecPlan 023 U2）。送信への応答をそのまま画面に出すと、読み込み直したときに同じ送信がもう一度届くので、
 * 済んだ送信を見分ける。
 *
 * - 画面を出すたびに open() で印を作り、フォームに入れて送る。成功したら close() で消し、印の無い送信は受け付けない
 * - 使った印でなく、まだ使っていない印をセッションに残す。セッションが消えたときに、受け付けない側に倒れる
 * - 印は、画面の数を区切って新しいものだけを残す（開いただけの画面で増え続けないように）
 */
final class OneTimeForm
{
    /** フォームの隠し欄の名前 */
    public const FIELD = 'form_key';

    private const SESSION_KEY = 'one_time_forms';

    /** 同時に開いておける画面の数 */
    private const MAX_OPEN = 20;

    public static function open(Session $session): string
    {
        $key = Str::random(40);
        $session->put(self::SESSION_KEY, array_slice([...self::keys($session), $key], -self::MAX_OPEN));

        return $key;
    }

    public static function isOpen(Session $session, mixed $key): bool
    {
        return in_array($key, self::keys($session), true);
    }

    public static function close(Session $session, mixed $key): void
    {
        $session->put(self::SESSION_KEY, array_values(array_filter(self::keys($session), fn (mixed $open): bool => $open !== $key)));
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function keys(Session $session): array
    {
        $keys = $session->get(self::SESSION_KEY, []);

        return is_array($keys) ? $keys : [];
    }
}
