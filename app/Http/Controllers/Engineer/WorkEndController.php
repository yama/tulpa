<?php

namespace App\Http\Controllers\Engineer;

use App\Actions\EndWork;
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
 * 作業終了の記録と、契約を選ぶ画面（ExecPlan 013 U3・U4。work-record-and-report-design.md「3.1」）。
 *
 * 判定・時刻・誤りの扱いは作業開始（WorkStartController）と同じ。契約の期間は見ない（期間外になった契約の今日の作業中の区間も
 * 閉じられる。open-questions.md「7.15」）。閉じた後の契約はホームに出ないことがあるので、終了の時刻は通知でも伝える
 */
final class WorkEndController extends WorkRecordController
{
    /**
     * 契約を選ぶ画面。今日の作業中の区間を持つ契約だけを出す（期間外になった契約も含む）。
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
            'heading' => '作業終了',
            'contracts' => $contracts->filter(fn (Contract $contract): bool => WorkRecordDisplay::isInProgress($contract))->values(),
            'empty' => '作業中の契約がありません。',
        ]);
    }

    public function store(Request $request, Contract $contract, EndWork $end): RedirectResponse
    {
        $now = CarbonImmutable::now();
        Gate::authorize('view', $contract);
        $engineer = self::engineer($request) ?? throw new LogicException('Policy を通ったのに、ログインしているユーザーの Engineer が無い');

        try {
            $record = $end->handle($engineer, $contract, $now);
        } catch (WorkRecordRuleViolationException $exception) {
            return redirect()->route('engineer.dashboard')
                ->withErrors([WorkRecordDisplay::RULE_ERROR => $exception->getMessage()]);
        }

        return redirect()->route('engineer.dashboard')
            ->with(Notice::SESSION_KEY, '作業終了を記録しました（'.WorkRecordDisplay::time($record->end_time ?? throw new LogicException("作業終了を記録した区間 {$record->id} に終了の時刻が無い")).'）');
    }
}
