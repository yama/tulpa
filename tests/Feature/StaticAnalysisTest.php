<?php

// Larastan と Pint の検査を、設定やインラインの無視で黙って緩めないこと（ExecPlan 006 U3）。
// - phpstan.neon: コメントと空行を除いた本文が、下の期待の全文と一致する（includes は Larastan の拡張だけ、
//   parameters は level: max と ANALYSED_PATHS だけ）。無視・除外・paths の削減・検査の無効化を足すと一致しない
// - pint.json: {"preset": "laravel"} と一致する（規則の無効化・exclude・notPath を足すと一致しない）
// - PHPStan が読むパス（ANALYSED_PATHS）の PHP ファイルに、インラインの無視（phpstan-ignore・-line・-next-line の注釈）が無い
// 判定そのものが働くことを tests/Fixtures/phpstan/ と tests/Fixtures/pint/ で確かめる。フィクスチャは拡張子が
// .php・.neon・.json でないので、PHPStan・Pint・Pest は読まない。

/** PHPStan が読むパス。phpstan.neon の paths と同じ並びで、インラインの無視の検査もこのパスを読む */
const ANALYSED_PATHS = ['app', 'bootstrap/app.php', 'bootstrap/providers.php', 'config', 'database', 'routes', 'tests'];

/** 検出する注釈。このファイル自身が一致しないよう、文字列を分けて組み立てる */
const INLINE_IGNORE_PATTERN = '/@'.'phpstan-ignore\b/';

/** phpstan.neon の、コメントと空行を除いた本文として許す唯一の形 */
function expectedPhpstanBody(): string
{
    $lines = [
        'includes:',
        '    - vendor/larastan/larastan/extension.neon',
        'parameters:',
        '    level: max',
        '    paths:',
    ];
    foreach (ANALYSED_PATHS as $path) {
        $lines[] = "        - {$path}";
    }

    return implode("\n", $lines);
}

/** 行頭が（空白の後の）# のコメント行と空行を除き、行末の空白を落とした本文 */
function phpstanBody(string $file): string
{
    $neon = file_get_contents($file);
    if ($neon === false) {
        throw new RuntimeException("{$file} を読めない");
    }

    $lines = array_filter(
        array_map(rtrim(...), explode("\n", $neon)),
        fn (string $line): bool => trim($line) !== '' && ! str_starts_with(ltrim($line), '#'),
    );

    return implode("\n", $lines);
}

/** pint.json を JSON として読んだもの（読めなければ例外） */
function pintConfig(string $file): mixed
{
    $json = file_get_contents($file);
    if ($json === false) {
        throw new RuntimeException("{$file} を読めない");
    }

    return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
}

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

test('phpstan.neon is exactly the Larastan extension, level max and the analysed paths', function () {
    expect(phpstanBody(base_path('phpstan.neon')))->toBe(expectedPhpstanBody());
});

test('the phpstan.neon check ignores only comments and blank lines', function () {
    expect(phpstanBody(base_path('tests/Fixtures/phpstan/comments-only.neon.fixture')))->toBe(expectedPhpstanBody());
});

test('the phpstan.neon check rejects a loosened configuration', function (string $fixture) {
    expect(phpstanBody(base_path("tests/Fixtures/phpstan/{$fixture}")))->not->toBe(expectedPhpstanBody());
})->with([
    'excludePaths' => ['exclude-paths.neon.fixture'],
    'fewer paths' => ['fewer-paths.neon.fixture'],
    'checkExplicitMixed: false' => ['check-explicit-mixed-off.neon.fixture'],
    'ignoreErrors' => ['ignore-errors.neon.fixture'],
]);

test('pint.json is exactly the Laravel preset', function () {
    expect(pintConfig(base_path('pint.json')))->toBe(['preset' => 'laravel']);
});

test('the pint.json check rejects a loosened configuration', function (string $fixture) {
    expect(pintConfig(base_path("tests/Fixtures/pint/{$fixture}")))->not->toBe(['preset' => 'laravel']);
})->with([
    'a disabled rule' => ['rule-disabled.json.fixture'],
    'exclude' => ['exclude.json.fixture'],
    'notPath' => ['not-path.json.fixture'],
    'another preset' => ['other-preset.json.fixture'],
]);

test('the analysed code has no inline ignores', function (string $path) {
    expect(inlineIgnores(base_path($path)))->toBe([]);
})->with(ANALYSED_PATHS);

test('the inline ignore check finds every form in the fixture', function () {
    $fixture = base_path('tests/Fixtures/phpstan/inline-ignores.php.fixture');

    expect(inlineIgnores($fixture))->toBe([
        "{$fixture}:6",
        "{$fixture}:8",
        "{$fixture}:11",
    ]);
});
