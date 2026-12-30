<?php

namespace App\Http\Requests;

use App\Models\User;
use App\View\ReturnsToOwnScreen;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 再設定リンクを頼む入力（ExecPlan 026 U3）。形だけを見て、登録の有無は見ない（応答を返す前に DB を読まない）
 */
final class ForgotPasswordRequest extends FormRequest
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
        return ['email' => User::emailRules()];
    }

    protected function getRedirectUrl(): string
    {
        return route('password.request');
    }
}
