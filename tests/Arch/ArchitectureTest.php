<?php

use Illuminate\Support\Facades\File;
use Pest\Preset;
use Tests\Support\ArchRules;

// 設計の制約を Pest Architecture Testing で確かめる（ExecPlan 006 U7。scripts/verify.sh の laravel-arch）。
// - Pest のプリセット（php・security・laravel）: 対象は Pest が composer.json の autoload から決める名前空間
//   （App・Database\Factories・Database\Seeders。laravel は App だけ）。tests/ の名前空間は対象にならない
// - AGENTS.md の規約（tests/Support/ArchRules.php）: App に適用する。同じ規則が違反のクラスで落ちることは
//   tests/Arch/ArchRulesFixtureTest.php が確かめる

// arch()->preset() は PHPStan が型を追えない（TestCall の __call）ので、テストの中で Pest の Preset を直接作る
// （arch()->preset() も同じ Preset を作る。プリセットの期待は、作ったその場で評価される）
arch('PHP のプリセット', function () {
    (new Preset)->php();
});

arch('セキュリティのプリセット', function () {
    (new Preset)->security();
});

arch('Laravel のプリセット', function () {
    (new Preset)->laravel();
});

arch('AGENTS.md の規約を App で守る', function (string $rule) {
    ArchRules::apply($rule, 'App');
})->with(ArchRules::names());

test('イベントを登録するメソッドの一覧が、どれも Eloquent の静的メソッド', function (string $method) {
    $declared = array_filter(
        ArchRules::EVENT_REGISTRATION_SOURCES,
        fn (string $class): bool => method_exists($class, $method) && (new ReflectionMethod($class, $method))->isStatic(),
    );

    expect($declared)->not->toBe([]);
})->with(ArchRules::EVENT_REGISTRATION_METHODS);

test('イベントの登録の検出が、文字列とコメントを読まず、呼び出しの形を見つける', function () {
    $source = <<<'PHP'
        <?php
        // Post::created(fn () => null);
        $a = 'Post::observe(PostObserver::class)';
        Post::query()->where('created', true)->get();
        $post->created_at;
        Post :: created (fn () => null);
        static::SAVED(fn () => null);
        $post->observe(PostObserver::class);
        $post?->observe(PostObserver::class);
        PHP;

    expect(ArchRules::eventRegistrations($source))->toBe(['::created', '::SAVED', '->observe', '?->observe']);
});

test('Arch の検査を外す注釈が、Arch の読むディレクトリに無い', function () {
    // このファイル自身が一致しないよう、文字列を分けて組み立てる
    $marker = '@'.'pest-arch-ignore';
    $found = [];
    foreach (['app', 'database', 'tests'] as $directory) {
        foreach (File::allFiles(base_path($directory)) as $file) {
            if (str_contains($file->getContents(), $marker)) {
                $found[] = $file->getRelativePathname();
            }
        }
    }

    expect($found)->toBe([]);
});

/**
 * @return list<string> composer.json の autoload の PSR-4 のディレクトリ（Pest のプリセットと App の規則が読むもの）
 */
function archAutoloadDirectories(): array
{
    $composer = json_decode((string) file_get_contents(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR);
    $psr4 = is_array($composer) && is_array($composer['autoload'] ?? null) && is_array($composer['autoload']['psr-4'] ?? null)
        ? $composer['autoload']['psr-4']
        : throw new RuntimeException('composer.json に autoload.psr-4 が無い');

    return array_values(array_map(fn (mixed $directory): string => is_string($directory) ? $directory : throw new RuntimeException('autoload.psr-4 の値が文字列でない'), $psr4));
}

test('Arch の読む PHP ファイルは、どれも宣言がちょうど1つ', function () {
    $directories = archAutoloadDirectories();
    $offending = [];
    $count = 0;
    foreach ($directories as $directory) {
        foreach (File::allFiles(base_path($directory)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $count++;
            $declarations = ArchRules::declarations($file->getContents());
            if (count($declarations) !== 1) {
                $offending[] = $directory.$file->getRelativePathname().': '.count($declarations);
            }
        }
    }

    expect($directories)->toContain('app/')
        ->and($count)->toBeGreaterThan(0)
        ->and($offending)->toBe([]);
});

test('宣言の数え方が、::class と無名クラスを数えず、関数だけのファイルを 0 にする', function (string $source, array $expected) {
    expect(ArchRules::declarations($source))->toBe($expected);
})->with([
    '1つのクラス' => ["<?php\nnamespace App;\nfinal class Foo { public function a(): string { return Bar::class; } }", ['Foo']],
    'Enum とクラス' => ["<?php\nnamespace App;\nenum Status: string { case A = 'a'; }\nclass Foo {}", ['Status', 'Foo']],
    'インターフェースとトレイト' => ["<?php\ninterface Foo {}\ntrait Bar {}", ['Foo', 'Bar']],
    '無名クラス' => ["<?php\nreturn new class extends Base {};", []],
    '関数だけ' => ["<?php\nfunction helper(): void {}", []],
    'コメントと文字列の中' => ["<?php\n// class Foo {}\n\$a = 'class Bar {}';\nclass Baz {}", ['Baz']],
]);
