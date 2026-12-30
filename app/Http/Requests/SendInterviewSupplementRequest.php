<?php

namespace App\Http\Requests;

use App\Actions\InterviewSupplementLinkRules;
use App\Exceptions\UnusableInterviewSupplementLinkException;
use App\Http\Controllers\InterviewSupplementLinkController;
use App\Services\LinkIssuance;
use App\View\ReturnsToOwnScreen;
use Illuminate\Foundation\Http\FormRequest;

/**
 * リンクを受け取った人が、面談の補足を送る入力（ExecPlan 036 U2。access-control-and-roles.md「6.18」）。
 * 使えないリンクかを、入力の検査の前に確かめる（使えないリンクの応答が、入力の誤りの有無で変わらないように）
 */
final class SendInterviewSupplementRequest extends FormRequest
{
    use InterviewSupplementContent;
    use ReturnsToOwnScreen;

    /**
     * @throws UnusableInterviewSupplementLinkException 使えないリンク
     */
    public function authorize(InterviewSupplementLinkRules $rules): bool
    {
        $rules->usable($this->token());

        return true;
    }

    /**
     * 検査に通らないときは、同じリンクの画面へ戻す（直前の URL に左右されない）
     */
    protected function getRedirectUrl(): string
    {
        return InterviewSupplementLinkController::url(app(LinkIssuance::class), $this->token());
    }

    private function token(): string
    {
        $token = $this->route('token');

        return is_string($token) ? $token : throw new UnusableInterviewSupplementLinkException;
    }
}
