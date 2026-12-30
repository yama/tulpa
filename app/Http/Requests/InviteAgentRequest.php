<?php

namespace App\Http\Requests;

use App\Enums\InvitationType;
use App\Models\Invitation;
use App\View\ReturnsToOwnScreen;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * エージェントの招待の入力（ExecPlan 030 U1。access-control-and-roles.md「6.12」）。権限は入力の検査の前に Policy で判定する（オーナーだけ）。
 * 登録済み・招待中のメールアドレスかは、操作（InviteAgent）が確かめる
 */
final class InviteAgentRequest extends FormRequest
{
    use InvitationInput;
    use ReturnsToOwnScreen;

    public function authorize(): Response
    {
        return Gate::inspect('create', [Invitation::class, InvitationType::Agent]);
    }

    /**
     * 検査に通らないときは、送った画面へ戻す（直前の URL に左右されない）
     */
    protected function getRedirectUrl(): string
    {
        return route('owner.agents.invitations.create');
    }
}
