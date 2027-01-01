<?php

namespace App\Actions;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;
use Throwable;

/**
 * 利用者が送ったファイルを、非公開のディスクに置くことと消すこと（hosting-and-operations-constraints.md「3.3」）。Laravel は、どちらの失敗も
 * 例外でなく戻り値で返すことがあるので、置けたか・無くなったかを確かめて返す。記録と、失敗をどう伝えるかは、呼ぶ側が決める
 */
final class StoredFile
{
    /**
     * 書いて、置かれた大きさを返す（書けなければ null）。容量が足りないときなどは、途中まで書いて成功を返すことがあるので、置かれたものを測る
     *
     * @param  UploadedFile|string  $file  送られたファイルか、中身（デモのサンプル）
     */
    public static function put(string $disk, string $path, UploadedFile|string $file): ?int
    {
        try {
            $storage = Storage::disk($disk);

            $isPut = is_string($file) ? $storage->put($path, $file) : $storage->putFileAs(dirname($path), $file, basename($path)) !== false;

            return $isPut ? $storage->size($path) : null;
        } catch (FilesystemException) {
            // ルート（ディスクを用意するとき）やその下のディレクトリを作れないときと、置いたものを測れないときは、戻り値でなく例外になる
            return null;
        }
    }

    /**
     * ファイルを消し、無くなったと言えるか。もとから無ければ、消せたものとする。Laravel の local のディスクは、置き場所のディレクトリに
     * 入れずファイルが見えないときも消せたと返すので、入れるかも見る。例外は投げない
     */
    public static function delete(string $disk, string $path): bool
    {
        try {
            $storage = Storage::disk($disk);

            return $storage->delete($path) && self::canEnterDirectoryOf($storage->path($path));
        } catch (Throwable) {
            // 置き場所のルートを用意できないときなどは、例外になる
            return false;
        }
    }

    /**
     * $path の有無を確かめられるか。上へたどって最初に見えたディレクトリに入れれば、その下に見えないものは、本当に無い。
     * 入れないディレクトリの中は、ディレクトリも見えない
     */
    private static function canEnterDirectoryOf(string $path): bool
    {
        clearstatcache();
        do {
            $path = dirname($path);
        } while (! is_dir($path) && $path !== dirname($path));

        return is_executable($path);
    }
}
