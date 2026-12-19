<?php

namespace Tests\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * リポジトリのルートとファイルの一覧を、Laravel を起動せずに得る（Arch のテストは Laravel のアプリを起動しない）。
 */
final class RepositoryFiles
{
    /** リポジトリのルート（このファイルは tests/Support/ にある） */
    public static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /** ルートからの相対パスを絶対パスにする */
    public static function path(string $relative): string
    {
        return self::root().'/'.ltrim($relative, '/');
    }

    /**
     * ディレクトリの下のすべてのファイル（ドットで始まるものを含む。並びはパスの順）。ディレクトリが無ければ例外。
     *
     * @return list<string> ルートからの相対パス
     */
    public static function files(string $relativeDirectory): array
    {
        $directory = self::path($relativeDirectory);
        if (! is_dir($directory)) {
            throw new RuntimeException("{$relativeDirectory} がディレクトリでない");
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $files[] = substr($file->getPathname(), strlen(self::root()) + 1);
            }
        }
        sort($files);

        return $files;
    }

    /** ファイルの中身（読めなければ例外） */
    public static function contents(string $relative): string
    {
        $contents = file_get_contents(self::path($relative));
        if ($contents === false) {
            throw new RuntimeException("{$relative} を読めない");
        }

        return $contents;
    }
}
