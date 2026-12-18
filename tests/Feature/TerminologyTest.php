<?php

use Illuminate\Support\Facades\File;
use Tests\Support\Terminology;

// AGENTS.md「用語定義」の「使わない言葉」が、アプリのコードとテストに無いこと（ExecPlan 006 U7。laravel-pest の中）。
// 語の一覧は AGENTS.md の表を実行時に読む。tests/Fixtures/ は、検出を確かめるフィクスチャ（tests/Fixtures/terms/）を
// 置くので除く。検出が働くことは tests/Fixtures/terms/ の各ファイルで確かめる。

/** 検査するディレクトリ（リポジトリのルートからの相対） */
const TERMINOLOGY_PATHS = ['app', 'config', 'database', 'resources', 'routes', 'tests'];

/** 検査から除くディレクトリ */
const TERMINOLOGY_EXCLUDED = ['tests/Fixtures'];

const TERMINOLOGY_FIXTURES = 'tests/Fixtures/terms';

/**
 * @return list<string> AGENTS.md から読んだ語
 */
function forbiddenTermsFromAgents(): array
{
    $markdown = file_get_contents(base_path('AGENTS.md'));
    if ($markdown === false) {
        throw new RuntimeException('AGENTS.md を読めない');
    }

    return Terminology::forbiddenTerms($markdown);
}

test('AGENTS.md の表から使わない言葉を1件以上読める', function () {
    $terms = forbiddenTermsFromAgents();

    expect($terms)->not->toBe([])
        ->and(array_filter($terms, fn (string $term): bool => str_contains($term, '・') || trim($term) !== $term))->toBe([]);
});

test('アプリのコードとテストに使わない言葉が無い', function (string $path) {
    $directory = base_path($path);
    $excluded = array_map(base_path(...), TERMINOLOGY_EXCLUDED);

    expect(File::allFiles($directory, hidden: true))->not->toBe([], "{$path} にファイルが無い")
        ->and(Terminology::violations($directory, forbiddenTermsFromAgents(), $excluded))->toBe([]);
})->with(TERMINOLOGY_PATHS);

test('使わない言葉のフィクスチャで、それぞれ語を検出する', function () {
    $terms = forbiddenTermsFromAgents();
    $files = File::files(base_path(TERMINOLOGY_FIXTURES));
    expect($files)->not->toBe([]);

    $detected = [];
    foreach ($files as $file) {
        $violations = Terminology::violations($file->getPathname(), $terms);
        expect($violations)->not->toBe([], "{$file->getFilename()} で語を検出しない");
        foreach ($violations as $violation) {
            $detected[] = substr($violation, strlen($file->getPathname().': '));
        }
    }

    // AGENTS.md の語はどれも、いずれかのフィクスチャで検出される（表に語を足したらフィクスチャも足す）
    expect(array_values(array_diff($terms, $detected)))->toBe([]);
});

test('除くディレクトリの中の語は数えない', function () {
    $fixtures = base_path(TERMINOLOGY_FIXTURES);

    expect(Terminology::violations($fixtures, forbiddenTermsFromAgents()))->not->toBe([])
        ->and(Terminology::violations($fixtures, forbiddenTermsFromAgents(), [base_path('tests/Fixtures')]))->toBe([]);
});

test('表の形が変わったら、語を0件として通さず失敗する', function (string $markdown, string $message) {
    expect(fn () => Terminology::forbiddenTerms($markdown))->toThrow(RuntimeException::class, $message);
})->with([
    '節が無い' => ["# 見出し\n\n| 使わない言葉 | 使う言葉 |\n|---|---|\n| 甲 | 乙 |\n", '節が無い'],
    '列が無い' => ["## 用語定義\n\n| 避ける言葉 | 使う言葉 |\n|---|---|\n| 甲 | 乙 |\n", '列が無い'],
    '語が無い' => ["## 用語定義\n\n| 使わない言葉 | 使う言葉 |\n|---|---|\n\n## 次の節\n", '1つも読めない'],
    '空の語' => ["## 用語定義\n\n| 使わない言葉 | 使う言葉 |\n|---|---|\n| 甲・ | 乙 |\n", '空の語'],
]);

test('表の語をセルの「・」で分け、表の外の文を読まない', function () {
    $markdown = "## 用語定義\n\n「丙」は使わない。\n\n| 使う言葉 | 使わない言葉 |\n|---|---|\n| 乙 | 甲・丁 |\n| 戊 | 甲 |\n\n表の後の「己」\n\n## 次の節\n\n| 使わない言葉 |\n|---|\n| 庚 |\n";

    expect(Terminology::forbiddenTerms($markdown))->toBe(['甲', '丁']);
});
