<?php

namespace App\View;

/**
 * 操作の結果の通知（保存の後の移り先に出す文。ExecPlan 011 U2）。<x-page> とログイン画面が出し、<x-notice> で描く。
 *
 * ARIA のロールの名前をビュー（resources/views/）に直に書かない。Tailwind の走査はビューの単語を拾うので、
 * daisyUI の同じ名前の部品（固定の色 --color-black を使う）が生成物の CSS に入り、色の検査（ViewStyle）に反する
 */
final class Notice
{
    /** 通知の文を入れるセッション（1回だけの値）のキー */
    public const SESSION_KEY = 'notice';

    /** 通知表示の ARIA のロール（今の読み上げを遮らずに伝える） */
    public const ROLE = 'status';

    /**
     * 今の要求で出す通知の文（無ければ null）
     */
    public static function message(): ?string
    {
        $message = session(self::SESSION_KEY);

        return is_string($message) ? $message : null;
    }
}
