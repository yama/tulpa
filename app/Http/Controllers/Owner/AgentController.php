<?php

namespace App\Http\Controllers\Owner;

use App\Enums\InvitationType;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\ClientContact;
use App\Models\Invitation;
use App\Models\User;
use App\Services\LinkIssuance;
use App\Services\MailSettings;
use App\View\AgentDisplay;
use App\View\ClientContactDisplay;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * エージェントの一覧（ExecPlan 030 U2、032 U1。access-control-and-roles.md「6.12」「6.14」）。招待中の人と、登録済みのエージェントを並べる。オーナーだけが開ける。
 * 無効の人には、担当のままの見込みエンジニアを添え、招待中のクライアント担当者を会社をまたいで並べる（ExecPlan 032 U2）。
 * 登録済みの人は、無効にする・有効に戻すことだけができ（AgentDeactivationController）、編集と削除は作らない
 */
final class AgentController extends Controller
{
    public function index(LinkIssuance $links, MailSettings $mail): View
    {
        Gate::authorize('viewAgents', Invitation::class);

        $agents = User::query()->where('role', UserRole::Agent)->orderBy('id')->get([...AgentDisplay::NAME_COLUMNS, 'email']);
        $agents->filter(fn (User $agent): bool => $agent->isDeactivated())
            ->load(['assignedLeads' => fn ($query) => $query->needingContactPerson()->select(['id', 'name', 'assigned_agent_id'])->orderBy('id')]);

        return view('owner.agents.index', [
            // 期限切れも、再発行か取り消しまで残す（open-questions.md「2.8」）
            'invitations' => Invitation::query()->where('type', InvitationType::Agent)->orderBy('id')->get(['id', 'uuid', 'name', 'email', 'expires_at', 'version']),
            // 再発行できない理由。取り消しは、これによらずできる
            'linkRefusal' => $links->refusal(),
            // 再発行してもメールが送られない理由
            'mailRefusals' => $mail->refusals(),
            'agents' => $agents,
            'invitedContacts' => self::invitedContacts(),
        ]);
    }

    /**
     * 招待中のクライアント担当者（期限切れを含む）。招待の操作はクライアントの詳細にあるので、登録リンクや版は読まない
     *
     * @return Collection<int, ClientContact>
     */
    private static function invitedContacts(): Collection
    {
        return ClientContact::query()->whereHas('invitation')
            ->with([
                'invitation' => fn ($query) => $query->select(['id', 'client_contact_id', 'expires_at']),
                'client' => fn ($query) => $query->select(['id', 'name']),
            ])
            ->orderBy('id')->get(['id', 'client_id', 'user_id', 'name', 'is_active'])
            ->filter(ClientContactDisplay::isInvited(...))->values();
    }
}
