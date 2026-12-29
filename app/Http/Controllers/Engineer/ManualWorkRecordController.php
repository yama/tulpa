<?php

namespace App\Http\Controllers\Engineer;

use App\Actions\AddWorkRecord;
use App\Actions\WorkRecordRules;
use App\Exceptions\WorkRecordRuleViolationException;
use App\Http\Requests\WorkRecordRequest;
use App\Models\Contract;
use App\View\Notice;
use App\View\OldInputScreen;
use App\View\WorkRecordDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * 稼働記録の手動入力（ExecPlan 015 U1。work-record-and-report-design.md「3.6」）。
 *
 * 契約は本文で送られるので、本人の契約かは操作（AddWorkRecord）がロックの中で確かめる。他人の契約・本人の agent_client の契約・
 * 無い契約は同じ応答にする。区間は操作だけで作り、外側のトランザクションで包まない。今の時刻は受け付けた時点で1回だけ求める
 */
final class ManualWorkRecordController extends WorkRecordController
{
    /**
     * 契約の候補は、本人の、エンジニアが当事者の組み合わせの契約（終わったものも含む）
     */
    public function create(Request $request): View
    {
        OldInputScreen::keepOnlyFor($request, route('engineer.work-records.create'));
        $engineer = self::engineer($request);

        return view('engineer.work-records.create', [
            'contracts' => $engineer === null ? new Collection : Contract::query()
                ->visibleToEngineer($engineer)
                ->withNamesInPeriodOrder()
                ->get(),
        ]);
    }

    public function store(WorkRecordRequest $request, AddWorkRecord $add): RedirectResponse
    {
        $now = CarbonImmutable::now();

        try {
            // Engineer の無いエンジニアのロールのユーザーには、本人の契約が無い
            $engineer = self::engineer($request) ?? throw new WorkRecordRuleViolationException(WorkRecordRules::NOT_OWN);
            $record = $add->handle($engineer, $request->contractId(), $request->workDate(), $request->startTime(), $request->endTime(), $now);
        } catch (WorkRecordRuleViolationException $exception) {
            return redirect()->route('engineer.work-records.create')
                ->withInput()
                ->withErrors([WorkRecordDisplay::RULE_ERROR => WorkRecordDisplay::ruleError($exception, $now)]);
        }

        return redirect()->route('engineer.work-records.index', ['month' => WorkRecordDisplay::monthValue($record->work_date)])
            ->with(Notice::SESSION_KEY, '稼働記録を足しました（'.WorkRecordDisplay::day($record->work_date).' '.WorkRecordDisplay::segment($record).'）');
    }
}
