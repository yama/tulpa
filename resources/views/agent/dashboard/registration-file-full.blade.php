{{-- 登録フォームのファイルの受け取りが、合計の上限で止まっていること（ExecPlan 031 U4）。見出しは agent/dashboard が出す --}}
@include('agent.engineers.leads.registration-file-full')
<p><x-link :href="route('agent.engineers.index')">エンジニアの一覧を開く</x-link></p>
