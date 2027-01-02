<?php

namespace App\Services;

use App\Exceptions\FirstOwnerBusyException;
use App\Exceptions\FirstOwnerExistsException;
use App\Exceptions\FirstOwnerPassphraseUnavailableException;
use ErrorException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use SensitiveParameter;
use Throwable;

/**
 * 最初のオーナーを作る画面の合言葉のファイル（ExecPlan 043。access-control-and-roles.md「6.24」）
 *
 * - ファイルから決めた形の値を読み取れなければ、何を送られても合わない。空のファイルと空の入力が一致する道を作らない
 * - 読むときは文字列として読む。require では、OPcache に前の値が残る
 * - 置くのも消すのも FirstOwnerTurn の順番の中で行う。オーナーができた後に、遅れて来た処理がファイルを作り直さない
 * - 別の名前で書き終えてから link() で置く。rename() は、既にあるファイルを上書きするので使わない
 * - ファイルの操作の失敗は、Laravel が警告を例外（ErrorException）に変える
 */
final class FirstOwnerPassphrase
{
    /** 画面と手順書に出す場所（Tulpa を置いた場所からの相対パス） */
    public const PATH = 'storage/app/first-owner-passphrase.php';

    private const LENGTH = 40;

    private const LINE = '// 合言葉: ';

    /** 32文字以上の英数字の1行。行の終わりが無ければ、途中で切れたと見る */
    private const PATTERN = '#^'.self::LINE.'([A-Za-z0-9]{32,})\r?\n#m';

    /** 同じ理由の警告を残す間隔（秒）。登録フォーム（EngineerRegistrationGuard）と同じ */
    private const WARNING_INTERVAL_SECONDS = 3600;

    private readonly string $directory;

    /**
     * @param  string|null  $directory  置き場。テストで差し替える
     */
    public function __construct(?string $directory = null)
    {
        $this->directory = $directory ?? storage_path('app');
    }

    /**
     * 合言葉のファイルが無ければ作る。戻ったとき、ファイルから値を読み取れる
     *
     * @throws FirstOwnerPassphraseUnavailableException 書けないか、読み取れない（1時間に1回だけログに残す）
     * @throws FirstOwnerExistsException
     * @throws FirstOwnerBusyException
     * @throws Throwable ログを書けない
     */
    public function prepare(): void
    {
        if ($this->isReadable()) {
            return;
        }

        try {
            FirstOwnerTurn::take(function (): void {
                // link() の使えない環境では、書いている途中のファイルが見えうる。順番の中で見直す
                if (! $this->exists()) {
                    $this->place();
                }
                if ($this->value() === null) {
                    throw FirstOwnerPassphraseUnavailableException::notWritable();
                }
            });
        } catch (FirstOwnerPassphraseUnavailableException $exception) {
            self::warn($exception->reason, '最初のオーナーを作る画面を使えない: '.$exception->getMessage());

            throw $exception;
        }
    }

    /**
     * 送られた値が合言葉と同じか。前後の空白は、受け取ったときに削られている（TrimStrings）
     *
     * @throws FirstOwnerPassphraseUnavailableException ファイルから読み取れない
     */
    public function matches(#[SensitiveParameter] string $given): bool
    {
        $value = $this->value();

        return $value !== null && hash_equals($value, $given);
    }

    /**
     * ファイルを消す。途中で止まった処理が残した、書きかけのファイルも消す。FirstOwnerTurn の順番の中で呼ぶ
     *
     * @return bool 残っていないか
     */
    public function remove(): bool
    {
        $isRemoved = true;
        foreach ([$this->path(), ...(glob("{$this->directory}/first-owner-passphrase.*.tmp.php") ?: [])] as $path) {
            $isRemoved = self::delete($path) && $isRemoved;
        }

        return $isRemoved;
    }

    private function isReadable(): bool
    {
        try {
            return $this->value() !== null;
        } catch (FirstOwnerPassphraseUnavailableException) {
            // 理由は、順番の中で見直して決める
            return false;
        }
    }

    /**
     * @return string|null ファイルが無ければ null
     *
     * @throws FirstOwnerPassphraseUnavailableException ファイルはあるが、決めた形の値がちょうど1つ無い
     */
    private function value(): ?string
    {
        if (! $this->exists()) {
            return null;
        }

        try {
            $content = (string) file_get_contents($this->path());
        } catch (ErrorException) {
            throw FirstOwnerPassphraseUnavailableException::unreadable();
        }
        if (preg_match_all(self::PATTERN, $content, $matches) !== 1) {
            throw FirstOwnerPassphraseUnavailableException::unreadable();
        }

        return $matches[1][0];
    }

    /**
     * 新しい値のファイルを置く。既にあれば上書きしない
     *
     * @throws FirstOwnerPassphraseUnavailableException 書けない
     * @throws Throwable ログを書けない
     */
    private function place(): void
    {
        $content = self::content();
        // 公開の場所を誤った環境で開かれても中身が出ないように、書きかけも .php にする
        $temporary = $this->directory.'/first-owner-passphrase.'.bin2hex(random_bytes(8)).'.tmp.php';

        try {
            self::write($temporary, $content);
            if (! $this->link($temporary) && ! $this->exists()) {
                // link() が使えない。順番の中なので、ほかの処理とは重ならない。この間に強制終了されると欠けたファイルが残るが、読み取れないので使えない。
                // 止まっても後から分かるように、書く前に残す
                self::warn('written-directly', '合言葉のファイル（'.self::PATH.'）を、link() を使えないので直に書く。途中で止まると、欠けたファイルが残ることがある。');
                self::write($this->path(), $content);
            }
        } catch (ErrorException) {
            throw FirstOwnerPassphraseUnavailableException::notWritable();
        } finally {
            self::delete($temporary);
        }
    }

    private static function content(): string
    {
        return implode("\n", [
            '<?php',
            '',
            '// Tulpa の、最初のオーナーを作る画面で使う合言葉。オーナーができると、このファイルは消える。',
            '// 次の行の「合言葉: 」の後ろだけを、画面に写す。',
            self::LINE.Str::random(self::LENGTH),
            '',
        ]);
    }

    /**
     * 同じ理由の警告を、間隔をあけて残す
     *
     * @throws Throwable ログを書けない
     */
    private static function warn(string $reason, string $message): void
    {
        $key = 'first-owner-passphrase|warned|'.$reason;
        if (! Cache::add($key, true, self::WARNING_INTERVAL_SECONDS)) {
            return;
        }

        try {
            Log::warning($message);
        } catch (Throwable $exception) {
            // 控えだけが残ると、次から何も残さずに進む
            Cache::forget($key);

            throw $exception;
        }
    }

    private function link(string $temporary): bool
    {
        // disable_functions で止められた関数は、無いのと同じになる
        if (! function_exists('link')) {
            return false;
        }

        try {
            return link($temporary, $this->path());
        } catch (ErrorException) {
            return false;
        }
    }

    /**
     * 持ち主だけが読める新しいファイルに書く。既にあれば失敗する。書き終えられなければ、書きかけを消す
     *
     * @throws ErrorException
     */
    private static function write(string $path, #[SensitiveParameter] string $content): void
    {
        // 作った瞬間から、ほかの利用者に開かせない
        $mask = umask(0077);
        try {
            $file = fopen($path, 'x');
        } finally {
            umask($mask);
        }
        if ($file === false) {
            throw new ErrorException('合言葉のファイルを開けない');
        }

        try {
            $isWritten = fwrite($file, $content) === strlen($content) && fflush($file);
            if (! (fclose($file) && $isWritten)) {
                throw new ErrorException('合言葉のファイルを書き終えられない');
            }
        } catch (Throwable $exception) {
            self::delete($path);

            throw $exception;
        }
    }

    /**
     * @return bool 残っていないか
     */
    private static function delete(string $path): bool
    {
        try {
            return ! self::isPresent($path) || unlink($path);
        } catch (ErrorException) {
            return ! self::isPresent($path);
        }
    }

    private function exists(): bool
    {
        return self::isPresent($this->path());
    }

    private static function isPresent(string $path): bool
    {
        clearstatcache(true, $path);

        // 行き先の無いシンボリックリンクも「ある」と数える
        return file_exists($path) || is_link($path);
    }

    private function path(): string
    {
        return $this->directory.'/'.basename(self::PATH);
    }
}
