<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * オーナーが代わりに再設定リンクを出すときの入力（ExecPlan 026 U4）。画面に出した時点の版だけを受け取る。権限は、相手を探すコントローラーが確かめる
 */
final class IssuePasswordResetLinkRequest extends FormRequest
{
    /** どの版とも合わない値 */
    private const UNKNOWN = -1;

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [];
    }

    /**
     * 画面に出した時点の版（PasswordResetEvent::lastIssuedId()）。空は、まだ出していないこと（0）を表す。
     * 欄が無い・正しい番号でない送信は、どの版とも合わない値にして、版の違いと同じに断る
     */
    public function version(): int
    {
        if (! $this->exists('version')) {
            return self::UNKNOWN;
        }
        $value = $this->input('version');
        // 空の文字は、Laravel が null に替える
        if ($value === null || $value === '') {
            return 0;
        }
        $version = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $version === false ? self::UNKNOWN : $version;
    }
}
