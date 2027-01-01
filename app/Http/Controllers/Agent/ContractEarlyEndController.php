<?php

namespace App\Http\Controllers\Agent;

use App\Actions\EndContractEarly;
use App\Actions\OpenedRow;
use App\Exceptions\ChangedSinceOpenedException;
use App\Exceptions\ContractRuleViolationException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ContractEarlyEndRequest;
use App\Http\Requests\ContractRequest;
use App\Models\Contract;
use App\View\ContractDisplay;
use App\View\Notice;
use App\View\OldInputScreen;
use App\View\OpenedRowField;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * 契約の途中終了（ExecPlan 011 U5。project-contract-lifecycle.md「4.3」）。終了日だけを前倒しする。
 *
 * ルートのロールの制限（オーナーとエージェント）に加えて、どの操作も Policy（契約の update）を通す（送信は ContractEarlyEndRequest）。
 * 契約は操作（EndContractEarly）だけで作り変え、外側のトランザクションで包まない。操作は渡した契約を変えないので、
 * 通知は操作が返した読み直した契約から作る。規則に反すると、操作の例外の文を誤りの表示に出し、入力を残して戻す
 */
final class ContractEarlyEndController extends Controller
{
    public function edit(Request $request, Contract $contract): View
    {
        Gate::authorize('update', $contract);
        OldInputScreen::keepOnlyFor($request, route('agent.clients.contracts.early-end.edit', $contract));

        return view('agent.contracts.early-end', [
            'contract' => ContractDisplay::loadForScreen($contract),
            'openedKey' => OpenedRowField::toSend($request, OpenedRow::key($contract)),
        ]);
    }

    public function update(ContractEarlyEndRequest $request, Contract $contract, EndContractEarly $end): RedirectResponse
    {
        try {
            $ended = $end->handle($contract, OpenedRowField::sent($request), $request->endDate());
        } catch (ContractRuleViolationException $exception) {
            return redirect()->route('agent.clients.contracts.early-end.edit', $contract)
                ->withInput()
                ->withErrors([ContractRequest::RULE_ERROR => $exception->getMessage()]);
        } catch (ChangedSinceOpenedException $exception) {
            return OpenedRowField::sendBack($request, route('agent.clients.contracts.early-end.edit', $contract), $exception);
        }

        return redirect()->route('agent.clients.contracts.show', $ended)
            ->with(Notice::SESSION_KEY, '終了日を'.ContractDisplay::date($ended->end_date).'に前倒ししました。');
    }
}
