<?php

namespace App\Http\Controllers\Agent;

use App\Actions\SaveEngineerLeadStatus;
use App\Exceptions\EngineerLeadStatusChangedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveEngineerLeadStatusRequest;
use App\Models\EngineerLead;
use App\View\Notice;
use App\View\OldInputScreen;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * 見込みエンジニアの状態を変える（ExecPlan 029 U1。access-control-and-roles.md「6.11」）。
 * 送信の権限（EngineerLeadPolicy::update）は SaveEngineerLeadStatusRequest が確かめる。ほかの人の変更と重なったら、今の値の出る詳細へ戻して伝える
 */
final class EngineerLeadStatusController extends Controller
{
    /** 詳細に出す誤りの名前（欄に結び付かない） */
    public const ERROR = 'lead_status';

    public function edit(Request $request, EngineerLead $engineerLead): View
    {
        Gate::authorize('update', $engineerLead);
        OldInputScreen::keepOnlyFor($request, route('agent.engineers.leads.state.edit', $engineerLead));

        return view('agent.engineers.leads.state', [
            'lead' => $engineerLead,
            'openedKey' => SaveEngineerLeadStatusRequest::openedKeyToSend($request, SaveEngineerLeadStatus::key($engineerLead->status)),
        ]);
    }

    public function update(SaveEngineerLeadStatusRequest $request, EngineerLead $engineerLead, SaveEngineerLeadStatus $save): RedirectResponse
    {
        $detail = redirect()->route('agent.engineers.leads.show', $engineerLead);

        try {
            $save->handle($engineerLead, $request->openedKey(), $request->status());
        } catch (EngineerLeadStatusChangedException $exception) {
            return $detail->withErrors([self::ERROR => $exception->getMessage()]);
        }

        return $detail->with(Notice::SESSION_KEY, '状態を保存しました。');
    }
}
