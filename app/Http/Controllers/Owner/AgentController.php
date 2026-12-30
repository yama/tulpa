<?php

namespace App\Http\Controllers\Owner;

use App\Enums\InvitationType;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Invitation;
use App\Models\User;
use App\Services\LinkIssuance;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * エージェントの一覧（ExecPlan 030 U2、032 U1。access-control-and-roles.md「6.12」「6.14」）。招待中の人と、登録済みのエージェントを並べる。オーナーだけが開ける。
 * 登録済みの人は、無効にする・有効に戻すことだけができ（AgentDeactivationController）、編集と削除は作らない
 */
final class AgentController extends Controller
{
    public function index(LinkIssuance $links): View
    {
        Gate::authorize('viewAgents', Invitation::class);

        return view('owner.agents.index', [
            // 期限切れも、再発行か取り消しまで残す（open-questions.md「2.8」）
            'invitations' => Invitation::query()->where('type', InvitationType::Agent)->orderBy('id')->get(['id', 'uuid', 'name', 'email', 'expires_at', 'version']),
            // 再発行できない理由。取り消しは、これによらずできる
            'linkRefusal' => $links->refusal(),
            'agents' => User::query()->where('role', UserRole::Agent)->orderBy('id')->get(['id', 'name', 'email', 'role', 'is_active']),
        ]);
    }
}
