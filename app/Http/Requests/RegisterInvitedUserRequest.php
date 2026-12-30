<?php

namespace App\Http\Requests;

use App\Actions\InvitationRules;
use App\Exceptions\UnusableInvitationException;
use App\View\ReturnsToOwnScreen;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/**
 * 登録リンクから送る入力。どの種類の招待も同じ（ExecPlan 023 U1。access-control-and-roles.md「6.6」「6.7」）
 *
 * - 使えないリンクかを、入力の検査の前に確かめる（使えないリンクの応答が、入力の誤りの有無で変わらないように）
 * - 受け取るのは氏名とパスワードだけ。ほかの値（role・email・client_id など）は送られても使わない
 * - パスワードは直前の入力に残らない（Laravel の例外の処理が password と password_confirmation を flash しない）
 */
final class RegisterInvitedUserRequest extends FormRequest
{
    use ReturnsToOwnScreen;

    /**
     * @throws UnusableInvitationException 使えないリンク
     */
    public function authorize(): bool
    {
        InvitationRules::usable($this->token());

        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['name' => '氏名'];
    }

    /**
     * 検査に通らないときは、同じリンクの画面へ戻す（直前の URL に左右されない）
     */
    protected function getRedirectUrl(): string
    {
        return route('invitations.show', $this->token());
    }

    private function token(): string
    {
        $token = $this->route('token');

        return is_string($token) ? $token : throw new UnusableInvitationException;
    }
}
