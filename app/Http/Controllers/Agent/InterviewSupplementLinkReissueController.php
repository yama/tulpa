<?php

namespace App\Http\Controllers\Agent;

use App\Actions\ReissueInterviewSupplementLink;
use App\Exceptions\InterviewSupplementLinkNotIssuableException;
use App\Http\Controllers\Controller;
use App\Models\EngineerLead;
use App\Models\InterviewSupplementLink;
use App\Services\LinkIssuance;
use App\View\InterviewSupplementLinkScreen;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * 担当者が、面談の補足を書くリンクを出し直す（ExecPlan 036 U3。access-control-and-roles.md「6.18」）。新しいリンクは、出したときと同じ画面に、応答としてそのまま出す
 */
final class InterviewSupplementLinkReissueController extends Controller
{
    /** 画面に出した時点のリンクの印の欄（InterviewSupplementLink::stamp） */
    public const STAMP = 'stamp';

    /**
     * 応答の画面の URL を開き直したとき。送信ではないので何も変えず、詳細へ送る
     */
    public function show(EngineerLead $engineerLead): RedirectResponse
    {
        self::authorizeReissue($engineerLead);

        return redirect()->route('agent.engineers.leads.show', $engineerLead);
    }

    public function store(Request $request, EngineerLead $engineerLead, ReissueInterviewSupplementLink $reissue, LinkIssuance $links): Response|RedirectResponse
    {
        self::authorizeReissue($engineerLead);
        $stamp = $request->input(self::STAMP);

        try {
            // 印の無い・文字でない送信は、どのリンクとも合わない値にして、違うリンクと同じに断る
            $issued = $reissue->handle($engineerLead, is_string($stamp) ? $stamp : '');
        } catch (InterviewSupplementLinkNotIssuableException $exception) {
            return redirect()->route('agent.engineers.leads.show', $engineerLead)->withErrors([InterviewSupplementLinkController::ERROR => $exception->getMessage()]);
        }

        return response()->view('agent.engineers.leads.supplement-link.issued', [
            'lead' => $engineerLead,
            'url' => InterviewSupplementLinkScreen::url($links, $issued->token),
            'expiresAt' => $issued->expiresAt,
            'isReissued' => true,
        ], headers: ['Cache-Control' => 'no-store']);
    }

    private static function authorizeReissue(EngineerLead $lead): void
    {
        Gate::authorize('view', $lead);
        Gate::authorize('update', InterviewSupplementLink::class);
    }
}
