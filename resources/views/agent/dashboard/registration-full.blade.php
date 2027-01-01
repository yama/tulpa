{{-- 登録フォームの受付が、全体の上限で止まっていること（ExecPlan 028 U3）。見出しは agent/dashboard が出す --}}
@use('App\Actions\RegisterEngineerLead')
<p>受付が止まっています。直近の24時間の登録が、上限の{{ RegisterEngineerLead::DAILY_LIMIT }}件に達しました。{{ RegisterEngineerLead::DAILY_LIMIT }}件より少なくなると、また受け付けます。</p>
