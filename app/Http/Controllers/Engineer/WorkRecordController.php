<?php

namespace App\Http\Controllers\Engineer;

use App\Actions\SubmitWorkReport;
use App\Http\Controllers\Controller;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use App\View\WorkReportDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * エンジニアの稼働記録の画面（ホーム・作業開始・作業終了・「稼働」・手動入力・作業終了を入れる画面・1件の記録の画面・稼働報告）のコントローラーが共通で使う、ログインしているエンジニアと、
 * ホームに出す契約の取り出し、記録を変えられない理由、稼働報告の画面の契約（ExecPlan 013 U4、015、016、022）
 */
abstract class WorkRecordController extends Controller
{
    /**
     * ログインしているエンジニア。Engineer の無いエンジニアのロールのユーザーなら null
     */
    protected static function engineer(Request $request): ?Engineer
    {
        return self::user($request)->engineer;
    }

    /**
     * 記録の月の稼働報告が固まっていて、記録を変えられない理由（変えられるなら null）
     */
    protected static function fixedReason(WorkRecord $record): ?string
    {
        return WorkReportDisplay::fixedReason(SubmitWorkReport::report($record->contract_id, $record->work_date->toImmutable()));
    }

    /**
     * 稼働報告の画面の契約（期間・案件名・クライアント名）。$ability は WorkReportPolicy の、契約で判定する操作。
     * ルートのモデルの結び付けを使わず、要る列だけを取り出してから判定する（結び付けは単価などを含む全列を読む）
     */
    protected static function reportContract(string $id, string $ability): Contract
    {
        $contract = Contract::query()
            ->with(['project:id,client_id,title', 'project.client:id,name'])
            ->findOrFail($id, ['id', 'project_id', 'engineer_id', 'contract_party_type', 'start_date', 'end_date']);
        Gate::authorize($ability, [WorkReport::class, $contract]);

        return $contract;
    }

    /**
     * ホームに出す契約（Contract::shownOnEngineerHome）と、その今日の区間・今月の稼働報告の状態。Engineer の無いユーザーには契約が無い。
     * 画面に出す列だけを読むので、Policy の判定には渡さない（engineer_id と contract_party_type を読んでいない）
     *
     * @return Collection<int, Contract>
     */
    protected static function contractsOnHome(Request $request, CarbonImmutable $today): Collection
    {
        $engineer = self::engineer($request);

        if ($engineer === null) {
            return new Collection;
        }

        return Contract::query()
            ->shownOnEngineerHome($engineer, $today)
            ->withWorkRecordsOn($today)
            ->withWorkReportIn($today)
            ->get();
    }
}
