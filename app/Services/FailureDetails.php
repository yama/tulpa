<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\View\ViewException;
use Throwable;

/**
 * エラーの知らせに書いてよいことだけを、例外から取り出したもの（ExecPlan 041 U2。access-control-and-roles.md「6.22」）。
 * 例外の文・引数・呼び出しの記録は、ここで捨てる。例外そのものを持たないので、後の処理から漏れない
 */
final readonly class FailureDetails
{
    /** 書く元の例外の数。長くつながった例外で、メールが長くならないようにする */
    private const MAX_CAUSES = 5;

    private const OUTSIDE = 'Tulpa の外のファイル';

    /**
     * @param  non-empty-list<string>  $types  例外のクラス名。2つ目からは、元の例外（多ければ切り、最後を「ほか」にする）
     * @param  string  $place  Tulpa の置き場所からの相対パスと行
     * @param  string  $key  同じ障害かを見分ける値。サーバーの中だけで使う
     * @param  string|null  $route  ルートの定義の形（{token} などのまま）。決まっていなければ null
     */
    private function __construct(
        public array $types,
        public string $place,
        public string $key,
        public CarbonImmutable $occurredAt,
        public ?string $route,
    ) {}

    public static function of(Throwable $exception, ?string $route): self
    {
        $types = [self::typeOf($exception)];
        for ($cause = $exception->getPrevious(); $cause !== null; $cause = $cause->getPrevious()) {
            if (count($types) > self::MAX_CAUSES) {
                $types[] = 'ほか';

                break;
            }
            $types[] = self::typeOf($cause);
        }
        $place = self::placeOf($exception);

        return new self($types, $place ?? self::OUTSIDE, $types[0].'|'.($place ?? "{$exception->getFile()}:{$exception->getLine()}"), CarbonImmutable::now(), $route);
    }

    /**
     * 例外のクラス名。名前の無いクラスでは、後ろに付くファイルの絶対パスを除く
     */
    public static function typeOf(Throwable $exception): string
    {
        return Str::before($exception::class, "\0");
    }

    /**
     * 発生場所か呼び出しの記録のうち、vendor/ の外で最初の Tulpa のファイル。無ければ発生場所（Tulpa の外なら null）
     */
    private static function placeOf(Throwable $exception): ?string
    {
        // Blade は例外を包み直す。画面の部品の中のどこかは、元の例外の記録にしか無い
        while ($exception instanceof ViewException && $exception->getPrevious() !== null) {
            $exception = $exception->getPrevious();
        }

        // 記録は内側から外側へ並ぶ。どの処理でも、いちばん外は public/index.php か artisan
        $origin = ['file' => $exception->getFile(), 'line' => $exception->getLine()];
        foreach ([$origin, ...$exception->getTrace()] as $frame) {
            $file = self::relative($frame['file'] ?? '');
            if ($file !== null && ! str_starts_with($file, 'vendor/')) {
                return $file.':'.($frame['line'] ?? 0);
            }
        }
        $file = self::relative($origin['file']);

        return $file === null ? null : "{$file}:{$origin['line']}";
    }

    private static function relative(string $file): ?string
    {
        $root = base_path().'/';

        return str_starts_with($file, $root) ? substr($file, strlen($root)) : null;
    }
}
