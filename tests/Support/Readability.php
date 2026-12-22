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
 *   画像の大きさが 0 になり見えない）ときだけ外す。複数行の入力欄の送りと選択欄の矢印も外す（axe が判定できないため）
 * - コントラストを判定できない文字が残ったら失敗にする
 * 飾りは検査のあとも外れたまま。画面を移れば元に戻る
 */
final class Readability
{
    private const PREPARE = <<<'JS'
        (() => {
            // ボタンやリンクの色が替わる途中なら、替わった後の色にする
            document.getAnimations().forEach((animation) => animation.finish());

            // 下部のタブの、今の項目の下の線。文字に重ならない飾りだが、axe は短い項目名のコントラストを判定できなくなる。
            // 複数行の入力欄の送り（overflow: auto）。axe（4.10）は overflow が auto・scroll の要素の箱を、枠線を含まない scrollWidth・
            // scrollHeight で測るので、枠線のある入力欄は自分の地に収まらない（一部が隠れている）と見なし、文字のコントラストを判定しない。
            // 選択欄の右端の矢印（daisyUI が地のグラデーションで描く）。文字に重ならないが、axe は地のグラデーションがあると判定しない。
            // どちらも外しても文字と地の色は変わらない（ExecPlan 011 U9）。重ねる層の無い style なので、daisyUI の部品の指定より勝つ
            const style = document.createElement('style');
            style.textContent = '.dock > [aria-current]::after { display: none } textarea { overflow: hidden } select { background-image: none }';
            document.head.append(style);

            // 横に送る領域（狭い画面の表）。送りの外の文字は、axe には地（body）からはみ出して見え（一部が隠れている）、判定されない。
            // 送りをやめて中身を並べ切り、地（html と body）をその右端まで広げる。文字と地の色は変わらない（ExecPlan 011 U9）
            const root = document.documentElement;
            let right = 0;
            for (const element of document.querySelectorAll('body *')) {
                const overflowX = getComputedStyle(element).overflowX;
                if ((overflowX === 'auto' || overflowX === 'scroll') && element.scrollWidth > element.clientWidth) {
                    right = Math.max(right, element.getBoundingClientRect().left + element.scrollWidth);
                    element.style.overflowX = 'visible';
                }
            }
            if (right > root.clientWidth) {
                root.style.minWidth = document.body.style.minWidth = `${Math.ceil(right)}px`;
            }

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
