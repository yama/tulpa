<?php

namespace Tests\Support;

/**
 * Tailwind CSS の入口（resources/css/app.css）が、走査の範囲を許可したパスだけに限っているかを検査する（ExecPlan 006 U6）。
 *
 * 自動のソース検出はリポジトリ全体（docs/・.agents/・ルートの *.md など）を読むので、許可した形以外はすべて違反にする:
 * - @import はちょうど1つで、tailwindcss を source(none) で読むものだけ
 * - @source は SOURCES のどれかと完全に一致するものだけ（not・inline(…)・別の書き方のパスも違反）
 * - @plugin は daisyui だけ。@config・@reference などファイルを読み込むほかの指定は違反
 * コメント（/* … *\/）の中は読まない。
 */
final class TailwindSources
{
    /** 走査を許すパス（resources/css/app.css からの相対。@source の引数と完全に一致させる） */
    public const SOURCES = ['../views'];

    /** 許す @plugin */
    public const PLUGINS = ['daisyui'];

    /** 走査の範囲や読み込むファイルに関わらないので許す at-rule */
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

        $body = preg_replace('#/\*.*?\*/#s', '', $css);
        if ($body === null || str_contains($body, '/*')) {
            return ["{$path}: 閉じないコメントがある"];
        }

        preg_match_all('/@([A-Za-z-]+)([^;{]*)/', $body, $matches, PREG_SET_ORDER);

        $violations = [];
        $imports = 0;

        foreach ($matches as [, $rule, $rawArgs]) {
            $args = self::unquote(trim($rawArgs));

            switch ($rule) {
                case 'import':
                    $imports++;
                    if ($args !== 'tailwindcss source(none)') {
                        $violations[] = "@import {$args}: tailwindcss を source(none) で読む形だけを許す";
                    }
                    break;
                case 'source':
                    if (! in_array($args, self::SOURCES, true)) {
                        $violations[] = "@source {$args}: 許可した一覧（".implode(', ', self::SOURCES).'）に無い';
                    }
                    break;
                case 'plugin':
                    if (! in_array($args, self::PLUGINS, true)) {
                        $violations[] = "@plugin {$args}: 許可した一覧（".implode(', ', self::PLUGINS).'）に無い';
                    }
                    break;
                default:
                    if (! in_array($rule, self::OTHER_AT_RULES, true)) {
                        $violations[] = "@{$rule}: 許可しない指定";
                    }
            }
        }

        if ($imports !== 1) {
            $violations[] = "@import が {$imports} 個（tailwindcss を source(none) で読む1つだけ）";
        }

        return $violations;
    }

    /** 引数の中の引用符（' と "）を外し、空白を1つにまとめる */
    private static function unquote(string $args): string
    {
        return (string) preg_replace('/\s+/', ' ', str_replace(['"', "'"], '', $args));
    }
}
