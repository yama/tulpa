<?php

namespace App\Http\Controllers\Engineer;

use App\Actions\StartWork;
use App\Exceptions\WorkRecordRuleViolationException;
use App\Models\Contract;
use App\View\Notice;
use App\View\WorkRecordDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use LogicException;

/**
 * 作業開始の記録と、契約を選ぶ画面（ExecPlan 013 U3・U4。work-record-and-report-design.md「3.1」）。
 *
 * 記録してよい契約かは、ルートの結び付けで読んだ契約の ContractPolicy::view で先に判定する（本人の、エンジニアが当事者の組み合わせの
 * 契約でなければ 404。access-control-and-roles.md「6.4」）。区間は操作（StartWork）だけで作り、外側のトランザクションで包まない。
 * 今の時刻は受け付けた時点で1回だけ求める。規則に反すると、操作の例外の文を誤りの表示に出し、通知は出さない
 */
final class WorkStartController extends WorkRecordController
{
    /**
     * 契約を選ぶ画面。稼働中の契約だけを出す（期間外で作業中の区間だけを持つ契約は出さない）。
     * ホームに出す契約が1件以下なら選ぶものが無いので、ホームへ送る（work-record-and-report-design.md「3.2」）
     */
    public function create(Request $request): View|RedirectResponse
    {
        $today = CarbonImmutable::today();
        $contracts = self::contractsOnHome($request, $today);

        if ($contracts->count() <= 1) {
            return redirect()->route('engineer.dashboard');
        }

        return view('engineer.work-records.choose', [
            'heading' => '作業開始',
            'contracts' => $contracts->filter(fn (Contract $contract): bool => $contract->coversDay($today))->values(),
            'empty' => '稼働中の契約がありません。',
        ]);
    }

    public function store(Request $request, Contract $contract, StartWork $start): RedirectResponse
    {
        $now = CarbonImmutable::now();
        Gate::authorize('view', $contract);
        $engineer = self::engineer($request) ?? throw new LogicException('Policy を通ったのに、ログインしているユーザーの Engineer が無い');

        try {
            $record = $start->handle($engineer, $contract, $now);
        } catch (WorkRecordRuleViolationException $exception) {
            return redirect()->route('engineer.dashboard')
                ->withErrors([WorkRecordDisplay::RULE_ERROR => WorkRecordDisplay::ruleError($exception, $now, WorkRecordDisplay::CHECK_RECORD)]);
        }

        return redirect()->route('engineer.dashboard')
            ->with(Notice::SESSION_KEY, '作業開始を記録しました（'.WorkRecordDisplay::time($record->start_time).'）');
    }
}
