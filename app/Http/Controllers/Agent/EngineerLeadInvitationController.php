<?php

namespace App\Http\Controllers\Agent;

use App\Actions\InviteEngineer;
use App\Actions\SendInvitationMail;
use App\Enums\InvitationType;
use App\Exceptions\EngineerLeadNotInvitableException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\IssuesInvitations;
use App\Http\Requests\InviteEngineerRequest;
use App\Models\EngineerLead;
use App\Models\Invitation;
use App\Services\LinkIssuance;
use App\Services\MailSettings;
use App\View\OldInputScreen;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * 見込みエンジニアからの招待（ExecPlan 023 U3。access-control-and-roles.md「6.7」）。氏名とメールアドレスは見込みの値から直して送れる。
 *
 * - どの見込みかは URL で決め、送られた値からは決めない
 * - 登録リンクの出し方と、出せない設定のときの理由と、送信を1回だけ受け付けることは IssuesInvitations。招待できない見込みと、送り直しは、
 *   今の状態と招待の入口のある、見込みの詳細へ戻して伝える
 */
final class EngineerLeadInvitationController extends Controller
{
    use IssuesInvitations;

    /** 見込みの詳細に出す誤りの名前（欄に結び付かない） */
    public const ERROR = 'lead_invitation';

    public function create(Request $request, EngineerLead $engineerLead, LinkIssuance $links, MailSettings $mail): Response|RedirectResponse
    {
        Gate::authorize('view', $engineerLead);
        Gate::authorize('create', [Invitation::class, InvitationType::Engineer]);
        OldInputScreen::keepOnlyFor($request, route('agent.engineers.leads.invitations.create', $engineerLead));

        try {
            InviteEngineer::assertLeadInvitable($engineerLead);
        } catch (EngineerLeadNotInvitableException) {
            // 理由は、移った先の詳細に今の状態として出る
            return redirect()->route('agent.engineers.leads.show', $engineerLead);
        }

        return self::invitationForm($request, $links, $mail, 'agent.engineers.leads.invite', ['lead' => $engineerLead]);
    }

    public function store(InviteEngineerRequest $request, EngineerLead $engineerLead, InviteEngineer $invite, SendInvitationMail $mail): Response|RedirectResponse
    {
        Gate::authorize('view', $engineerLead);

        try {
            // 送り直しかより先に見る。招待中・正式登録済みなら、そのことを伝えるほうが次にすることが分かる
            InviteEngineer::assertLeadInvitable($engineerLead);

            return self::issueInvitation(
                $request,
                $mail,
                route('agent.engineers.leads.invitations.create', $engineerLead),
                fn () => self::backToLead($engineerLead, EngineerInvitationController::RESENT),
                fn (string $name, string $email) => $invite->handle($name, $email, $engineerLead),
            );
        } catch (EngineerLeadNotInvitableException $exception) {
            return self::backToLead($engineerLead, $exception->getMessage());
        }
    }

    private static function backToLead(EngineerLead $lead, string $message): RedirectResponse
    {
        return redirect()->route('agent.engineers.leads.show', $lead)->withErrors([self::ERROR => $message]);
    }
}
