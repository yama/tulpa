<?php

namespace App\Http\Controllers\Agent;

use App\Actions\ChangeContractTerms;
use App\Actions\OpenedRow;
use App\Exceptions\ChangedSinceOpenedException;
use App\Exceptions\ContractRuleViolationException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ContractRequest;
use App\Http\Requests\ContractTermsRequest;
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
 * 契約の条件の変更（ExecPlan 011 U5。project-contract-lifecycle.md「4.3」「6.4」）。
 *
 * ルートのロールの制限（オーナーとエージェント）に加えて、どの操作も Policy（契約の update）を通す（送信は ContractTermsRequest）。
 * 契約は操作（ChangeContractTerms）だけで作り変え、外側のトランザクションで包まない。操作は渡した契約を変えないので、
 * 移り先と通知は操作が返した新しい条件の契約から作る。規則に反すると、操作の例外の文を誤りの表示に出し、入力を残して戻す
 */
final class ContractTermsController extends Controller
{
    public function edit(Request $request, Contract $contract): View
    {
        Gate::authorize('update', $contract);
        OldInputScreen::keepOnlyFor($request, route('agent.clients.contracts.terms.edit', $contract));

        return view('agent.contracts.terms', [
            'contract' => ContractDisplay::loadForScreen($contract),
            'openedKey' => OpenedRowField::toSend($request, OpenedRow::key($contract)),
        ]);
    }

    public function update(ContractTermsRequest $request, Contract $contract, ChangeContractTerms $change): RedirectResponse
    {
        try {
            $next = $change->handle($contract, OpenedRowField::sent($request), $request->startDate(), $request->endDate(), $request->terms());
        } catch (ContractRuleViolationException $exception) {
            return redirect()->route('agent.clients.contracts.terms.edit', $contract)
                ->withInput()
                ->withErrors([ContractRequest::RULE_ERROR => $exception->getMessage()]);
        } catch (ChangedSinceOpenedException $exception) {
            return OpenedRowField::sendBack($request, route('agent.clients.contracts.terms.edit', $contract), $exception);
        }

        return redirect()->route('agent.clients.contracts.show', $next)
            ->with(Notice::SESSION_KEY, '条件を変更しました。'.ContractDisplay::date($next->start_date).'からの新しい条件の契約です。');
    }
}
