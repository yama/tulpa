<?php

namespace App\Http\Controllers\Engineer;

use App\Actions\CloseWorkRecord;
use App\Exceptions\WorkRecordRuleViolationException;
use App\Http\Requests\CloseWorkRecordRequest;
use App\Models\WorkRecord;
use App\View\Notice;
use App\View\OldInputScreen;
use App\View\WorkRecordDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use LogicException;

/**
 * 作業終了の無い区間に、作業終了だけを入れて閉じる画面（ExecPlan 015 U2。work-record-and-report-design.md「3.6」）。
 *
 * 他人の記録・本人の agent_client の契約の記録・無い記録は 404（WorkRecordPolicy::update）。区間は操作（CloseWorkRecord）だけで変え、
 * 外側のトランザクションで包まない。今の時刻は受け付けた時点で1回だけ求める
 */
final class WorkRecordCloseController extends WorkRecordController
{
    /**
     * ルートのモデルの結び付けを使わず、要る列だけを取り出してから判定する（結び付けは全列を読む）。
     * 作業終了が既にある区間には入れるものが無いので、誤りの文を添えてその月の画面へ送る（記録済みの時刻はそこに出る）。
     * 提出済み・確認済みの月の区間には、欄の代わりに理由を出す（ExecPlan 016 U2）
     */
    public function edit(Request $request, string $workRecord): View|RedirectResponse
    {
        $record = WorkRecord::query()->withContractNames()->findOrFail($workRecord);
        Gate::authorize('update', $record);
        OldInputScreen::keepOnlyFor($request, route('engineer.work-records.close.edit', $record));

        if (! $record->isInProgress()) {
            return redirect()->route('engineer.work-records.index', ['month' => WorkRecordDisplay::monthValue($record->work_date)])
                ->withErrors([WorkRecordDisplay::RULE_ERROR => CloseWorkRecord::ALREADY_ENDED]);
        }

        $fixedReason = self::fixedReason($record);

        return $fixedReason === null
            ? view('engineer.work-records.close', ['record' => $record])
            : view('engineer.work-records.not-editable', ['heading' => '作業終了を入れる', 'record' => $record, 'reason' => $fixedReason]);
    }

    public function update(CloseWorkRecordRequest $request, CloseWorkRecord $close): RedirectResponse
    {
        $now = CarbonImmutable::now();
        $record = $request->workRecord();
        $engineer = self::engineer($request) ?? throw new LogicException('Policy を通ったのに、ログインしているユーザーの Engineer が無い');

        try {
            $closed = $close->handle($engineer, $record, $request->endTime(), $now);
        } catch (WorkRecordRuleViolationException $exception) {
            // 作業終了が既にあったときは、移った先の edit が月の画面へ送る
            return redirect()->route('engineer.work-records.close.edit', $record)
                ->withInput()
                ->withErrors([WorkRecordDisplay::RULE_ERROR => WorkRecordDisplay::ruleError($exception, $now)]);
        }

        return redirect()->route('engineer.work-records.index', ['month' => WorkRecordDisplay::monthValue($closed->work_date)])
            ->with(Notice::SESSION_KEY, '作業終了を記録しました（'.WorkRecordDisplay::day($closed->work_date).' '.WorkRecordDisplay::segment($closed).'）');
    }
}
