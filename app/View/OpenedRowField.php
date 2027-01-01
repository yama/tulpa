<?php

namespace App\View;

use App\Exceptions\ChangedSinceOpenedException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;

/**
 * 編集の画面を開いた時点の内容（App\Actions\OpenedRow::key()）を、隠し欄で受け渡す。
 * 画面のフォームは autocomplete="off" にする。読み込み直したときにブラウザが直前の値を入力欄へ戻すと、隠し欄だけが新しくなり、
 * 間に入った変更を見せないまま上書きできてしまう
 */
final class OpenedRowField
{
    public const NAME = 'opened_row';

    /** 断ったときの誤りの名前。あれば、画面は今の内容を出す */
    public const CHANGED = 'changed_since_opened';

    /**
     * 送られた値。無いか文字列でなければ空文字（今の内容と必ず違うので、操作が断る）
     */
    public static function sent(Request $request): string
    {
        $value = $request->input(self::NAME);

        return is_string($value) ? $value : '';
    }

    /**
     * 画面が隠し欄に入れる値。入力の誤りで開き直したときは、最初に開いた時点の値のまま送る（入力欄も、そのとき入れた値のまま）。
     * そのとき値が送られていなければ（この欄が無い頃に開いた画面など）、今の値で埋めず空文字にし、次の送信も断る。
     * 先に OldInputScreen::keepOnlyFor() で、別の画面の入力を捨てておく
     */
    public static function toSend(Request $request, string $currentKey): string
    {
        $session = $request->session();
        $errors = $session->get('errors');
        $isRefused = $errors instanceof ViewErrorBag && $errors->has(self::CHANGED);
        if ($isRefused || ! $session->hasOldInput()) {
            return $currentKey;
        }
        $opened = $request->old(self::NAME);

        return is_string($opened) ? $opened : '';
    }

    /**
     * 断ったときに、入力を残して編集の画面へ戻す。今の内容を見せるので、開いた時点の値は残さず、今の値を送り直せるようにする
     */
    public static function sendBack(Request $request, string $screen, ChangedSinceOpenedException $exception): RedirectResponse
    {
        return redirect()->to($screen)
            ->withInput($request->except(self::NAME))
            ->withErrors([self::CHANGED => $exception->getMessage()]);
    }
}
