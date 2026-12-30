<?php

namespace App\Http\Controllers\Agent;

use App\Actions\SaveInterviewSchedule;
use App\Exceptions\EngineerLeadRecordChangedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveInterviewScheduleRequest;
use App\Models\EngineerLead;
use App\View\Notice;
use App\View\OldInputScreen;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * 見込みエンジニアの初回面談の、候補日時と確定日時を記録する（ExecPlan 029 U2。access-control-and-roles.md「6.11」）。
 * 送信の権限（EngineerLeadPolicy::update）は SaveInterviewScheduleRequest が確かめる。ほかの人の変更と重なったら、今の値の出る詳細へ戻して伝える
 */
final class EngineerLeadInterviewController extends Controller
{
    /** 詳細に出す誤りの名前（欄に結び付かない） */
    public const ERROR = 'lead_interview';

    public function edit(Request $request, EngineerLead $engineerLead): View
    {
        Gate::authorize('update', $engineerLead);
        OldInputScreen::keepOnlyFor($request, route('agent.engineers.leads.interview.edit', $engineerLead));

        return view('agent.engineers.leads.interview', [
            'lead' => $engineerLead,
            'openedKey' => SaveInterviewScheduleRequest::openedKeyToSend($request, SaveInterviewSchedule::openedKey($engineerLead)),
        ]);
    }

    public function update(SaveInterviewScheduleRequest $request, EngineerLead $engineerLead, SaveInterviewSchedule $save): RedirectResponse
    {
        $detail = redirect()->route('agent.engineers.leads.show', $engineerLead);

        try {
            $save->handle($engineerLead, $request->openedKey(), $request->candidates(), $request->scheduledAt());
        } catch (EngineerLeadRecordChangedException $exception) {
            return $detail->withErrors([self::ERROR => $exception->getMessage()]);
        }

        return $detail->with(Notice::SESSION_KEY, '面談の日時を保存しました。');
    }
}
