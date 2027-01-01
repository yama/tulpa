<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\ExpectationFailedException;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;

use function Pest\Laravel\actingAs;

// ログイン画面が、明るい表示と暗い表示のどちらでも読めることを確かめる（ExecPlan 008 U4）。
// 403・入口・行き先の画面は、RoleJourneyTest が通しの中で確かめる

// 上の帯がデモ中かを DB から読む（ExecPlan 040 U1）
uses(RefreshDatabase::class);

test('ログイン画面は、誤りの文が出ていても、端末の設定の配色で読める', function (string $scheme) {
    $page = $scheme === 'dark' ? visit('/login')->inDarkMode() : visit('/login')->inLightMode();

    $page->assertScript('getComputedStyle(document.documentElement).colorScheme', $scheme);
    Readability::assertClean($page);

    $page->press('ログイン');
    $page->assertScript('document.querySelectorAll("[role=alert]").length', 2);
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
})->with(['light', 'dark']);

// 検査が、主ボタンの色を見落とさないこと（Readability の説明の「判定できない」に落ちると、違反が出ない）
test('読みやすさの検査は、主ボタンの文字が読みにくい色を落とす', function () {
    $page = visit('/login')->inDarkMode();
    Readability::assertClean($page);

    // daisyUI の標準の dark の主ボタンの色（コントラスト比 4.12）
    $page->script('document.documentElement.style.setProperty("--color-primary", "oklch(58% 0.233 277.117)")');

    expect(fn () => Readability::assertClean($page))->toThrow(ExpectationFailedException::class, 'btn-primary');
});

// 複数行の入力欄と選択欄の文字を、判定できないに落とさず判定すること（axe は枠線と送りのある入力欄と、地のグラデーションで矢印を描く
// 選択欄を判定できない。Readability の説明。ExecPlan 011 U9）
test('読みやすさの検査は、複数行の入力欄と選択欄の文字のコントラストを判定し、読みにくい色を落とす', function (string $element, string $scheme) {
    Route::get('/agent/fields', fn () => Blade::render(<<<'BLADE'
        <x-layouts::app title="入力欄">
            <x-page heading="入力欄">
                <x-textarea name="notes" label="社内用メモ" value="1行目の文" />
                <x-textarea name="empty" label="空の欄" />
                <x-select name="choice" label="選択欄" :options="['a' => '1つ目', 'b' => '2つ目']" placeholder="選んでください" />
            </x-page>
        </x-layouts::app>
        BLADE))->middleware(['web', 'auth']);
    actingAs(User::factory()->agent()->makeOne());

    $page = $scheme === 'dark' ? visit('/agent/fields')->inDarkMode() : visit('/agent/fields')->inLightMode();
    $page->assertScript('document.querySelectorAll("textarea, select").length', 3);
    Readability::assertClean($page);

    // 白い地に、ほぼ白の文字（コントラスト比 1.2 ほど。1:1 は axe が「判定できない」に分けるので避ける）
    $page->script("(() => { const field = document.querySelector('{$element}'); field.style.backgroundColor = 'rgb(255, 255, 255)'; field.style.color = 'rgb(235, 235, 235)'; })()");

    expect(fn () => Readability::assertClean($page))->toThrow(ExpectationFailedException::class, "<{$element}");
})->with(['textarea', 'select'])->with(['light', 'dark']);

// 狭い画面で横に送る表の、送りの外の文字も判定すること（axe には地からはみ出して見え、判定されない。Readability の説明。ExecPlan 011 U9）
test('読みやすさの検査は、狭い画面で横に送る表の、送りの外の文字のコントラストも判定し、読みにくい色を落とす', function (string $scheme) {
    Route::get('/agent/wide-table', fn () => Blade::render(<<<'BLADE'
        <x-layouts::app title="横に送る表">
            <x-page heading="横に送る表">
                <x-table :headings="['1列目の見出し', '2列目の見出し', '3列目の見出し', '4列目の見出し', '右端の列の見出し']" empty="行がありません。">
                    <tr><td>1列目</td><td>2列目</td><td>3列目</td><td>4列目</td><td>右端の列の値</td></tr>
                </x-table>
            </x-page>
        </x-layouts::app>
        BLADE))->middleware(['web', 'auth']);
    actingAs(User::factory()->agent()->makeOne());

    $page = $scheme === 'dark' ? visit('/agent/wide-table')->inDarkMode() : visit('/agent/wide-table')->inLightMode();
    $page->resize(390, 844);
    // 右端の列が、表の送りの外（画面の右の外）にある
    $page->assertScript('document.querySelector("td:last-child").getBoundingClientRect().left > innerWidth');
    Readability::assertClean($page);

    // 黒に近い地に、黒に近い文字
    $page->script('(() => { const cell = document.querySelector("td:last-child"); cell.style.backgroundColor = "rgb(50, 50, 50)"; cell.style.color = "rgb(60, 60, 60)"; })()');

    expect(fn () => Readability::assertClean($page))->toThrow(ExpectationFailedException::class, '右端の列の値');
})->with(['light', 'dark']);

// 選択欄の地から外すのは daisyUI の矢印の形のときだけで、本物の画像や全面のグラデーションは外さず、判定できない側で落とすこと（ExecPlan 011 U9）
test('読みやすさの検査は、選択欄の地に矢印でない画像やグラデーションがあると落とす', function (string $background) {
    Route::get('/agent/select-background', fn () => Blade::render(<<<'BLADE'
        <x-layouts::app title="選択欄">
            <x-page heading="選択欄">
                <x-select name="choice" label="選択欄" :options="['a' => '1つ目', 'b' => '2つ目']" placeholder="選んでください" />
            </x-page>
        </x-layouts::app>
        BLADE))->middleware(['web', 'auth']);
    actingAs(User::factory()->agent()->makeOne());

    $page = visit('/agent/select-background');
    Readability::assertClean($page);

    $page->script('(() => { const select = document.querySelector("select"); select.style.background = '.json_encode($background, JSON_THROW_ON_ERROR).'; })()');

    // 判定できない文字の一覧（失敗の比べの実際の値）に、選択欄が入る
    try {
        Readability::assertClean($page);
        $undetermined = null;
    } catch (ExpectationFailedException $exception) {
        expect($exception->getMessage())->toContain('コントラストを判定できない文字がある');
        $undetermined = $exception->getComparisonFailure()?->getActualAsString();
    }
    expect($undetermined)->toBeString()->toContain('<select');
})->with([
    '画像' => ['url("data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22/%3E") no-repeat 0 0 / 4px 4px, white'],
    '全面のグラデーション' => ['linear-gradient(90deg, white, rgb(240, 240, 240)) no-repeat'],
    '繰り返す小さなグラデーション' => ['linear-gradient(45deg, white 50%, rgb(240, 240, 240) 50%) 0 0 / 4px 4px repeat, white'],
]);
