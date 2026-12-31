<?php

namespace App\Http\Controllers\Agent;

use App\Actions\CancelInterviewSupplementLink;
use App\Actions\InterviewSupplementLinkRules;
use App\Actions\IssueInterviewSupplementLink;
use App\Exceptions\InterviewSupplementLinkNotIssuableException;
use App\Http\Controllers\Controller;
use App\Models\EngineerLead;
use App\Models\InterviewSupplementLink;
use App\Services\LinkIssuance;
use App\View\InterviewSupplementLinkScreen;
use App\View\Notice;
use App\View\OneTimeForm;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * 担当者が、正式登録の前の人に渡す、面談の補足を書くリンクを出す・取り消す（ExecPlan 036 U2・U3。access-control-and-roles.md「6.18」）。
 *
 * - リンクは、送信への応答の画面にそのまま出し、セッションに入れない。読み込み直すと同じ送信がもう一度届くので、1回だけ受け付ける
 *   （招待と同じ。IssuesInvitations・OneTimeForm）
 * - 出し直しは InterviewSupplementLinkReissueController
 * - 出せないときは、今の様子の出る見込みの詳細へ戻して、理由を伝える
 */
final class InterviewSupplementLinkController extends Controller
{
    /** 詳細に出す誤りの名前（欄に結び付かない） */
    public const ERROR = 'interview_supplement_link';

    public const RESENT = 'この送信は既に受け付けたか、画面が古くなっているので、補足を書くリンクは作っていません。';

    public const ALREADY_CANCELLED = '補足を書くリンクは、既に取り消されています。';

    public function create(Request $request, EngineerLead $engineerLead, InterviewSupplementLinkRules $rules): Response|RedirectResponse
    {
        Gate::authorize('view', $engineerLead);
        Gate::authorize('create', InterviewSupplementLink::class);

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
        Gate::authorize('view', $engineerLead);
        Gate::authorize('create', InterviewSupplementLink::class);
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
            'url' => InterviewSupplementLinkScreen::url($links, $issued->token),
            'expiresAt' => $issued->expiresAt,
            'isReissued' => false,
        ], headers: ['Cache-Control' => 'no-store']);
    }

    /**
     * 取り消す。確認の画面は挟まない
     */
    public function destroy(EngineerLead $engineerLead, CancelInterviewSupplementLink $cancel): RedirectResponse
    {
        Gate::authorize('view', $engineerLead);
        Gate::authorize('delete', InterviewSupplementLink::class);
        $detail = redirect()->route('agent.engineers.leads.show', $engineerLead);

        return $cancel->handle($engineerLead)
            ? $detail->with(Notice::SESSION_KEY, '補足を書くリンクを取り消しました。渡したリンクは、もう使えません。')
            : $detail->withErrors([self::ERROR => self::ALREADY_CANCELLED]);
    }
}
