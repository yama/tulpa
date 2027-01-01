<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\TailwindSources;
use Tests\Support\ViewStyle;

use function Pest\Laravel\get;

// フロントエンドの構成（ExecPlan 006 U6）を確かめる:
// - Livewire（と同梱の Alpine.js）はサーバから配信し、Vite でバンドルしない
// - 生成物（public/build。scripts/verify.sh の laravel-build が再ビルドとの一致を確かめる）に、レイアウトで使った daisyUI の
//   意味の色クラスがあり、走査の範囲の外のクラスと、固定の色が無い
// - Tailwind の走査の範囲は resources/css/app.css の source(none) と許可した @source だけ。テーマの変更は暗い表示の主ボタンの色だけ
// - Node のメジャー版の正本 .nvmrc と、Sail のビルド引数が一致する

// 上の帯がデモ中かを DB から読む（ExecPlan 040 U1）
uses(RefreshDatabase::class);

/** レイアウトで使い、生成物にあるはずの daisyUI の意味の色クラス */
const LAYOUT_COLOR_CLASSES = ['bg-base-100', 'text-base-content'];

/** 走査の範囲の外のフィクスチャ（tests/Fixtures/tailwind/）にだけあるクラスと、その色の値。ほかのファイルで使わない */
const OUTSIDE_SCAN_CLASSES = [
    'outside-scan.md' => ['bg-[#a1b2c3]', 'a1b2c3'],
    'outside-scan.blade.php' => ['text-[#c3b2a1]', 'c3b2a1'],
];

/** 文字列でなければテストを失敗にする（型を絞る） */
function stringOrFail(mixed $value, string $what): string
{
    if (! is_string($value)) {
        throw new UnexpectedValueException("{$what} が文字列でない");
    }

    return $value;
}

/**
 * @return array<string, array<string, mixed>>
 */
function buildManifest(): array
{
    $json = stringOrFail(file_get_contents(public_path('build/manifest.json')), 'public/build/manifest.json');
    $manifest = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($manifest) || $manifest === []) {
        throw new UnexpectedValueException('public/build/manifest.json が空か配列でない');
    }

    /** @var array<string, array<string, mixed>> $manifest */
    return $manifest;
}

/** 生成物の CSS（resources/css/app.css の入口が指すファイル）の中身 */
function builtCss(): string
{
    $file = stringOrFail(buildManifest()['resources/css/app.css']['file'] ?? null, 'マニフェストの resources/css/app.css の file');
    $css = stringOrFail(file_get_contents(public_path('build/'.$file)), "public/build/{$file}");
    expect($css)->not->toBe('');

    return $css;
}

/** CSS の中のクラスのセレクタ（. と、角括弧・# などのエスケープを付けた形） */
function classSelector(string $class): string
{
    return '.'.preg_replace('/([^A-Za-z0-9_-])/', '\\\\$1', $class);
}

// 007 U3 で / がログインへの振り分けになったので、未ログインで開けるログイン画面で確かめる
test('ログイン画面が Livewire のスクリプトを読み込み、その URL は生成物（/build/）でなくサーバの配信', function () {
    $html = stringOrFail(get('/login')->assertOk()->getContent(), 'ログイン画面の HTML');

    preg_match_all('/<script\b[^>]*\bsrc="([^"]+)"/i', $html, $m);
    $livewire = array_values(array_filter($m[1], fn (string $src): bool => str_contains($src, 'livewire')));
    expect($livewire)->toHaveCount(1);

    $path = stringOrFail(parse_url(html_entity_decode($livewire[0]), PHP_URL_PATH), 'Livewire のスクリプトの URL のパス');
    expect($path)->not->toStartWith('/build/');
    expect($path)->toEndWith('.js');

    // サーバが実際に配信する（本番で Node.js も生成物も要らない）
    $script = get($path)->assertOk();
    expect((string) $script->headers->get('Content-Type'))->toContain('javascript');
});

test('生成物のマニフェストのどの入口も Livewire・Alpine.js のパッケージのファイルを含まない', function () {
    $manifest = buildManifest();
    $strings = [];
    array_walk_recursive($manifest, function (mixed $value, int|string $key) use (&$strings): void {
        $strings[] = (string) $key;
        if (is_string($value)) {
            $strings[] = $value;
        }
    });
    foreach (array_keys($manifest) as $entry) {
        $strings[] = $entry;
    }

    expect($strings)->not->toBeEmpty();
    foreach ($strings as $s) {
        expect(strtolower($s))->not->toContain('livewire');
        expect(strtolower($s))->not->toContain('alpinejs');
    }

    // 入口は CSS だけ（独自の JS はまだ無い。足すときはこの行を直す）
    expect(array_keys($manifest))->toBe(['resources/css/app.css']);
});

test('生成物の CSS にレイアウトで使った daisyUI の意味の色クラスがある', function () {
    $layout = file_get_contents(resource_path('views/layouts/base.blade.php'));
    $css = builtCss();

    foreach (LAYOUT_COLOR_CLASSES as $class) {
        expect($layout)->toContain($class);
        expect($css)->toContain(classSelector($class));
    }
});

test('生成物の CSS の色の変数は daisyUI の意味の色だけ', function () {
    $css = builtCss();

    expect($css)->toContain('--color-base-100')
        ->and(ViewStyle::cssColorViolations($css))->toBe([]);
});

test('暗い表示の規則は、端末の設定に追従する1つだけで、主ボタンの色を替えてある', function () {
    $css = builtCss();

    expect(preg_match('/--color-primary:\s*([^;]+);/', stringOrFail(file_get_contents(resource_path('css/app.css')), 'app.css'), $source))->toBe(1);
    expect(preg_match_all('/@media \(prefers-color-scheme:\s*dark\)\s*\{([^{]+)\{([^}]*)\}/', $css, $m))->toBe(1);
    expect($m[1])->toBe([':root:not([data-theme])']);
    expect(str_replace('0.', '.', $m[2][0] ?? ''))->toContain('--color-primary:'.str_replace('0.', '.', $source[1] ?? '').';');
});

test('色の変数の検査がフィクスチャの固定の色を落とす', function (string $fixture, string $color) {
    $css = stringOrFail(file_get_contents(base_path("tests/Fixtures/views/css/{$fixture}")), $fixture);

    expect(ViewStyle::cssColorViolations($css))->toBe([$color]);
})->with([
    ['red.css', '--color-red-500'],
    ['white.css', '--color-white'],
]);

test('走査の範囲の外のフィクスチャにだけあるクラスが生成物の CSS に無い', function () {
    $css = builtCss();

    foreach (OUTSIDE_SCAN_CLASSES as $fixture => [$class, $color]) {
        // フィクスチャにそのクラスがあること（フィクスチャが変わって素通りしないため）
        expect(file_get_contents(base_path("tests/Fixtures/tailwind/{$fixture}")))->toContain("class=\"{$class}\"");
        expect($css)->not->toContain(classSelector($class));
        // セレクタのエスケープの書き方に依らず、色の値そのもの（大文字小文字を問わない）も無い
        expect(strtolower($css))->not->toContain($color);
    }
});

test('resources/css/app.css が source(none) で、@source は許可した一覧だけ', function () {
    expect(TailwindSources::violations(resource_path('css/app.css')))->toBe([]);
});

test('Tailwind の走査の範囲の検査が許可した別の書き方を通す', function (string $fixture) {
    expect(TailwindSources::violations(base_path("tests/Fixtures/tailwind/css/{$fixture}")))->toBe([]);
})->with(['allowed-forms.css', 'dark-theme.css']);

test('Tailwind の走査の範囲の検査がフィクスチャの違反を落とす', function (string $fixture, string $expected) {
    $violations = TailwindSources::violations(base_path("tests/Fixtures/tailwind/css/{$fixture}"));

    expect($violations)->not->toBeEmpty()
        ->and(implode("\n", $violations))->toContain($expected);
})->with([
    '自動のソース検出のまま' => ['no-source-none.css', "@import 'tailwindcss':"],
    'source(…) に走査の起点を渡す' => ['source-root.css', "@import 'tailwindcss' source('../../')"],
    'source(\'none\')（引用符付きはパス none）' => ['quoted-none.css', "@import 'tailwindcss' source('none')"],
    '許可した一覧の外の @source' => ['extra-source.css', "@source '../../docs'"],
    '@source not' => ['source-not.css', "@source not '../views/x'"],
    '@source inline(…)' => ['source-inline.css', "@source inline('bg-red-500')"],
    '同じ場所を別の書き方のパスで指す' => ['source-other-form.css', "@source './../views'"],
    '文字列の中のコメントの記号で @source を隠す' => ['comment-in-string.css', '文字列の中にコメントの記号'],
    'エスケープした at-rule の名前（@\\73ource）' => ['escaped-at-rule.css', 'バックスラッシュ'],
    '閉じない文字列' => ['unclosed-string.css', '閉じない文字列'],
    '@media source(…) の中の @import（外側の source が走査の起点を広げる）' => ['nested-media-source.css', '@import \'tailwindcss\' source(none): { } の中にある'],
    '@media source(…) の source( は @import の外' => ['nested-media-source.css', '文字列の外の source( が 2 回'],
    '@layer の中の @import' => ['nested-layer-import.css', '@import \'tailwindcss\' source(none): { } の中にある'],
    '引数に source( を持つ別の at-rule' => ['supports-source.css', '文字列の外の source( が 2 回'],
    '入れ子の @plugin' => ['nested-plugin.css', "@plugin 'daisyui': { } の中にある"],
    '{ } の釣り合いが取れない' => ['unbalanced-braces.css', '釣り合いが取れていない'],
    '許していない at-rule（@theme）' => ['other-at-rule.css', '@theme: 許可しない指定'],
    '2つ目の @import' => ['second-import.css', '@import が 2 個'],
    '@import が無い' => ['no-import.css', '@import が 0 個'],
    '@config' => ['config.css', '@config: 許可しない指定'],
    '@reference' => ['reference.css', '@reference: 許可しない指定'],
    'daisyui 以外の @plugin' => ['other-plugin.css', "@plugin '@tailwindcss/typography'"],
    'daisyui/theme のほかのテーマ名' => ['theme-other-name.css', '@plugin \'daisyui/theme\' の name: "light": 許可しない宣言'],
    'daisyui/theme のほかの変数' => ['theme-other-variable.css', '@plugin \'daisyui/theme\' の --color-secondary: oklch(55% 0.233 277.117): 許可しない宣言'],
    'daisyui/theme のdefault' => ['theme-default.css', '@plugin \'daisyui/theme\' の default: true: 許可しない宣言'],
    'daisyui/theme のroot' => ['theme-root.css', '@plugin \'daisyui/theme\' の root: ":host": 許可しない宣言'],
    'daisyui/theme のprefersdark の欠け' => ['theme-no-prefersdark.css', '@plugin \'daisyui/theme\' の prefersdark: true が 0 個'],
    'daisyui/theme のprefersdark: false' => ['theme-prefersdark-false.css', '@plugin \'daisyui/theme\' の prefersdark: false: 許可しない宣言'],
    'daisyui/theme のname の欠け' => ['theme-no-name.css', '@plugin \'daisyui/theme\' の name: "dark" が 0 個'],
    'daisyui/theme の色の欠け' => ['theme-no-color.css', '@plugin \'daisyui/theme\' の --color-primary: oklch(…) が 0 個'],
    'daisyui/theme の同じ宣言の重複' => ['theme-duplicate.css', '@plugin \'daisyui/theme\' の --color-primary: oklch(…) が 2 個'],
    'daisyui/theme の値の無い宣言' => ['theme-empty-value.css', '@plugin \'daisyui/theme\' の --color-primary:: 許可しない宣言'],
    'daisyui/theme のoklch の数でない色' => ['theme-other-value.css', '@plugin \'daisyui/theme\' の --color-primary: var(--color-error): 許可しない宣言'],
    'daisyui/theme の宣言の入れ子' => ['theme-nested.css', '許可しない宣言'],
    'daisyui/theme の文字列の中の } で残りの宣言を隠す' => ['theme-brace-in-string.css', '@plugin \'daisyui/theme\' の root: ": 許可しない宣言'],
    'daisyui/theme の中身が無い' => ['theme-no-block.css', '@plugin \'daisyui/theme\': { } の中身が無い'],
    'daisyui/theme の2つ目' => ['theme-twice.css', '@plugin \'daisyui/theme\' が 2 個'],
    'daisyui/theme の入れ子' => ['theme-in-layer.css', '@plugin \'daisyui/theme\': { } の中にある'],
    'daisyui/theme の別のパス' => ['theme-subpath.css', '@plugin \'daisyui/theme/index.js\': 許可した一覧'],
    '大文字まじりの @Source' => ['uppercase.css', '@Source: 許可しない指定'],
    '閉じないコメント' => ['unclosed-comment.css', '閉じないコメント'],
    'ファイルが無い' => ['missing.css', '読めない'],
]);

test('.nvmrc の Node のメジャー版と Sail のビルド引数 NODE_VERSION が一致する', function () {
    $nvmrc = file_get_contents(base_path('.nvmrc'));
    expect($nvmrc)->toMatch('/\A[1-9][0-9]*\n\z/');
    $major = trim((string) $nvmrc);

    $compose = (string) file_get_contents(base_path('compose.yaml'));
    preg_match_all('/^\s*NODE_VERSION:\s*(.*?)\s*$/m', $compose, $m);
    expect($m[1])->toBe(["'{$major}'"]);

    // ビルド引数が Sail のランタイムの Dockerfile で使われている（引数の名前が変わって黙って既定の版に戻らないため）
    preg_match_all('/^\s*context:\s*\.\/(vendor\/laravel\/sail\/runtimes\/[0-9.]+)\s*$/m', $compose, $ctx);
    expect($ctx[1])->toHaveCount(1);
    $dockerfile = (string) file_get_contents(base_path($ctx[1][0].'/Dockerfile'));
    expect($dockerfile)->toMatch('/^ARG NODE_VERSION=/m')
        ->toContain('setup_$NODE_VERSION.x');
});
