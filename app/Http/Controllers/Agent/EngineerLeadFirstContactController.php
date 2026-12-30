<?php

namespace App\Http\Controllers\Agent;

use App\Actions\SaveFirstContact;
use App\Exceptions\FirstContactChangedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\FirstContactRequest;
use App\Http\Requests\SaveFirstContactRequest;
use App\Models\EngineerLead;
use App\View\Notice;
use App\View\OldInputScreen;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * 見込みエンジニアの初回連絡を、記録する・直す・未実施に戻す（ExecPlan 028 U3。open-questions.md「2.14」）。
 * 送信の権限（EngineerLeadPolicy::update）は FirstContactRequest が確かめる。ほかの人の記録と重なったら、今の値の出る詳細へ戻して伝える
 */
final class EngineerLeadFirstContactController extends Controller
{
    /** 詳細に出す誤りの名前（欄に結び付かない） */
    public const ERROR = 'first_contact';

    public function edit(Request $request, EngineerLead $engineerLead): View
    {
        Gate::authorize('update', $engineerLead);
        OldInputScreen::keepOnlyFor($request, route('agent.engineers.leads.first-contact.edit', $engineerLead));

        return view('agent.engineers.leads.first-contact', [
            'lead' => $engineerLead,
            'openedKey' => FirstContactRequest::openedKeyToSend($request, $engineerLead),
        ]);
    }

    public function update(SaveFirstContactRequest $request, EngineerLead $engineerLead, SaveFirstContact $save): RedirectResponse
    {
        try {
            $save->handle($engineerLead, $request->openedKey(), $request->contactedAt(), $request->contactMethod());
        } catch (FirstContactChangedException $exception) {
            return self::backToLead($engineerLead)->withErrors([self::ERROR => $exception->getMessage()]);
        }

        return self::backToLead($engineerLead)->with(Notice::SESSION_KEY, '初回連絡を記録しました。');
    }

    public function destroy(FirstContactRequest $request, EngineerLead $engineerLead, SaveFirstContact $save): RedirectResponse
    {
        try {
            $save->clear($engineerLead, $request->openedKey());
        } catch (FirstContactChangedException $exception) {
            return self::backToLead($engineerLead)->withErrors([self::ERROR => $exception->getMessage()]);
        }

        return self::backToLead($engineerLead)->with(Notice::SESSION_KEY, '初回連絡を未実施に戻しました。');
    }

    private static function backToLead(EngineerLead $lead): RedirectResponse
    {
        return redirect()->route('agent.engineers.leads.show', $lead);
    }
}
