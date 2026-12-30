<?php

namespace App\Http\Controllers\Agent;

use App\Actions\SaveNextActionDate;
use App\Exceptions\EngineerLeadRecordChangedException;
use App\Exceptions\NextActionNotSettableException;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveNextActionDateRequest;
use App\Models\EngineerLead;
use App\View\Notice;
use App\View\OldInputScreen;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * 見込みエンジニアの次のアクション期日を入れる・変える・空にする（ExecPlan 029 U2。access-control-and-roles.md「6.11」）。
 * 正式登録済みなら、空にする操作だけを出す。送信の権限（EngineerLeadPolicy::update）は SaveNextActionDateRequest が確かめる。
 * ほかの人の変更と重なったとき・入れられないときは、今の値の出る詳細へ戻して伝える
 */
final class EngineerLeadNextActionController extends Controller
{
    /** 詳細に出す誤りの名前（欄に結び付かない） */
    public const ERROR = 'lead_next_action';

    public function edit(Request $request, EngineerLead $engineerLead): View|RedirectResponse
    {
        Gate::authorize('update', $engineerLead);
        OldInputScreen::keepOnlyFor($request, route('agent.engineers.leads.next-action.edit', $engineerLead));

        $isRegistered = $engineerLead->engineer()->exists();
        if ($isRegistered && $engineerLead->next_action_on === null) {
            // できる操作が無い。理由は、移った先の詳細に出る
            return redirect()->route('agent.engineers.leads.show', $engineerLead);
        }

        return view('agent.engineers.leads.next-action', [
            'lead' => $engineerLead,
            'isRegistered' => $isRegistered,
            'openedKey' => SaveNextActionDateRequest::openedKeyToSend($request, SaveNextActionDate::openedKey($engineerLead)),
        ]);
    }

    public function update(SaveNextActionDateRequest $request, EngineerLead $engineerLead, SaveNextActionDate $save): RedirectResponse
    {
        $detail = redirect()->route('agent.engineers.leads.show', $engineerLead);
        $date = $request->nextActionDate();

        try {
            $save->handle($engineerLead, $request->openedKey(), $date);
        } catch (EngineerLeadRecordChangedException|NextActionNotSettableException $exception) {
            return $detail->withErrors([self::ERROR => $exception->getMessage()]);
        }

        return $detail->with(Notice::SESSION_KEY, $date === null ? '次のアクション期日を空にしました。' : '次のアクション期日を保存しました。');
    }
}
