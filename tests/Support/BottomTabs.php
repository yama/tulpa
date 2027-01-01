<?php

namespace Tests\Support;

/**
 * 狭い画面の下部のタブ（.dock）が、画面の下端に付いているかの検査（ブラウザテストの中で実行する JavaScript。ExecPlan 039 U6）。
 *
 * タブは sticky なので、下まで送ったときの下端は、ページの高さの端数（1px 未満）だけ、画面の下端とずれる。ずれを 1px 未満まで許し、
 * 完全一致では見ない（画面の文や行の高さが変わるだけで落ちる）
 */
final class BottomTabs
{
    /** タブの枠（getBoundingClientRect() の値）を渡すと、高さがあり、画面の下端に付いていれば true を返す関数 */
    public const IS_AT_BOTTOM = '((tabs) => tabs.height > 0 && Math.abs(tabs.bottom - innerHeight) < 1)';
}
