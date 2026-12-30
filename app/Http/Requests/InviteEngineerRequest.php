<?php

namespace App\Http\Requests;

use App\Models\EngineerLead;
use App\Models\Invitation;
use App\Models\User;
use App\View\ReturnsToOwnScreen;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * エンジニアの招待の入力（ExecPlan 023 U1・U3）。見込みを選ばない招待と、見込みからの招待で使う。権限は入力の検査の前に Policy で判定する。
 * 登録済み・招待中のメールアドレスかは、操作（InviteEngineer）が確かめる
 */
final class InviteEngineerRequest extends FormRequest
{
    use ReturnsToOwnScreen;

    public function authorize(): Response
    {
        return Gate::inspect('create', Invitation::class);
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
        $lead = $this->route('engineerLead');

        return $lead instanceof EngineerLead
            ? route('agent.engineers.leads.invitations.create', $lead)
            : route('agent.engineers.invitations.create');
    }
}
