<?php

namespace App\Http\Controllers\Agent;

use App\Actions\InviteEngineer;
use App\Exceptions\EngineerLeadNotInvitableException;
use App\Exceptions\InvitationRefusedException;
use App\Exceptions\LinkNotIssuableException;
use App\Http\Controllers\Controller;
use App\Http\Requests\InviteEngineerRequest;
use App\Models\EngineerLead;
use App\Models\Invitation;
use App\Services\LinkIssuance;
use App\View\OldInputScreen;
use App\View\OneTimeForm;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * 見込みエンジニアからの招待（ExecPlan 023 U3。access-control-and-roles.md「6.7」）。氏名とメールアドレスは見込みの値から直して送れる。
 *
 * - どの見込みかは URL で決め、送られた値からは決めない
 * - 登録リンクの出し方と、出せない設定のときの理由と、送信を1回だけ受け付けることは EngineerInvitationController と同じ。招待できない見込みと、送り直しは、
 *   今の状態と招待の入口のある、見込みの詳細へ戻して伝える
 */
final class EngineerLeadInvitationController extends Controller
{
    /** 見込みの詳細に出す誤りの名前（欄に結び付かない） */
    public const ERROR = 'lead_invitation';

    public function create(Request $request, EngineerLead $engineerLead, LinkIssuance $links): Response|RedirectResponse
    {
        Gate::authorize('view', $engineerLead);
        Gate::authorize('create', Invitation::class);
        OldInputScreen::keepOnlyFor($request, route('agent.engineers.leads.invitations.create', $engineerLead));

        try {
            InviteEngineer::assertLeadInvitable($engineerLead);
        } catch (EngineerLeadNotInvitableException) {
            // 理由は、移った先の詳細に今の状態として出る
            return redirect()->route('agent.engineers.leads.show', $engineerLead);
        }

        return response()->view('agent.engineers.leads.invite', [
            'lead' => $engineerLead,
            'linkRefusal' => $links->refusal(),
            'formKey' => OneTimeForm::open($request->session()),
        ], headers: ['Cache-Control' => 'no-store']);
    }

    public function store(InviteEngineerRequest $request, EngineerLead $engineerLead, InviteEngineer $invite): Response|RedirectResponse
    {
        Gate::authorize('view', $engineerLead);
        $formKey = $request->input(OneTimeForm::FIELD);

        try {
            // 送り直しかより先に見る。招待中・正式登録済みなら、そのことを伝えるほうが次にすることが分かる
            InviteEngineer::assertLeadInvitable($engineerLead);
            if (! OneTimeForm::isOpen($request->session(), $formKey)) {
                return self::backToLead($engineerLead, EngineerInvitationController::RESENT);
            }
            $issued = $invite->handle($request->string('name')->value(), $request->string('email')->value(), $engineerLead);
        } catch (EngineerLeadNotInvitableException $exception) {
            return self::backToLead($engineerLead, $exception->getMessage());
        } catch (LinkNotIssuableException) {
            // 理由は、移った先の画面に出る
            return redirect()->route('agent.engineers.leads.invitations.create', $engineerLead);
        } catch (InvitationRefusedException $exception) {
            throw ValidationException::withMessages(['email' => $exception->getMessage()])
                ->redirectTo(route('agent.engineers.leads.invitations.create', $engineerLead));
        }

        OneTimeForm::close($request->session(), $formKey);

        return response()->view('agent.engineers.invitations.issued', ['issued' => $issued], headers: ['Cache-Control' => 'no-store']);
    }

    private static function backToLead(EngineerLead $lead, string $message): RedirectResponse
    {
        return redirect()->route('agent.engineers.leads.show', $lead)->withErrors([self::ERROR => $message]);
    }
}
