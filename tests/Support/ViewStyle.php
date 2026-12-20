<?php

namespace Tests\Support;

use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use RuntimeException;

/**
 * ビューに、見た目の指定が決まった場所だけにあるかを検査する（AGENTS.md「フロントエンド」。ExecPlan 008 U1）。
 *
 * - 画面のビュー（resources/views/ の components/ と layouts/ 以外）: 単語としての class・className・classList を
 *   書かない。許すのは、PHP のクラス名を取る User::class の形だけ
 * - すべてのビュー: 単語としての style、dark:、値を直に書くクラス、currentColor・none 以外の fill と stroke を書かない
 * - 生成物の CSS: --color-* は daisyUI の意味の色だけ（Tailwind の固定の色を使うと --color-red-500 などが増える）
 *
 * 属性の書き方を数え上げず、単語があれば違反にする（書き方の漏れを黙って通さないため）。大文字と小文字は区別しない。
 */
final class ViewStyle
{
    /** daisyUI の意味の色 */
    public const COLORS = [
        'base-100', 'base-200', 'base-300', 'base-content',
        'primary', 'primary-content', 'secondary', 'secondary-content', 'accent', 'accent-content',
        'neutral', 'neutral-content', 'info', 'info-content', 'success', 'success-content',
        'warning', 'warning-content', 'error', 'error-content',
    ];

    /** PHP のクラス名を取る形（User::class、App\Models\User::class）。部品に渡す属性の ::class="…" は当たらない */
    private const CLASS_CONSTANT = '/\b[A-Z]\w*::class\b/';

    private const COLOR_PATTERNS = [
        'style' => '/\bstyle\b/i',
        'dark:' => '/\bdark:/i',
        // bg-[#fff]・bg-(--x)・bg-primary/[0.5]
        '値を直に書くクラス' => '/\w[-\/][\[(]/',
        // [color:#fff]（[User::class] は除く）
        '値を直に書くプロパティ' => '/\[-{0,2}[a-z][\w-]*:(?!:)/i',
        // stroke-width などの別の属性は除く
        '固定の fill・stroke' => '/(?<![\w-])(?:fill|stroke)(?![\w-])(?!=(["\'])(?:currentColor|none)\1)/i',
    ];

    /**
     * 画面のビューの検査。
     *
     * @return list<string> 違反の一覧
     */
    public static function screenViolations(string $path): array
    {
        $body = self::replace(self::CLASS_CONSTANT, 'X', self::body($path));

        return self::matches($path, $body, ['class' => '/\bclass(?:Name|List)?\b/i']);
    }

    /**
     * すべてのビューの検査。
     *
     * @return list<string> 違反の一覧
     */
    public static function colorViolations(string $path): array
    {
        return self::matches($path, self::body($path), self::COLOR_PATTERNS);
    }

    /**
     * 生成物の CSS の検査。
     *
     * @return list<string> 意味の色でない --color-* の一覧
     */
    public static function cssColorViolations(string $css): array
    {
        preg_match_all('/--color-([\w-]+)/', $css, $m);

        return array_map(
            fn (string $color): string => "--color-{$color}",
            array_values(array_diff(array_unique($m[1]), self::COLORS)),
        );
    }

    /**
     * Blade のコメントを除いた本文。どこがコメントかは Blade 自身の処理に決めさせる（cl{{-- --}}ass は class になる。
     *
     * @verbatim と @php の中のコメントは消えない）。正規表現で真似ると、Blade とのずれが抜け道になる。
     */
    private static function body(string $path): string
    {
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException("{$path} を読めない");
        }

        return (new class(new Filesystem, sys_get_temp_dir()) extends BladeCompiler
        {
            /** compileString() の初めの2つの処理だけを行い、退避されたブロックを戻す */
            public function withoutComments(string $contents): string
            {
                return $this->restoreRawContent($this->compileComments($this->storeUncompiledBlocks($contents)));
            }
        })->withoutComments($contents);
    }

    private static function replace(string $pattern, string $replacement, string $subject): string
    {
        return preg_replace($pattern, $replacement, $subject)
            ?? throw new RuntimeException('正規表現の処理に失敗した: '.preg_last_error_msg());
    }

    /**
     * @param  array<string, string>  $patterns
     * @return list<string>
     */
    private static function matches(string $path, string $body, array $patterns): array
    {
        $violations = [];
        foreach ($patterns as $name => $pattern) {
            $count = preg_match_all($pattern, $body);
            if ($count === false) {
                throw new RuntimeException('正規表現の処理に失敗した: '.preg_last_error_msg());
            }
            if ($count > 0) {
                $violations[] = "{$path}: {$name}（{$count} か所）";
            }
        }

        return $violations;
    }
}
