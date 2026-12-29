<?php

namespace App\Http\Requests;

use App\Models\ClientContact;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * クライアント担当者の招待の入力（ExecPlan 024 U1）。権限は入力の検査の前に Policy で判定する（担当者の行と招待の両方を作る）。
 * どの会社かは URL で決め、送られた値からは決めない。招待できるメールアドレスかは、操作（InviteClientContact）が確かめる
 */
final class InviteClientContactRequest extends FormRequest
{
    public function authorize(): Response
    {
        $contact = Gate::inspect('create', ClientContact::class);

        return $contact->denied() ? $contact : Gate::inspect('create', Invitation::class);
    }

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

    /**
     * 検査に通らないときは、送った画面へ戻す（直前の URL に左右されない）
     */
    protected function getRedirectUrl(): string
    {
        return route('agent.clients.contacts.invitations.create', $this->route('client'));
    }
}
