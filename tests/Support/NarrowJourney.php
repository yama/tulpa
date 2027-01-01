<?php

namespace Tests\Support;

use Pest\Browser\Api\PendingAwaitablePage;

/**
 * 狭い画面（既定は幅 390px）のブラウザで、人の操作を通すテストの共通の検査（ExecPlan 024 U4 のテストから 030 U3 で移した）
 */
final class NarrowJourney
{
    /** 項目の値と登録リンクが、どれも自分の枠（カード）からはみ出していないか */
    private const VALUES_FIT = <<<'JS'
        [...document.querySelectorAll('main dd, main [x-ref=text]')].every((value) => value.scrollWidth <= value.clientWidth
            && value.getBoundingClientRect().right <= value.closest('.card').getBoundingClientRect().right)
        JS;

    /**
     * 新しいブラウザの狭い画面で $url を開く。前の人のブラウザは、開いたまま残る
     */
    public static function open(string $url, bool $dark = false, int $width = 390): PendingAwaitablePage
    {
        BrowserMemory::forget();
        $page = $dark ? visit($url)->inDarkMode() : visit($url)->inLightMode();
        $page->resize($width, 844);

        return $page;
    }

    /**
     * 着いた画面を、見出しとパスで確かめ（どちらも満たすまで待つ）、横にはみ出さず、JavaScript のエラーが無く、読みやすいことを見る
     */
    public static function assertScreen(PendingAwaitablePage $page, string $path, string $heading, int $width = 390): void
    {
        $page->assertScript('[...document.querySelectorAll("h1")].map((h1) => h1.textContent.trim()).join()', $heading)
            ->assertPathIs($path)
            // CSS の読み込みの前や、取得に失敗した画面を見て、コントラストとはみ出しの検査が空振りしないようにする
            ->assertScript('document.readyState', 'complete')
            ->assertScript('getComputedStyle(document.documentElement).getPropertyValue("--color-base-100").trim() !== ""')
            ->assertScript('[innerWidth, document.documentElement.scrollWidth <= innerWidth]', [$width, true])
            // Readability は、送る領域の送りを外すので、その前に見る
            ->assertScript(self::VALUES_FIT);
        PageSmoke::assertClean($page);
        Readability::assertClean($page);
    }

    /**
     * 押す先（$target のセレクタ）が1つだけあり、送れば、下部のタブにも、ほかの要素にも隠れずに押せることを、座標で確かめる。
     * 画面の最後にあるものは、送り切ったところで見ることになる。
     * 折り返したリンクは、枠の中央が行の間（押せない所）になりうるので、どの行も押せることを見る。$tabs は下部のタブのある画面（エージェントかオーナーのログイン後）か
     */
    public static function assertAction(PendingAwaitablePage $page, string $target, string $label, bool $tabs): void
    {
        [$target, $label] = array_map(fn (string $value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), [$target, $label]);
        $isAtBottom = BottomTabs::IS_AT_BOTTOM;
        $page->assertScript(<<<JS
            (() => {
                const actions = [...document.querySelectorAll({$target})].filter((element) => element.textContent.trim() === {$label});
                actions[0]?.scrollIntoView({ block: 'center', behavior: 'instant' });
                const lines = [...(actions[0]?.getClientRects() ?? [])];
                const tabs = document.querySelector('.dock')?.getBoundingClientRect();

                return actions.length === 1 && lines.length > 0 && lines.every((line) => line.height > 0 && line.top >= 0 && line.left >= 0 && line.right <= innerWidth
                    && line.bottom <= (tabs?.top ?? innerHeight)
                    && actions[0].contains(document.elementFromPoint(line.left + line.width / 2, line.top + line.height / 2)))
                    && (tabs ? {$isAtBottom}(tabs) : 'none');
            })()
            JS, $tabs ? true : 'none');
    }

    /**
     * 主なボタンが隠れずに押せることを確かめてから押す。$tabs は assertAction() と同じ
     */
    public static function press(PendingAwaitablePage $page, string $label, bool $tabs, string $element = 'button'): void
    {
        self::assertAction($page, "main {$element}", $label, $tabs);
        BrowserActions::press($page, "main {$element}:text-is(\"{$label}\")");
    }
}
