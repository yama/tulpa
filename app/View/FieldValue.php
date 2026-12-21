<?php

namespace App\View;

/**
 * 入力欄に出す値（ExecPlan 011 U2）。入力欄・複数行の入力欄・選択欄の部品が使う。
 *
 * - 送り直し（直前の入力がセッションにある）のときは、その欄の直前の値。文字列でない値（配列など）と、空にして送った欄
 *   （ConvertEmptyStringsToNull で null になる）は空文字。今の値に戻さない（消して送った欄が元に戻って見えないようにする）
 * - 送り直しでないときは、渡した今の値（無ければ空文字）
 */
final class FieldValue
{
    public static function for(string $name, string|int|null $value): string
    {
        $request = request();
        if ($request->hasSession() && $request->session()->hasOldInput()) {
            $old = $request->old($name);

            return is_string($old) ? $old : '';
        }

        return (string) $value;
    }
}
