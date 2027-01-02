<?php

namespace Tests\Support;

use App\Services\FirstOwnerPassphrase;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * 最初のオーナーを作る画面の合言葉のファイルを、テストの一時の場所で見る（ExecPlan 043）。TestCase が、置き場をここへ替える
 */
final class FirstOwnerFile
{
    /** 試しの値（形の正しいもの） */
    public const VALUE = 'Tameshi0Aikotoba0Tameshi0Aikotoba0Tameshi';

    /**
     * このプロセスの置き場。無ければ作る
     */
    public static function directory(): string
    {
        $directory = self::root();
        File::ensureDirectoryExists($directory);

        return $directory;
    }

    public static function path(): string
    {
        return self::directory().'/'.basename(FirstOwnerPassphrase::PATH);
    }

    public static function exists(): bool
    {
        clearstatcache();

        return file_exists(self::path());
    }

    /**
     * ファイルに書いてある値。導入者と同じく、ファイルを開いて「合言葉: 」の後ろを写す
     */
    public static function value(): string
    {
        $lines = array_values(array_filter(explode("\n", File::get(self::path())), fn (string $line): bool => str_starts_with($line, '// 合言葉: ')));

        return count($lines) === 1 ? substr($lines[0], strlen('// 合言葉: ')) : throw new RuntimeException('値の行が1つでない');
    }

    public static function put(string $value = self::VALUE): void
    {
        File::put(self::path(), "<?php\n// 合言葉: {$value}\n");
    }

    /**
     * 置き場にあるもの（書きかけを含む）
     *
     * @return list<string>
     */
    public static function names(): array
    {
        return array_values(array_diff(scandir(self::directory()) ?: [], ['.', '..']));
    }

    /**
     * 置き場の権限を $mode にして $run を実行し、元に戻す。権限の効かない利用者（root）で実行すると失敗にする
     *
     * @template T
     *
     * @param  \Closure(): T  $run
     * @return T
     */
    public static function withMode(int $mode, \Closure $run): mixed
    {
        $directory = self::directory();
        chmod($directory, $mode);
        clearstatcache();
        try {
            if (is_writable($directory)) {
                throw new RuntimeException('権限の効く利用者で実行する（-u sail）');
            }

            return $run();
        } finally {
            chmod($directory, 0755);
            clearstatcache();
        }
    }

    public static function clean(): void
    {
        if (is_dir(self::root())) {
            File::deleteDirectory(self::root());
        }
    }

    private static function root(): string
    {
        return sys_get_temp_dir().'/tulpa-first-owner-'.getmypid();
    }
}
