<?php

use Tests\Support\MigrationSources;
use Tests\Support\RepositoryFiles;

// migration が、コメントのほかで App\ を参照しない（ExecPlan 014 U2、docs/architecture/data-model.md「7.1」。
// 検査の本体は tests/Support/MigrationSources.php）。違反のフィクスチャ（tests/Fixtures/migrations/）で落ち、
// コメントだけで触れるフィクスチャで通ることも確かめる

test('database/migrations/ のすべてのファイルが、コメントのほかで App\\ を参照しない', function () {
    $files = RepositoryFiles::files('database/migrations');
    $found = [];
    foreach ($files as $file) {
        foreach (MigrationSources::appReferences(RepositoryFiles::contents($file)) as $reference) {
            $found[] = "{$file} {$reference}（data-model.md「7.1」）";
        }
    }

    expect($files)->not->toBe([])
        ->and($found)->toBe([]);
});

test('App\\ を参照する migration のフィクスチャで落ちる', function (string $fixture, string $line) {
    $found = MigrationSources::appReferences(RepositoryFiles::contents("tests/Fixtures/migrations/{$fixture}"));

    expect($found)->toHaveCount(1)
        ->and($found[0] ?? '')->toContain($line);
})->with([
    'use' => ['use-statement.php.fixture', 'use App\Enums\UserRole;'],
    '完全修飾の名前' => ['qualified-name.php.fixture', 'array_column(\App\Enums\UserRole::cases()'],
    '文字列の中' => ['string.php.fixture', "\$enum = 'App\\\\Enums\\\\UserRole';"],
]);

test('コメントを挟んで App\\ に続けた migration のフィクスチャで、すべての箇所を元の行の番号で落とす', function () {
    // コメントを消して前のトークンと App\ がつながると、App の直前の文字の条件で見逃す
    $found = MigrationSources::appReferences(RepositoryFiles::contents('tests/Fixtures/migrations/comment-glued.php.fixture'));

    expect($found)->toHaveCount(3)
        ->and($found[0] ?? '')->toStartWith('行 6: use')->toEndWith('App\Enums\UserRole;')
        ->and($found[1] ?? '')->toStartWith('行 7: use')->toEndWith('App\Enums\ProjectStatus;')
        ->and($found[2] ?? '')->toStartWith('行 18: $role = new')->toEndWith('\App\Enums\UserRole;');
});

test('コメントだけで App\\ に触れる migration のフィクスチャで通る', function () {
    $source = RepositoryFiles::contents('tests/Fixtures/migrations/comment-only.php.fixture');

    expect(substr_count($source, 'App\\'))->toBe(4)
        ->and(MigrationSources::appReferences($source))->toBe([]);
});

test('App\\ の検査が、大文字と小文字・グループ use・ダブルクォートの文字列を読み、ほかの名前の中の App を読まない', function (string $source, int $count) {
    expect(MigrationSources::appReferences("<?php\n{$source}\n"))->toHaveCount($count);
})->with([
    '小文字の名前空間' => ['use app\Enums\UserRole;', 1],
    'グループ use' => ['use App\{Enums\UserRole, Enums\ProjectStatus};', 1],
    'ダブルクォートの文字列' => ['$a = "App\\\\Enums\\\\UserRole";', 1],
    'ヒアドキュメント' => ["\$a = <<<TXT\nApp\\Enums\\UserRole\nTXT;", 1],
    'コメントを挟んだ use' => ['use/**/App\Enums\UserRole;', 1],
    '中身のあるコメントを挟んだ use' => ['use/* x */App\Enums\UserRole;', 1],
    '行末のコメントの後の use' => ["use// x\nApp\\Enums\\UserRole;", 1],
    'コメントを挟んだ new' => ['$a = new/**/\App\Enums\UserRole;', 1],
    '別の名前の中' => ['use Illuminate\Foundation\Application; $a = MyApp::class; $b = "MyApp\\\\X";', 0],
    'バックスラッシュの無い App' => ['$a = "App"; $b = App::class;', 0],
]);
