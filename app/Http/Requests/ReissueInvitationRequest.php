<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * 登録リンクの再発行の入力（ExecPlan 023 U2、024 U2）。画面に出した時点の招待の版だけを受け取る。権限は、招待を探すコントローラーが確かめる
 */
final class ReissueInvitationRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [];
    }

    /**
     * 画面に出した時点の版。無い・数でない送信は、どの版とも合わない値（0）にして、版の違いと同じに断る
     */
    public function version(): int
    {
        $version = filter_var($this->input('version'), FILTER_VALIDATE_INT);

        return $version === false ? 0 : $version;
    }
}
