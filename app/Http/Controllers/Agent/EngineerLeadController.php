<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Models\EngineerLead;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * 見込みエンジニアの詳細（ExecPlan 011 U7。requirements.md「5.3.3」）。一覧はエンジニアの一覧の画面に並べる。
 * ルートのロールの制限（オーナーとエージェント）に加えて、Policy を通す。招待への入口か、今の状態（招待中・正式登録済み）も出す（ExecPlan 023 U3）。
 * 作成・編集は作らない（M3）
 */
final class EngineerLeadController extends Controller
{
    public function show(EngineerLead $engineerLead): View
    {
        Gate::authorize('view', $engineerLead);

        return view('agent.engineers.leads.show', [
            'lead' => $engineerLead,
            'engineer' => $engineerLead->engineer()->first(['id', 'engineer_lead_id']),
            'invitation' => $engineerLead->invitation()->first(['id', 'engineer_lead_id', 'expires_at']),
        ]);
    }
}
