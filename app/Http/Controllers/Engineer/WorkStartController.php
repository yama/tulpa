<?php

namespace App\Http\Controllers\Engineer;

use App\Actions\StartWork;
use App\Exceptions\WorkRecordRuleViolationException;
use App\Http\Controllers\Controller;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\User;
use App\View\Notice;
use App\View\WorkRecordDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * 作業開始の記録（ExecPlan 013 U3。work-record-and-report-design.md「3.1」）。
 *
 * 記録してよい契約かは、ルートの結び付けで読んだ契約の ContractPolicy::view で先に判定する（本人の、エンジニアが当事者の組み合わせの
 * 契約でなければ 404。access-control-and-roles.md「6.4」）。区間は操作（StartWork）だけで作り、外側のトランザクションで包まない。
 * 今の時刻は受け付けた時点で1回だけ求める。規則に反すると、操作の例外の文を誤りの表示に出し、通知は出さない
 */
final class WorkStartController extends Controller
{
    public function store(Request $request, Contract $contract, StartWork $start): RedirectResponse
    {
        $now = CarbonImmutable::now();
        Gate::authorize('view', $contract);

        try {
            $record = $start->handle(self::engineer($request), $contract, $now);
        } catch (WorkRecordRuleViolationException $exception) {
            return redirect()->route('engineer.dashboard')
                ->withErrors([WorkRecordDisplay::RULE_ERROR => $exception->getMessage()]);
        }

        return redirect()->route('engineer.dashboard')
            ->with(Notice::SESSION_KEY, '作業開始を記録しました（'.WorkRecordDisplay::time($record->start_time).'）');
    }

    /**
     * ログインしているエンジニア。Policy を通った後に呼ぶ（Engineer の無いユーザーは、Policy が先に 404 にする）
     */
    private static function engineer(Request $request): Engineer
    {
        $user = $request->user();

        return ($user instanceof User ? $user->engineer : null) ?? throw new LogicException('Policy を通ったのに、ログインしているユーザーの Engineer が無い');
    }
}
