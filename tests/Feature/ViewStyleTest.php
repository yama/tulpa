<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;
use Tests\Support\ViewStyle;

// ビューに書いてよい見た目の指定の検査（ExecPlan 008 U1・U2）。検査が働くことは tests/Fixtures/views/ の各ファイルで確かめる。
// 生成物の CSS の色は tests/Feature/FrontendBuildTest.php で確かめる。

test('画面のビューの検査が、class の書き方のどれも違反にする', function (string $fixture) {
    $violations = ViewStyle::screenViolations(base_path("tests/Fixtures/views/screen/violations/{$fixture}.blade.php.fixture"));

    expect($violations)->toHaveCount(1)
        ->and($violations[0])->toContain(': class（');
})->with([
    'class="mt-4"' => 'class',
    '大文字の CLASS' => 'uppercase',
    '属性名と値の間の改行' => 'newline',
    ':class' => 'bound',
    'x-bind:class' => 'x-bind',
    '@class([...])' => 'directive',
    'wire:loading.class' => 'wire-loading',
    '部品に渡す class' => 'component',
    '部品に渡す ::class（Alpine の :class になる）' => 'double-colon',
    'Alpine の $el.classList' => 'class-list',
    'Alpine の $el.className' => 'class-name',
    '単一ファイルの Livewire' => 'single-file-livewire',
    '単語の途中のコメント' => 'split-by-comment',
    '@php のあるファイルの、単語の途中のコメント' => 'split-by-comment-with-php',
    '@php の中の {{-- と、外の単語の途中のコメント' => 'comment-opened-in-php',
    '@verbatim の中の {{-- と、外の単語の途中のコメント' => 'comment-opened-in-verbatim',
    '@verbatim の中のコメント（Blade は消さない）' => 'comment-in-verbatim',
    '@php をまたぐコメント（Blade は間を消さない）' => 'comment-across-php',
]);

test('画面のビューの検査が、PHP のクラス名の ::class と、コメントの中の class を通す', function (string $fixture) {
    $path = base_path("tests/Fixtures/views/screen/clean/{$fixture}.blade.php.fixture");

    expect(file_get_contents($path))->toContain('class')
        ->and(ViewStyle::screenViolations($path))->toBe([]);
})->with(['class-constant', 'comment']);

test('すべてのビューの検査が、style と固定の色を違反にする', function (string $fixture, string $expected) {
    $violations = ViewStyle::colorViolations(base_path("tests/Fixtures/views/color/violations/{$fixture}.blade.php.fixture"));

    expect($violations)->toHaveCount(1)
        ->and($violations[0])->toContain(": {$expected}（");
})->with([
    'style="color:#fff"' => ['style', 'style'],
    ':style' => ['bound', 'style'],
    'x-bind:style' => ['x-bind', 'style'],
    '@style([...])' => ['directive', 'style'],
    '<style>' => ['element', 'style'],
    '@php のあるファイルの、単語の途中のコメント' => ['split-by-comment-with-php', 'style'],
    '@php の中の {{-- と、外の単語の途中のコメント' => ['comment-opened-in-php', 'style'],
    'dark:bg-base-100' => ['dark', 'dark:'],
    'bg-[#ffffff]' => ['square-brackets', '値を直に書くクラス'],
    'bg-(--x)' => ['parentheses', '値を直に書くクラス'],
    'bg-primary/[0.5]' => ['opacity', '値を直に書くクラス'],
    '[color:#fff]' => ['arbitrary-property', '値を直に書くプロパティ'],
    'fill="#fff"' => ['fill', '固定の fill・stroke'],
    ':stroke="$color"' => ['stroke', '固定の fill・stroke'],
]);

test('すべてのビューの検査が、@livewireStyles・意味の色・currentColor の SVG を通す', function (string $fixture) {
    expect(ViewStyle::colorViolations(base_path("tests/Fixtures/views/color/clean/{$fixture}.blade.php.fixture")))->toBe([]);
})->with(['livewire-styles', 'semantic-colors', 'svg']);

test('resources/views/ のすべてのファイルに、style と固定の色が無い', function () {
    $files = File::allFiles(resource_path('views'), hidden: true);
    expect($files)->not->toBe([]);

    foreach ($files as $file) {
        expect(ViewStyle::colorViolations($file->getPathname()))->toBe([]);
    }
});

test('画面のビュー（components/ と layouts/ 以外のすべて）に、class が無い', function () {
    // 見る場所でなく除く場所を決め、新しいディレクトリが黙って漏れないようにする
    $screens = array_filter(
        File::allFiles(resource_path('views'), hidden: true),
        fn (SplFileInfo $file): bool => preg_match('#\A(?:components|layouts)/#', $file->getRelativePathname()) !== 1,
    );
    expect($screens)->not->toBe([]);

    foreach ($screens as $file) {
        expect(ViewStyle::screenViolations($file->getPathname()))->toBe([]);
    }
});
