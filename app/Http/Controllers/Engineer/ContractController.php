<?php

namespace App\Http\Controllers\Engineer;

use App\Http\Controllers\Controller;
use App\Models\Contract;
use App\Models\User;
use App\View\WorkReportDisplay;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * エンジニア本人の契約の一覧と詳細（ExecPlan 011 U8。requirements.md「5.2.3」、access-control-and-roles.md「3.3」「4」の補足）。
 *
 * 見せるのは、本人の agent_engineer と client_engineer_direct の契約だけ。agent_client の契約は本人の契約でも見せない。
 * 一覧は DB の問い合わせで絞り（Contract::visibleToEngineer）、詳細はその契約の ContractPolicy::view で判定する
 * （ほかのエンジニアの契約と agent_client の契約は 404。access-control-and-roles.md「6.4」）。ルートのロールの制限はエンジニアだけ。
 * 案件の項目は、案件名・クライアント名・概要・必要スキル・勤務地・稼働率だけを取り出す。単価レンジ・案件の状態・クライアントの住所と
 * 社内用メモは取り出さない（取り出していない列を読むと、本番以外では例外になる）。作成・変更の操作は作らない（オーナーとエージェントだけ）
 */
final class ContractController extends Controller
{
    /** 詳細に出す契約の列（ContractPolicy::view が使う engineer_id・contract_party_type を含む） */
    private const SHOW_COLUMNS = [
        'id', 'project_id', 'engineer_id', 'contract_party_type', 'start_date', 'end_date',
        'rate', 'settlement_min', 'settlement_max', 'payment_terms_days',
    ];

    public function index(Request $request): View
    {
        // Engineer の無いエンジニアのロールのユーザーには、契約が無い（空状態を出す）
        $engineer = self::user($request)->engineer;

        $contracts = $engineer === null ? collect() : Contract::query()
            ->select(['id', 'project_id', 'engineer_id', 'contract_party_type', 'start_date', 'end_date'])
            ->visibleToEngineer($engineer)
            ->with([
                'project' => fn ($query) => $query->select(['id', 'client_id', 'title']),
                'project.client' => fn ($query) => $query->select(['id', 'name']),
            ])
            ->orderBy('start_date')
            ->orderBy('id')
            ->get();

        return view('engineer.contracts.index', ['contracts' => $contracts]);
    }

    /**
     * ルートのモデルの結び付けを使わず、出す列だけを取り出してから判定する（結び付けは契約の全列を読む）
     */
    public function show(string $contract): View
    {
        // 契約の判定・記録・報告を同じ時点で読む（WorkReportController::show と同じ理由）
        $model = DB::transaction(function () use ($contract): Contract {
            $model = Contract::query()->findOrFail($contract, self::SHOW_COLUMNS);
            Gate::authorize('view', $model);

            return $model->load([
                'project' => fn ($query) => $query->select(['id', 'client_id', 'title', 'description', 'skills', 'location', 'utilization_rate']),
                'project.client' => fn ($query) => $query->select(['id', 'name']),
                // 月ごとの稼働報告の状態と合計に使う（ExecPlan 016 U1）
                'workRecords' => fn ($query) => $query->select(['id', 'contract_id', 'work_date', 'start_time', 'end_time']),
                'workReports' => fn ($query) => $query->select(['id', 'contract_id', 'target_month', 'status', 'total_minutes']),
            ]);
        });

        return view('engineer.contracts.show', [
            'contract' => $model,
            'reportMonths' => WorkReportDisplay::months($model),
            // 続きの契約は同じ組み合わせ（エンジニアが当事者の組み合わせ）・同じエンジニアなので、本人に見せてよい
            'following' => $model->followingContract(),
        ]);
    }

    private static function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new AuthenticationException;
    }
}
