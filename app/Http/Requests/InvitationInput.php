<?php

namespace App\Http\Requests;

use App\Models\User;

/**
 * 招待の入力の検査（氏名とメールアドレス）。どの種類の招待の FormRequest も使う（access-control-and-roles.md「6.7」）。
 * 権限は、それぞれの FormRequest が、招待の種類を決めて Policy で判定する
 */
trait InvitationInput
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => User::emailRules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['name' => '氏名'];
    }
}
