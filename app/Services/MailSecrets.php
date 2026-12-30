<?php

namespace App\Services;

use Illuminate\Support\Str;
use SensitiveParameter;
use Throwable;

/**
 * メールの設定にある秘密の値を、端末に出す文から除く（ExecPlan 026 U2）。
 * 送信サーバーの応答は、受け取った認証の値をそのまま返すことがある
 */
final class MailSecrets
{
    private const MASK = '（伏せた値）';

    private const MAX_CHARACTERS = 1000;

    private const SECRET_KEY = '/password|secret|token|key/i';

    public static function redact(#[SensitiveParameter] string $text): string
    {
        $secrets = self::secrets();
        // 認証の値は、SMTP では base64 で送る
        $text = (string) preg_replace_callback(
            '~[A-Za-z0-9+/]{4,}={0,2}~',
            fn (array $matches): string => self::encodes($matches[0], $secrets) ? self::MASK : $matches[0],
            $text,
        );
        $text = str_replace($secrets, self::MASK, $text);

        // 応答の制御文字で、端末の表示を書き換えさせない
        return Str::limit(trim((string) preg_replace('/\p{C}+/u', ' ', mb_scrub($text))), self::MAX_CHARACTERS);
    }

    /**
     * 直前に英数字が続くと、base64 の区切り（4文字ごと）がずれるので、始まりをずらした4通りで見る
     *
     * @param  list<string>  $secrets
     */
    private static function encodes(#[SensitiveParameter] string $text, #[SensitiveParameter] array $secrets): bool
    {
        foreach (range(0, 3) as $offset) {
            if (Str::contains((string) base64_decode(substr($text, $offset)), $secrets)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string> 長い順
     */
    private static function secrets(): array
    {
        $mailers = config()->array('mail.mailers');
        $manager = new OutboundMailManager(app());
        $values = [];
        $collect = function (mixed $value, int|string $key) use (&$values): void {
            if (is_scalar($value) && preg_match(self::SECRET_KEY, (string) $key) === 1) {
                $values[] = (string) $value;
            }
        };
        array_walk_recursive($mailers, $collect);
        $services = config()->array('services', []);
        array_walk_recursive($services, $collect);

        foreach ($mailers as $name => $mailer) {
            $url = is_array($mailer) ? ($mailer['url'] ?? null) : null;
            if (! is_string($url)) {
                continue;
            }
            $values[] = $url;
            $values[] = (string) parse_url($url, PHP_URL_PASS);
            try {
                $resolved = $manager->resolvedConfig((string) $name) ?? [];
                array_walk_recursive($resolved, $collect);
            } catch (Throwable) {
                // 形の正しくない URL は、全体を伏せる
            }
        }

        $values = array_values(array_unique(array_filter($values, fn (string $value): bool => $value !== '')));
        usort($values, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $values;
    }
}
