<?php

namespace App\View;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ViewErrorBag;
use SensitiveParameter;

/**
 * 直前の入力（old）を、それを送った画面でだけ使う。
 *
 * 直前の入力はセッションに1つしか無く、次に開いた画面が受け取る。入力の誤りで戻る前に、別のタブで同じ欄を持つ別の人の画面が
 * 先に開くと、前の人の入力がその人の欄に出て、そのまま保存できてしまう。戻る先の画面の URL を一緒に残し、違う画面では捨てる
 */
final class OldInputScreen
{
    private const SESSION_KEY = 'old_input_screen';

    /**
     * 入力を受け取ったときに呼ぶ（ReturnsToOwnScreen）。$url は、誤りがあれば戻る先の画面。誤りが無ければ使われずに消える
     */
    public static function remember(Request $request, #[SensitiveParameter] string $url): void
    {
        $request->session()->flash(self::SESSION_KEY, self::key($url));
    }

    /**
     * 画面を出す前に呼ぶ。別の画面の直前の入力なら、その誤りの文と一緒に捨てる。
     * 入力を伴わない誤りの文（操作の後に戻って伝えるもの）は残す
     */
    public static function keepOnlyFor(Request $request, #[SensitiveParameter] string $url): void
    {
        $session = $request->session();
        // 何も無い送信でも、入力は空の配列として残る。中身の数（hasOldInput()）では見分けられない
        if (! $session->exists('_old_input') || $session->get(self::SESSION_KEY) === self::key($url)) {
            return;
        }

        $session->forget('_old_input');
        View::share('errors', new ViewErrorBag);
    }

    /**
     * 登録リンクのように、URL に秘密の値が入る画面があるので、セッションには URL そのものを残さない
     */
    private static function key(#[SensitiveParameter] string $url): string
    {
        return hash('sha256', $url);
    }
}
