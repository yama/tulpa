<?php

namespace App\Http\Controllers\Agent;

use App\Actions\InterviewSupplementLinkRules;
use App\Actions\IssueInterviewSupplementLink;
use App\Exceptions\InterviewSupplementLinkNotIssuableException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\InterviewSupplementLinkController as PublicInterviewSupplementLinkController;
use App\Models\EngineerLead;
use App\Models\InterviewSupplementLink;
use App\Services\LinkIssuance;
use App\View\OneTimeForm;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * 担当者が、正式登録の前の人に渡す、面談の補足を書くリンクを出す（ExecPlan 036 U2。access-control-and-roles.md「6.18」）。
 *
 * - リンクは、送信への応答の画面にそのまま出し、セッションに入れない。読み込み直すと同じ送信がもう一度届くので、1回だけ受け付ける
 *   （招待と同じ。IssuesInvitations・OneTimeForm）
 * - 出せないときは、今の様子の出る見込みの詳細へ戻して、理由を伝える
 */
final class InterviewSupplementLinkController extends Controller
{
    /** 詳細に出す誤りの名前（欄に結び付かない） */
    public const ERROR = 'interview_supplement_link';

    public const RESENT = 'この送信は既に受け付けたか、画面が古くなっているので、補足を書くリンクは作っていません。';

    public function create(Request $request, EngineerLead $engineerLead, InterviewSupplementLinkRules $rules): Response|RedirectResponse
    {
        self::authorizeIssue($engineerLead);

        if ($rules->problems() !== [] || IssueInterviewSupplementLink::blockedReason($engineerLead) !== null) {
            // 理由は、移った先の詳細に、今の様子として出る
            return redirect()->route('agent.engineers.leads.show', $engineerLead);
        }

        return response()->view('agent.engineers.leads.supplement-link.create', [
            'lead' => $engineerLead,
            'formKey' => OneTimeForm::open($request->session()),
        ], headers: ['Cache-Control' => 'no-store']);
    }

    public function store(Request $request, EngineerLead $engineerLead, IssueInterviewSupplementLink $issue, LinkIssuance $links): Response|RedirectResponse
    {
        self::authorizeIssue($engineerLead);
        $formKey = $request->input(OneTimeForm::FIELD);

        try {
            // 送り直しかより先に見る。もう出してあるなら、そのことを伝えるほうが分かる
            if (($reason = IssueInterviewSupplementLink::blockedReason($engineerLead)) !== null) {
                throw new InterviewSupplementLinkNotIssuableException($reason);
            }
            if (! OneTimeForm::isOpen($request->session(), $formKey)) {
                throw new InterviewSupplementLinkNotIssuableException(self::RESENT);
            }
            $issued = $issue->handle($engineerLead);
        } catch (InterviewSupplementLinkNotIssuableException $exception) {
            return redirect()->route('agent.engineers.leads.show', $engineerLead)->withErrors([self::ERROR => $exception->getMessage()]);
        }
        OneTimeForm::close($request->session(), $formKey);

        return response()->view('agent.engineers.leads.supplement-link.issued', [
            'lead' => $engineerLead,
            'url' => PublicInterviewSupplementLinkController::url($links, $issued->token),
            'expiresAt' => $issued->expiresAt,
        ], headers: ['Cache-Control' => 'no-store']);
    }

    private static function authorizeIssue(EngineerLead $lead): void
    {
        Gate::authorize('view', $lead);
        Gate::authorize('create', InterviewSupplementLink::class);
    }
}
