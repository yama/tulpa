<?php

namespace App\Http\Controllers\Engineer;

use App\Actions\CorrectWorkRecord;
use App\Exceptions\WorkRecordRuleViolationException;
use App\Http\Requests\CorrectWorkRecordRequest;
use App\Models\Contract;
use App\Models\WorkRecord;
use App\View\Notice;
use App\View\OldInputScreen;
use App\View\WorkRecordDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use LogicException;

/**
 * 1件の稼働記録の画面。今の値と修正履歴を見せ、記録済みの値を理由付きで直す（ExecPlan 015 U3。work-record-and-report-design.md「3.6」「4」、
 * contract-work-record-design.md「3.5」）。
 *
 * 他人の記録・本人の agent_client の契約の記録・無い記録は 404（WorkRecordPolicy）。記録と履歴は操作（CorrectWorkRecord）だけで変え、
 * 外側のトランザクションで包まない。今の時刻は受け付けた時点で1回だけ求める。
 * ルートのモデルの結び付けを使わず、要る列だけを取り出してから判定する（結び付けは全列を読む）
 */
final class WorkRecordDetailController extends WorkRecordController
{
    /**
     * 今の値と修正履歴を1つのトランザクションで読む（間に修正が入っても、同じ時点の値がそろう）
     */
    public function show(string $workRecord): View
    {
        return DB::transaction(function () use ($workRecord): View {
            $record = WorkRecord::query()->withContractNames()->findOrFail($workRecord);
            Gate::authorize('view', $record);

            return view('engineer.work-records.show', [
                'record' => $record,
                'fixedReason' => self::fixedReason($record),
                'revisions' => $record->revisions()->withNamesNewestFirst()->get(),
            ]);
        });
    }

    /**
     * 提出済み・確認済みの月の記録には、欄の代わりに理由を出す（ExecPlan 016 U2）。作業終了の無い区間は直せないので、誤りの文を添えて、作業終了を入れる画面へ送る
     */
    public function edit(Request $request, string $workRecord): View|RedirectResponse
    {
        $record = WorkRecord::query()->withContractNames()->findOrFail($workRecord);
        Gate::authorize('update', $record);
        OldInputScreen::keepOnlyFor($request, route('engineer.work-records.edit', $record));

        $fixedReason = self::fixedReason($record);

        if ($fixedReason !== null) {
            return view('engineer.work-records.not-editable', ['heading' => '記録を直す', 'record' => $record, 'reason' => $fixedReason]);
        }

        if ($record->isInProgress()) {
            return redirect()->route('engineer.work-records.close.edit', $record)
                ->withErrors([WorkRecordDisplay::RULE_ERROR => CorrectWorkRecord::NOT_ENDED]);
        }

        $engineer = self::engineer($request) ?? throw new LogicException('Policy を通ったのに、ログインしているユーザーの Engineer が無い');

        return view('engineer.work-records.edit', [
            'record' => $record,
            'openedKey' => CorrectWorkRecord::openedKey($record),
            'contracts' => Contract::query()->visibleToEngineer($engineer)->withNamesInPeriodOrder()->get(),
        ]);
    }

    public function update(CorrectWorkRecordRequest $request, CorrectWorkRecord $correct): RedirectResponse
    {
        $now = CarbonImmutable::now();
        $record = $request->workRecord();
        $engineer = self::engineer($request) ?? throw new LogicException('Policy を通ったのに、ログインしているユーザーの Engineer が無い');

        try {
            $correct->handle($engineer, $record, $request->openedKey(), $request->newValues(), $request->reason(), $now);
        } catch (WorkRecordRuleViolationException $exception) {
            $error = [WorkRecordDisplay::RULE_ERROR => WorkRecordDisplay::ruleError($exception, $now)];

            // 先に直されていたときは、今の値と修正履歴の出る画面へ送る（入れた値は、古い値を見て決めたものなので戻さない）
            return $exception->getMessage() === CorrectWorkRecord::STALE
                ? redirect()->route('engineer.work-records.show', $record)->withErrors($error)
                : redirect()->route('engineer.work-records.edit', $record)->withInput()->withErrors($error);
        }

        return redirect()->route('engineer.work-records.show', $record)
            ->with(Notice::SESSION_KEY, '稼働記録を直しました');
    }
}
