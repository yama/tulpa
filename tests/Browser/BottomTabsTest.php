<?php

use App\Models\User;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Pest\Browser\Api\PendingAwaitablePage;
use PHPUnit\Framework\ExpectationFailedException;
use Symfony\Component\Finder\Finder;
use Tests\Support\BottomTabs;
use Tests\Support\NarrowJourney;

use function Pest\Laravel\actingAs;

// 下部のタブの下端の検査（BottomTabs）が、ページの高さの端数で落ちず、離れたタブは落とすこと（ExecPlan 039 U6）

/** 本文の高さを決められる、タブのある画面を開き、下まで送る */
function bottomTabsPage(string $height): PendingAwaitablePage
{
    Route::get('/agent/tall', fn () => Blade::render(<<<'BLADE'
        <x-layouts::app title="高い画面">
            <x-page heading="高い画面">
                <div style="height: {{ $height }}"></div>
                <x-button>保存する</x-button>
            </x-page>
        </x-layouts::app>
        BLADE, ['height' => $height]))->middleware(['web', 'auth']);
    actingAs(User::factory()->agent()->makeOne());
    $page = visit('/agent/tall');
    $page->resize(375, 800);
    $page->script('scrollTo(0, document.documentElement.scrollHeight)');

    return $page;
}

/** タブの下端と画面の下端の差 */
const BOTTOM_TABS_GAP = 'Math.abs(document.querySelector(".dock").getBoundingClientRect().bottom - innerHeight)';

const BOTTOM_TABS_CHECK = BottomTabs::IS_AT_BOTTOM.'(document.querySelector(".dock").getBoundingClientRect())';

test('[039 U6-6] タブの下端の検査は、ページの高さに 0.5px の端数があっても通る', function () {
    $page = bottomTabsPage('1200px');
    // 本文の高さを、ページ全体の高さの端数がちょうど 0.5px になるように直す（文字の高さの端数を打ち消す）
    $page->script(<<<'JS'
        (() => {
            const filler = document.querySelector('main div[style]');
            const fraction = document.querySelector('body > div').getBoundingClientRect().height % 1;
            filler.style.height = `${1200.5 - fraction}px`;
            scrollTo(0, document.documentElement.scrollHeight);
        })()
        JS);

    $page->assertScript('document.querySelector("body > div").getBoundingClientRect().height % 1', 0.5)
        ->assertScript(BOTTOM_TABS_GAP, 0.5)
        ->assertScript(BOTTOM_TABS_CHECK);
    NarrowJourney::assertAction($page, 'main button', '保存する', tabs: true);
});

test('[039 U6-6] タブの下端の検査は、タブが画面の下端から 2px 離れていれば落ちる', function () {
    $page = bottomTabsPage('1200px');
    NarrowJourney::assertAction($page, 'main button', '保存する', tabs: true);
    $page->script('document.querySelector(".dock").style.bottom = "2px"');
    $page->script('scrollTo(0, 100)');

    $page->assertScript(BOTTOM_TABS_GAP, 2)->assertScript(BOTTOM_TABS_CHECK, false);
    $page->script('document.querySelector("main").style.paddingBottom = "900px"');
    expect(fn () => NarrowJourney::assertAction($page, 'main button', '保存する', tabs: true))->toThrow(ExpectationFailedException::class);
});

test('[039 U6-5] 主なボタンの検査は、タブが画面の下端に付いていても、ボタンがタブの下へ重なれば落ちる', function () {
    $page = bottomTabsPage('1200px');
    NarrowJourney::assertAction($page, 'main button', '保存する', tabs: true);
    // 送っても動かないボタンにして、タブの下に隠す
    $page->script('Object.assign([...document.querySelectorAll("main button")].at(-1).style, { position: "fixed", bottom: "10px", left: "10px", zIndex: 0 })');

    // タブの位置では落ちない状態なので、落ちる理由は隠れたことだけ
    $page->assertScript(BOTTOM_TABS_CHECK);
    expect(fn () => NarrowJourney::assertAction($page, 'main button', '保存する', tabs: true))->toThrow(ExpectationFailedException::class);
});

test('[039 U6-6] 画面の下端との完全一致で見る検査が、tests/Browser と tests/Support に残っていない', function () {
    $found = [];
    foreach (Finder::create()->files()->in([base_path('tests/Browser'), base_path('tests/Support')])->name('*.php') as $file) {
        if (preg_match('/={2,3}\s*(window\.)?innerHeight|innerHeight\s*={2,3}/', $file->getContents()) === 1) {
            $found[] = $file->getRelativePathname();
        }
    }

    expect($found)->toBe([]);
});
