<?php

namespace App\Http\Controllers\Engineer;

use App\Actions\EndWork;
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
 * 作業終了の記録（ExecPlan 013 U3。work-record-and-report-design.md「3.1」）。
 *
 * 判定・時刻・誤りの扱いは作業開始（WorkStartController）と同じ。契約の期間は見ない（期間外になった契約の今日の作業中の区間も
 * 閉じられる。open-questions.md「7.15」）。閉じた後の契約はホームに出ないことがあるので、終了の時刻は通知でも伝える
 */
final class WorkEndController extends Controller
{
    public function store(Request $request, Contract $contract, EndWork $end): RedirectResponse
    {
        $now = CarbonImmutable::now();
        Gate::authorize('view', $contract);

        try {
            $record = $end->handle(self::engineer($request), $contract, $now);
        } catch (WorkRecordRuleViolationException $exception) {
            return redirect()->route('engineer.dashboard')
                ->withErrors([WorkRecordDisplay::RULE_ERROR => $exception->getMessage()]);
        }

        return redirect()->route('engineer.dashboard')
            ->with(Notice::SESSION_KEY, '作業終了を記録しました（'.WorkRecordDisplay::time($record->end_time ?? throw new LogicException("作業終了を記録した区間 {$record->id} に終了の時刻が無い")).'）');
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
