<?php

// Larastan の検査を、無視の設定やインラインの無視で黙って緩めないこと（ExecPlan 006 U3）。
// - phpstan.neon: レベルは max、includes は Larastan の拡張だけ、無視の設定と既存の違反を許す一覧を置かない
// - PHPStan が読むパスの PHP ファイルに、インラインの無視（phpstan-ignore・-line・-next-line の注釈）が無い
// 検出そのものが働くことを tests/Fixtures/phpstan/ で確かめる。

/** 検出する注釈。このファイル自身が一致しないよう、文字列を分けて組み立てる */
const INLINE_IGNORE_PATTERN = '/@'.'phpstan-ignore\b/';

/**
 * @return list<string> インラインの無視のある行（「パス:行番号」。ディレクトリなら中の .php ファイルすべて）
 */
function inlineIgnores(string $path): array
{
    $files = [$path];
    if (is_dir($path)) {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
    }

    $found = [];
    foreach ($files as $file) {
        $lines = file($file, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            throw new RuntimeException("{$file} を読めない");
        }

        foreach ($lines as $number => $line) {
            if (preg_match(INLINE_IGNORE_PATTERN, $line) === 1) {
                $found[] = $file.':'.($number + 1);
            }
        }
    }
    sort($found, SORT_NATURAL);

    return $found;
}

test('phpstan.neon runs at level max with only the Larastan extension and nothing ignored', function () {
    $neon = file_get_contents(base_path('phpstan.neon'));
    expect($neon)->toBeString();
    $neon = (string) $neon;

    // コメントを除いた設定の行
    $lines = array_values(array_filter(
        array_map(fn (string $line): string => rtrim(preg_replace('/(^|\s)#.*$/', '', $line) ?? ''), explode("\n", $neon)),
        fn (string $line): bool => trim($line) !== '',
    ));
    $body = implode("\n", $lines);

    expect($body)->not->toContain('ignoreErrors')
        ->and(strtolower($body))->not->toContain('baseline')
        ->and($body)->not->toContain('reportUnmatchedIgnoredErrors')
        ->and($body)->toMatch('/^\s+level:\s+max$/m')
        ->and($body)->toMatch("/^includes:\n\s+- vendor\/larastan\/larastan\/extension\.neon\nparameters:/m");
});

test('the analysed code has no inline ignores', function (string $path) {
    expect(inlineIgnores(base_path($path)))->toBe([]);
})->with(['app', 'bootstrap/app.php', 'bootstrap/providers.php', 'config', 'database', 'routes', 'tests']);

test('the inline ignore check finds every form in the fixture', function () {
    $fixture = base_path('tests/Fixtures/phpstan/inline-ignores.php.fixture');

    expect(inlineIgnores($fixture))->toBe([
        "{$fixture}:6",
        "{$fixture}:8",
        "{$fixture}:11",
    ]);
});
