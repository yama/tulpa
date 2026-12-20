<?php

namespace Tests\Support;

use Pest\Browser\Api\PendingAwaitablePage;

/**
 * ブラウザで開いたページの読みやすさ（文字と地のコントラスト、名前の無い入力欄やボタンなど）を確かめる（ExecPlan 008 U4）。
 *
 * 検査は Pest の assertNoAccessibilityIssues()（中身は axe）の既定の段階（重大と深刻）。axe は、地に画像や疑似要素のある
 * 文字のコントラストを「判定できない」に分け、Pest はそれを違反に数えない。daisyUI のボタンと誤りの表示は、ざらつきの画像
 * （--fx-noise）を常に地に持つので、そのままでは主ボタンの文字が読めない色でも通る。そこで次の2つを足す:
 * - 文字の見え方に関わらない飾りを外してから検査する（PREPARE）。ざらつきの画像は、テーマが使わない（--noise が 0 で、
 *   画像の大きさが 0 になり見えない）ときだけ外す
 * - コントラストを判定できない文字が残ったら失敗にする
 * 飾りは検査のあとも外れたまま。画面を移れば元に戻る
 */
final class Readability
{
    private const PREPARE = <<<'JS'
        (() => {
            // ボタンやリンクの色が替わる途中なら、替わった後の色にする
            document.getAnimations().forEach((animation) => animation.finish());

            // 下部のタブの、今の項目の下の線。文字に重ならない飾りだが、axe は短い項目名のコントラストを判定できなくなる
            const style = document.createElement('style');
            style.textContent = '.dock > [aria-current]::after { display: none }';
            document.head.append(style);

            const root = document.documentElement;
            if (getComputedStyle(root).getPropertyValue('--noise').trim() !== '0') {
                return;
            }
            root.style.setProperty('--fx-noise', 'none');
            // 残るのは「none, none」。axe は none だけでないと画像があると見なすので、揃える
            for (const element of document.querySelectorAll('*')) {
                if (getComputedStyle(element).backgroundImage === 'none, none') {
                    element.style.backgroundImage = 'none';
                }
            }
        })()
        JS;

    private const UNDETERMINED_CONTRASTS = <<<'JS'
        (async () => {
            const { incomplete } = await window.axe.run({ runOnly: ['color-contrast'] });

            return incomplete.flatMap((rule) => rule.nodes).map((node) => `${node.html} ${node.any.map((check) => check.message).join(' ')}`).join('\n');
        })()
        JS;

    public static function assertClean(PendingAwaitablePage $page): void
    {
        // CSS が当たる前だと --noise を読めないので、読み込みが終わってから外す
        $page->assertScript('document.readyState === "complete"');
        $page->script(self::PREPARE);

        $page->assertNoAccessibilityIssues();
        expect($page->script(self::UNDETERMINED_CONTRASTS))->toBe('', 'コントラストを判定できない文字がある');
    }
}
