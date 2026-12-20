<?php

namespace Tests\Support;

/**
 * Tailwind CSS の入口（resources/css/app.css）が、走査の範囲を許可したパスだけに限っているかを検査する（ExecPlan 006 U6）。
 *
 * 自動のソース検出はリポジトリ全体（docs/・.agents/・ルートの *.md など）を読むので、許可した形以外はすべて違反にする。
 * 正規表現で CSS を読まず、文字列とコメントを1回の走査で読み分ける小さな字句解析で読む。分からないものは違反に倒す:
 * - バックスラッシュ（エスケープ）がどこかにある・閉じない文字列・閉じないコメント・文字列の中の「/*」「*\/」
 * 原則: 走査に効くものは、トップレベル・決まった形・決まった回数だけ許す。
 * - at-rule は @import・@source・@plugin だけ（小文字の完全一致）。ほかの at-rule はすべて違反（今は要らない。
 *   要るようになったら、走査に効かないことを確かめてここで許す）
 * - @import・@source・@plugin は、文字列の外の { } の深さ 0 にあるものだけ（入れ子の中は違反。{ } の釣り合いが取れないのも違反）
 * - @import はちょうど1つで、'tailwindcss' を source(none) で読むものだけ（source の中身は引用符を外さず none と完全一致）
 * - 文字列の外の「source(」（大文字小文字を問わない）は、その @import の1回だけ（ほかの引数・宣言・セレクタにあれば違反）
 * - @source・@plugin の引数は、引用符1組で囲んだ中身（別の引用符・空白を含まない）が許可した一覧と完全一致するものだけ
 * - @plugin 'daisyui/theme' は、暗い表示の主ボタンの色を替える DARK_THEME の3つの宣言だけを、1回ずつ書いた1つだけ（ExecPlan 008 U4）
 * コメント（/* … *\/）の中は読まない。
 */
final class TailwindSources
{
    /** 走査を許すパス（resources/css/app.css からの相対。@source の引用符の中身と完全に一致させる） */
    public const SOURCES = ['../views'];

    /** 許す @plugin */
    public const PLUGINS = ['daisyui'];

    /** 中身が DARK_THEME のときだけ許す @plugin */
    private const THEME_PLUGIN = 'daisyui/theme';

    /** 暗い表示の主ボタンの色を替える宣言（これだけを、1回ずつ。順は問わない）。色は oklch の数だけ */
    private const DARK_THEME = [
        'name: "dark"' => '/\Aname\s*:\s*([\'"])dark\1\z/',
        'prefersdark: true' => '/\Aprefersdark\s*:\s*true\z/',
        '--color-primary: oklch(…)' => '/\A--color-primary\s*:\s*oklch\(\d+(?:\.\d+)?% \d+(?:\.\d+)? \d+(?:\.\d+)?\)\z/',
    ];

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

        // 文字列の外だけを見た本文（文字列は空白に置き換える）
        $code = '';
        foreach (str_split($body) as $i => $c) {
            $code .= $isCode[$i] ? $c : ' ';
        }

        $depth = 0;
        foreach (str_split($code) as $c) {
            $depth += match ($c) {
                '{' => 1,
                '}' => -1,
                default => 0,
            };
            if ($depth < 0) {
                break;
            }
        }
        if ($depth !== 0) {
            $violations[] = '{ } の釣り合いが取れていない';
        }

        $sources = preg_match_all('/source\s*\(/i', $code);
        if ($sources !== 1) {
            $violations[] = "文字列の外の source( が {$sources} 回（許した @import の1回だけ）";
        }

        $imports = 0;
        $themes = 0;
        foreach (self::atRules($body, $isCode) as [$name, $args, $atDepth, $end]) {
            if (in_array($name, ['import', 'source', 'plugin'], true) && $atDepth !== 0) {
                $violations[] = "@{$name} {$args}: { } の中にある（トップレベルだけを許す）";
            }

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
                    if (self::quoted($args) === self::THEME_PLUGIN) {
                        $themes++;
                        array_push($violations, ...self::themeViolations(substr($body, $end)));
                        break;
                    }
                    if (! in_array(self::quoted($args), self::PLUGINS, true)) {
                        $violations[] = "@plugin {$args}: 許可した一覧（".implode(', ', self::PLUGINS).'）に無い';
                    }
                    break;
                default:
                    $violations[] = "@{$name}: 許可しない指定";
            }
        }

        if ($imports !== 1) {
            $violations[] = "@import が {$imports} 個（'tailwindcss' を source(none) で読む1つだけ）";
        }

        if ($themes > 1) {
            $violations[] = "@plugin '".self::THEME_PLUGIN."' が {$themes} 個（1つまで）";
        }

        return $violations;
    }

    /**
     * @plugin 'daisyui/theme' の中身が DARK_THEME の宣言だけか。文字列の中の ; や } で早く切れても、許した形に合わない
     * 切れ端が残るので違反になる。
     *
     * @param  string  $rest  引数の直後からの本文
     * @return list<string>
     */
    private static function themeViolations(string $rest): array
    {
        $plugin = "@plugin '".self::THEME_PLUGIN."'";
        if (preg_match('/\A\{([^}]*)\}/', $rest, $m) !== 1) {
            return ["{$plugin}: { } の中身が無い"];
        }

        $violations = [];
        $counts = array_fill_keys(array_keys(self::DARK_THEME), 0);
        foreach (array_filter(array_map(trim(...), explode(';', $m[1])), fn (string $d): bool => $d !== '') as $declaration) {
            $matched = array_keys(array_filter(self::DARK_THEME, fn (string $form): bool => preg_match($form, $declaration) === 1));
            if ($matched === []) {
                $violations[] = "{$plugin} の {$declaration}: 許可しない宣言";
            }
            foreach ($matched as $form) {
                $counts[$form]++;
            }
        }
        foreach ($counts as $form => $count) {
            if ($count !== 1) {
                $violations[] = "{$plugin} の {$form} が {$count} 個（ちょうど1つ）";
            }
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
     * 文字列の外の @ ごとに、名前（@ の直後の英数字・-・_）と引数（文字列の外の ; か { まで。空白を1つにまとめる）と、
     * その位置の { } の深さ（文字列の外だけを数える）、引数の終わり（; か { の位置）を返す。
     *
     * @param  list<bool>  $isCode
     * @return list<array{string, string, int, int}>
     */
    private static function atRules(string $body, array $isCode): array
    {
        $rules = [];
        $len = strlen($body);
        $depth = 0;

        for ($i = 0; $i < $len; $i++) {
            if ($isCode[$i] && $body[$i] === '{') {
                $depth++;
            } elseif ($isCode[$i] && $body[$i] === '}') {
                $depth--;
            }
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

            $rules[] = [$name, $args, $depth, $k];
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
