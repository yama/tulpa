<?php

namespace Tests\Support;

/**
 * Tailwind CSS の入口（resources/css/app.css）が、走査の範囲を許可したパスだけに限っているかを検査する（ExecPlan 006 U6）。
 *
 * 自動のソース検出はリポジトリ全体（docs/・.agents/・ルートの *.md など）を読むので、許可した形以外はすべて違反にする。
 * 正規表現で CSS を読まず、文字列とコメントを1回の走査で読み分ける小さな字句解析で読む。分からないものは違反に倒す:
 * - バックスラッシュ（エスケープ）がどこかにある・閉じない文字列・閉じないコメント・文字列の中の「/*」「*\/」
 * - @ の後が許可した at-rule の名前（小文字の完全一致）でない
 * - @import はちょうど1つで、'tailwindcss' を source(none) で読むものだけ（source の中身は引用符を外さず none と完全一致）
 * - @source・@plugin の引数は、引用符1組で囲んだ中身（別の引用符・空白を含まない）が許可した一覧と完全一致するものだけ
 * コメント（/* … *\/）の中は読まない。
 */
final class TailwindSources
{
    /** 走査を許すパス（resources/css/app.css からの相対。@source の引用符の中身と完全に一致させる） */
    public const SOURCES = ['../views'];

    /** 許す @plugin */
    public const PLUGINS = ['daisyui'];

    /** 走査の範囲や読み込むファイルに関わらないので許す at-rule（@import・@source・@plugin は別に検査する） */
    private const OTHER_AT_RULES = ['theme', 'layer', 'utility', 'custom-variant', 'variant', 'apply', 'media', 'supports', 'keyframes'];

    /**
     * @return list<string> 違反の一覧
     */
    public static function violations(string $path): array
    {
        $css = is_file($path) ? file_get_contents($path) : false;
        if ($css === false) {
            return ["{$path}: 読めない"];
        }

        [$body, $isCode, $violations] = self::lex($css);
        if ($violations !== []) {
            return $violations;
        }

        $imports = 0;
        foreach (self::atRules($body, $isCode) as [$name, $args]) {
            switch ($name) {
                case 'import':
                    $imports++;
                    if (preg_match('/\A([\'"])tailwindcss\1\s+source\(none\)\z/', $args) !== 1) {
                        $violations[] = "@import {$args}: 'tailwindcss' を source(none) で読む形だけを許す";
                    }
                    break;
                case 'source':
                    if (! in_array(self::quoted($args), self::SOURCES, true)) {
                        $violations[] = "@source {$args}: 許可した一覧（".implode(', ', self::SOURCES).'）に無い';
                    }
                    break;
                case 'plugin':
                    if (! in_array(self::quoted($args), self::PLUGINS, true)) {
                        $violations[] = "@plugin {$args}: 許可した一覧（".implode(', ', self::PLUGINS).'）に無い';
                    }
                    break;
                default:
                    if (! in_array($name, self::OTHER_AT_RULES, true)) {
                        $violations[] = "@{$name}: 許可しない指定";
                    }
            }
        }

        if ($imports !== 1) {
            $violations[] = "@import が {$imports} 個（'tailwindcss' を source(none) で読む1つだけ）";
        }

        return $violations;
    }

    /**
     * 文字列とコメントを読み分ける。コメントは空白1つに置き換え、文字列はそのまま残す。
     *
     * @return array{string, list<bool>, list<string>} 本文・各文字が文字列の外（コード）か・違反
     */
    private static function lex(string $css): array
    {
        $body = '';
        $isCode = [];
        $violations = [];
        $len = strlen($css);
        $i = 0;

        while ($i < $len) {
            $c = $css[$i];

            if ($c === '\\') {
                return ['', [], ['バックスラッシュ（エスケープ）がある（'.self::lineOf($css, $i).' 行目）']];
            }

            if ($c === '/' && ($css[$i + 1] ?? '') === '*') {
                $end = strpos($css, '*/', $i + 2);
                if ($end === false) {
                    return ['', [], ['閉じないコメントがある（'.self::lineOf($css, $i).' 行目）']];
                }
                $body .= ' ';
                $isCode[] = true;
                $i = $end + 2;

                continue;
            }

            if ($c === '"' || $c === "'") {
                $end = strpos($css, $c, $i + 1);
                $string = $end === false ? false : substr($css, $i, $end - $i + 1);
                if ($string === false || str_contains($string, "\n") || str_contains($string, "\r")) {
                    return ['', [], ['閉じない文字列がある（'.self::lineOf($css, $i).' 行目）']];
                }
                if (str_contains($string, '/*') || str_contains($string, '*/')) {
                    $violations[] = '文字列の中にコメントの記号（/* か */）がある（'.self::lineOf($css, $i).' 行目）';
                }
                $body .= $string;
                array_push($isCode, ...array_fill(0, strlen($string), false));
                $i += strlen($string);

                continue;
            }

            $body .= $c;
            $isCode[] = true;
            $i++;
        }

        return [$body, $isCode, $violations];
    }

    /**
     * 文字列の外の @ ごとに、名前（@ の直後の英数字・-・_）と引数（文字列の外の ; か { まで。空白を1つにまとめる）を返す。
     *
     * @param  list<bool>  $isCode
     * @return list<array{string, string}>
     */
    private static function atRules(string $body, array $isCode): array
    {
        $rules = [];
        $len = strlen($body);

        for ($i = 0; $i < $len; $i++) {
            if ($body[$i] !== '@' || ! $isCode[$i]) {
                continue;
            }

            $j = $i + 1;
            while ($j < $len && $isCode[$j] && preg_match('/[A-Za-z0-9_-]/', $body[$j]) === 1) {
                $j++;
            }
            $name = substr($body, $i + 1, $j - $i - 1);

            $k = $j;
            while ($k < $len && ! ($isCode[$k] && ($body[$k] === ';' || $body[$k] === '{'))) {
                $k++;
            }
            $args = trim((string) preg_replace('/\s+/', ' ', substr($body, $j, $k - $j)));

            $rules[] = [$name, $args];
            $i = $j - 1;
        }

        return $rules;
    }

    /** 引用符1組で囲んだ中身（中に引用符・空白が無いもの）。その形でなければ null */
    private static function quoted(string $args): ?string
    {
        return preg_match('/\A([\'"])([^\'"\s]+)\1\z/', $args, $m) === 1 ? $m[2] : null;
    }

    private static function lineOf(string $css, int $offset): int
    {
        return substr_count($css, "\n", 0, $offset) + 1;
    }
}
