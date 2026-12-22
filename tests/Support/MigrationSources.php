<?php

namespace Tests\Support;

use RuntimeException;

/**
 * migration が App\ を参照しないことの検査（ExecPlan 014 U2、docs/architecture/data-model.md「7.1」）。
 * migration は許容値などをその時点の写しで直に書き、今のアプリのコード（Enum など）から作らない。後でアプリを変えても、
 * 流し直した結果（migrate:fresh・新しい環境）を当時と変えないため。
 * コメントの中で触れるのは許し、use・完全修飾の名前・文字列の中（クラス名の文字列）を落とす。
 * Arch のテストから使うので、Laravel を使わない。
 */
final class MigrationSources
{
    /** コメントを除いた本文で、App\ に当たる箇所（大文字と小文字を区別しない。PHP の名前空間は区別しない） */
    private const APP_REFERENCE = '/(?<![A-Za-z0-9_])app\\\\/i';

    /**
     * コメントを除いた本文で App\ に触れる行（「行 N: 本文」の一覧。無ければ空）
     *
     * @return list<string>
     */
    public static function appReferences(string $source): array
    {
        $stripped = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                // コメントは改行のほかを空白に置き換える。消すと前後のトークンがつながり（use/**/App\ が useApp\ になり）
                // App の直前の文字の条件で見逃す。改行を残して行の番号を保つ
                $stripped .= preg_replace('/[^\n]/', ' ', $token[1]) ?? throw new RuntimeException('コメントの置き換えに失敗した');

                continue;
            }
            $stripped .= is_array($token) ? $token[1] : $token;
        }

        $found = [];
        foreach (explode("\n", $stripped) as $index => $line) {
            $matched = preg_match(self::APP_REFERENCE, $line);
            if ($matched === false) {
                throw new RuntimeException('App\\ の検査の正規表現が失敗した');
            }
            if ($matched === 1) {
                $found[] = '行 '.($index + 1).': '.trim($line);
            }
        }

        return $found;
    }
}
