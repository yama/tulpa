<?php

namespace Tests\Support;

use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * AGENTS.md「用語定義」の表の「使わない言葉」を、コードに書いていないかを検査する（ExecPlan 006 U7）。
 *
 * 語の一覧は AGENTS.md の表を実行時に読む（ここへ書き写さない）。表の1つのセルに「・」で区切って複数の語を書ける。
 * 表が見つからない・列が無い・語が0件のときは例外にする（表の形が変わって検査が素通りしないため）。
 * 英語の言い換えは AGENTS.md の表に無いので検査しない。
 */
final class Terminology
{
    /** 表のある節の見出し */
    public const SECTION = '## 用語定義';

    /** 語を読む列の見出し */
    public const COLUMN = '使わない言葉';

    /**
     * AGENTS.md の本文から「使わない言葉」の語を読む。
     *
     * @return list<string> 語（重複なし、表の順）
     */
    public static function forbiddenTerms(string $markdown): array
    {
        $lines = preg_split('/\R/u', $markdown);
        if ($lines === false) {
            throw new RuntimeException('本文を行に分けられない');
        }

        $start = array_search(self::SECTION, array_map(rtrim(...), $lines), true);
        if ($start === false) {
            throw new RuntimeException('「'.self::SECTION.'」の節が無い');
        }

        $column = null;
        $terms = [];
        for ($i = $start + 1; $i < count($lines); $i++) {
            $line = trim($lines[$i]);
            if (str_starts_with($line, '#')) {
                break;
            }
            if (! str_starts_with($line, '|')) {
                if ($column !== null && $line === '') {
                    break;
                }

                continue;
            }

            $cells = array_map(trim(...), explode('|', trim($line, '|')));
            if ($column === null) {
                $found = array_search(self::COLUMN, $cells, true);
                if ($found === false) {
                    throw new RuntimeException('表の見出しに「'.self::COLUMN.'」の列が無い');
                }
                $column = $found;

                continue;
            }

            // 見出しと本文の区切りの行（|---|---|）
            if (preg_match('/^:?-+:?$/', $cells[0]) === 1) {
                continue;
            }

            $cell = $cells[$column] ?? throw new RuntimeException('表の行に「'.self::COLUMN."」の列が無い: {$line}");
            foreach (explode('・', $cell) as $term) {
                $term = trim($term);
                if ($term === '') {
                    throw new RuntimeException("表に空の語がある: {$line}");
                }
                $terms[] = $term;
            }
        }

        if ($terms === []) {
            throw new RuntimeException('「'.self::COLUMN.'」の語を1つも読めない');
        }

        return array_values(array_unique($terms));
    }

    /**
     * ファイルかディレクトリの下のすべてのファイルから、語を探す。
     *
     * @param  list<string>  $terms
     * @param  list<string>  $excludedDirectories  除くディレクトリ（絶対パス）
     * @return list<string> 違反（「パス: 語」）
     */
    public static function violations(string $path, array $terms, array $excludedDirectories = []): array
    {
        $files = is_dir($path)
            ? array_map(fn ($file): string => $file->getPathname(), File::allFiles($path, hidden: true))
            : [$path];

        $violations = [];
        foreach ($files as $file) {
            foreach ($excludedDirectories as $excluded) {
                if (str_starts_with($file, rtrim($excluded, '/').'/')) {
                    continue 2;
                }
            }

            $contents = file_get_contents($file);
            if ($contents === false) {
                throw new RuntimeException("{$file} を読めない");
            }

            foreach ($terms as $term) {
                if (str_contains($contents, $term)) {
                    $violations[] = "{$file}: {$term}";
                }
            }
        }

        return $violations;
    }
}
