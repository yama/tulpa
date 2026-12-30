<?php

namespace App\Http\Requests;

use App\Models\User;
use App\View\ReturnsToOwnScreen;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;
use LogicException;

/**
 * 再設定リンクから送る入力（ExecPlan 026 U1。access-control-and-roles.md「6.6」「6.9」）
 *
 * - 使えるリンクかは、ここで見ない。入力の誤りの文は、リンクとメールアドレスの登録の有無によらず同じになる
 * - 受け取るのはメールアドレスとパスワードだけ。ほかの値（role・name など）は送られても使わない
 * - パスワードは直前の入力に残らない（Laravel の例外の処理が password と password_confirmation を flash しない）
 */
final class ResetPasswordRequest extends FormRequest
{
    use ReturnsToOwnScreen;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'email' => User::emailRules(),
            'password' => ['required', Password::defaults(), 'confirmed'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['password' => '新しいパスワード'];
    }

    /**
     * 検査に通らないときは、同じリンクの画面へ戻す（直前の URL に左右されない）
     */
    protected function getRedirectUrl(): string
    {
        $token = $this->route('token');

        return route('password.reset', is_string($token) ? $token : throw new LogicException('ルートに再設定リンクの値が無い'));
    }
}
