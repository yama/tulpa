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
 * @return array<string, string> composer.json の autoload の PSR-4（名前空間の接頭辞 → ディレクトリ。Pest のプリセットと App の規則が読むもの）
 */
function archAutoloadPsr4(): array
{
    $composer = json_decode((string) file_get_contents(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR);
    $psr4 = is_array($composer) && is_array($composer['autoload'] ?? null) && is_array($composer['autoload']['psr-4'] ?? null)
        ? $composer['autoload']['psr-4']
        : throw new RuntimeException('composer.json に autoload.psr-4 が無い');

    $map = [];
    foreach ($psr4 as $prefix => $directory) {
        if (! is_string($prefix) || ! is_string($directory)) {
            throw new RuntimeException('autoload.psr-4 の接頭辞か値が文字列でない');
        }
        $map[$prefix] = $directory;
    }

    return $map;
}

test('Arch の読む PHP ファイルは、どれも置き場から決まる名前の宣言がちょうど1つ', function () {
    // Pest の Arch は、2つ目の宣言・宣言の無いファイル・置き場と名前の食い違う宣言を読まない（全規則とプリセットが素通りする）
    $psr4 = archAutoloadPsr4();
    $offending = [];
    $count = 0;
    foreach ($psr4 as $prefix => $directory) {
        foreach (File::allFiles(base_path($directory)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $count++;
            $relative = substr($file->getRelativePathname(), 0, -strlen('.php'));
            $expected = rtrim($prefix, '\\').'\\'.str_replace('/', '\\', $relative);
            $declarations = ArchRules::declarations($file->getContents());
            if ($declarations !== [$expected]) {
                $offending[] = $directory.$file->getRelativePathname().': '.(implode(', ', $declarations) ?: '宣言なし')." （期待: {$expected}）";
            }
        }
    }

    expect($psr4)->toHaveKey('App\\')
        ->and($count)->toBeGreaterThan(0)
        ->and($offending)->toBe([]);
});

test('宣言の数え方が、名前空間を付け、::class と無名クラスを数えず、関数だけのファイルを 0 にする', function (string $source, array $expected) {
    expect(ArchRules::declarations($source))->toBe($expected);
})->with([
    '1つのクラス' => ["<?php\nnamespace App;\nfinal class Foo { public function a(): string { return Bar::class; } }", ['App\Foo']],
    'Enum とクラス' => ["<?php\nnamespace App\Models;\nenum Status: string { case A = 'a'; }\nclass Foo {}", ['App\Models\Status', 'App\Models\Foo']],
    'インターフェースとトレイト（名前空間なし）' => ["<?php\ninterface Foo {}\ntrait Bar {}", ['Foo', 'Bar']],
    '無名クラス' => ["<?php\nreturn new class extends Base {};", []],
    '関数だけ' => ["<?php\nfunction helper(): void {}", []],
    'コメントと文字列の中' => ["<?php\n// class Foo {}\n\$a = 'class Bar {}';\nclass Baz {}", ['Baz']],
]);

test('参照する名前の解決が、use 文・別名・グループ use・完全修飾・相対・名前空間を読む', function (string $source, array $expected) {
    $names = ArchRules::referencedNames($source);

    foreach ($expected as $name) {
        expect($names)->toContain($name);
    }
})->with([
    'use と別名' => ["<?php\nnamespace App;\nuse Illuminate\Support\Facades\Redis as Kv;\nKv::get('x');", ['Illuminate\Support\Facades\Redis']],
    'グローバルの use' => ["<?php\nnamespace App;\nuse Redis;\nRedis::get('x');", ['Redis']],
    'グループ use' => ["<?php\nnamespace App;\nuse Illuminate\{Redis\RedisManager, Support\Facades\Redis as R};\nR::get('x');", ['Illuminate\Redis\RedisManager', 'Illuminate\Support\Facades\Redis']],
    '完全修飾' => ["<?php\nnamespace App;\n\\RedisCluster::class;", ['RedisCluster']],
    '別名の下の修飾名' => ["<?php\nnamespace App;\nuse Illuminate\Redis as R;\nnew R\RedisManager(\$app, 'x', []);", ['Illuminate\Redis\RedisManager']],
    '相対の名前' => ["<?php\nnamespace App;\nnamespace\Redis::get('x');", ['App\Redis']],
    '名前空間なしの修飾しない名前' => ["<?php\nRedis::get('x');", ['Redis']],
    '属性' => ["<?php\nnamespace App;\nuse Illuminate\Database\Eloquent\Attributes as A;\n#[A\Boot]\nfunction f() {}", ['Illuminate\Database\Eloquent\Attributes\Boot']],
]);

test('参照する名前の解決が、名前空間の下の同名・メソッド名・関数と定数の use・文字列とコメントを Redis にしない', function (string $source) {
    expect(ArchRules::matching(ArchRules::referencedNames($source), ArchRules::REDIS_NAMES))->toBe([]);
})->with([
    '名前空間の下の Redis' => ["<?php\nnamespace App\Support;\nRedis::get('x');\nnew Redis;"],
    'メソッドと定数の名前' => ["<?php\nnamespace App;\n\$a->redis();\n\$a?->Redis;\nFoo::Redis;\nFoo::redis();\nfunction redis() {}"],
    '関数と定数の use' => ["<?php\nnamespace App;\nuse function Redis\connect;\nuse const Redis\PORT;"],
    'クロージャの use' => ["<?php\nnamespace App;\n\$f = function () use (\$redis) { return \$redis; };"],
    '文字列とコメント' => ["<?php\nnamespace App;\n// \\Redis::get('x');\n\$a = 'Illuminate\Support\Facades\Redis';"],
]);

test('読めない use 文は、素通りさせず例外にする', function () {
    expect(fn () => ArchRules::referencedNames("<?php\nnamespace App;\nuse ;"))->toThrow(RuntimeException::class);
});
