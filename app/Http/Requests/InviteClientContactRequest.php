<?php

namespace App\Http\Requests;

use App\Models\ClientContact;
use App\Models\Invitation;
use App\Models\User;
use App\View\ReturnsToOwnScreen;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * クライアント担当者の招待の入力（ExecPlan 024 U1・U2）。新しい担当者の招待と、既にいる担当者の招待で使う。
 * 権限は入力の検査の前に Policy で判定する（担当者の行を作るか直し、招待を作る）。どの会社・担当者かは URL で決め、送られた値からは決めない。招待できるメールアドレスかは、操作（InviteClientContact・ReinviteClientContact）が確かめる
 */
final class InviteClientContactRequest extends FormRequest
{
    use ReturnsToOwnScreen;

    public function authorize(): Response
    {
        $contact = $this->contact();
        $access = $contact === null ? Gate::inspect('create', ClientContact::class) : Gate::inspect('update', $contact);

        return $access->denied() ? $access : Gate::inspect('create', Invitation::class);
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
     * 検査に通らないときは、送った画面へ戻す（直前の URL に左右されない）。操作が断ったときにコントローラーが戻す先も、同じ画面にする
     */
    protected function getRedirectUrl(): string
    {
        $contact = $this->contact();

        return $contact === null
            ? route('agent.clients.contacts.invitations.create', $this->route('client'))
            : route('agent.clients.contacts.reinvitations.create', $contact);
    }

    /**
     * 招待する、既にいる担当者（新しい担当者の招待では null）
     */
    private function contact(): ?ClientContact
    {
        $contact = $this->route('clientContact');

        return $contact === null || $contact instanceof ClientContact
            ? $contact
            : throw new LogicException('InviteClientContactRequest を、担当者を結び付けないルートで使っている');
    }
}
