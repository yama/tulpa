<?php

namespace App\Services;

use App\Models\DemoRun;

/**
 * 今、デモ中か（access-control-and-roles.md「6.21」。ExecPlan 040 U1）。印を読むのはここだけにする。
 *
 * - 呼ぶたびに DB を読み、結果を覚えない。同じプロセスが要求をまたいで動いても、始めた後とリセットした後に、前の答えを返さない
 * - 読めないとき（DB の失敗）は、例外をそのまま投げる。デモ中と見なすか（送信）、画面ごと止めるか（帯）は、呼ぶ側が決める
 */
final class DemoMode
{
    public function isActive(): bool
    {
        return DemoRun::query()->exists();
    }

    /**
     * 今のデモの印（デモ中でなければ null）
     */
    public function current(): ?DemoRun
    {
        return DemoRun::query()->first();
    }
}
