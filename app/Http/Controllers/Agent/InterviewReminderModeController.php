<?php

namespace App\Http\Controllers\Agent;

use App\Actions\SaveInterviewReminderMode;
use App\Enums\InterviewReminderMode;
use App\Exceptions\InterviewReminderModeNotSavedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveInterviewReminderModeRequest;
use App\Models\EngineerLead;
use App\Services\InterviewReminderMails;
use App\Services\InterviewReminderRules;
use App\View\Notice;
use App\View\OldInputScreen;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * 面談のリマインダーの送り方を変える（ExecPlan 038 U3。access-control-and-roles.md「6.20」）。選ぶ前に、それぞれの宛先と、送る文の見本を見せる。
 * 送信の権限（EngineerLeadPolicy::update）は SaveInterviewReminderModeRequest が確かめる。メールは送らない
 */
final class InterviewReminderModeController extends Controller
{
    public function edit(Request $request, EngineerLead $engineerLead, InterviewReminderRules $rules, InterviewReminderMails $mails): View|RedirectResponse
    {
        Gate::authorize('update', $engineerLead);
        OldInputScreen::keepOnlyFor($request, route('agent.engineers.leads.interview-reminder.mode.edit', $engineerLead));

        if ($engineerLead->engineer()->exists()) {
            // できる操作が無い。理由は、移った先の詳細に出る
            return redirect()->route('agent.engineers.leads.show', $engineerLead);
        }

        return view('agent.engineers.leads.interview-reminder-mode', [
            'lead' => $engineerLead,
            'choices' => array_map(function (InterviewReminderMode $mode) use ($engineerLead, $rules, $mails): array {
                $recipient = $rules->recipient($engineerLead, $mode);

                // 設定が足りなければ、見本に空の所ができるので、直し方だけを出す
                return ['recipient' => $recipient, 'sample' => $recipient->refusal === null ? $mails->sample($engineerLead, $recipient) : null];
            }, InterviewReminderMode::cases()),
            'openedKey' => SaveInterviewReminderModeRequest::openedKeyToSend($request, SaveInterviewReminderMode::openedKey($engineerLead)),
        ]);
    }

    public function update(SaveInterviewReminderModeRequest $request, EngineerLead $engineerLead, SaveInterviewReminderMode $save): RedirectResponse
    {
        $detail = redirect()->route('agent.engineers.leads.show', $engineerLead);
        $mode = $request->mode();

        try {
            $save->handle($engineerLead, $request->openedKey(), $mode);
        } catch (InterviewReminderModeNotSavedException $exception) {
            return $detail->withErrors([EngineerLeadInterviewReminderController::ERROR => $exception->getMessage()]);
        }

        return $detail->with(Notice::SESSION_KEY, "リマインダーの送り方を「{$mode->label()}」にしました。");
    }
}
