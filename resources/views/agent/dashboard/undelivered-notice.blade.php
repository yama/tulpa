{{-- いちばん新しい新規登録の通知（notice）を送れなかったこと（ExecPlan 033 U3）。見出しは agent/dashboard が出す --}}
@use('App\View\EngineerLeadDisplay')
<p>{{ EngineerLeadDisplay::dateTime($notice->recorded_at) }} の登録の通知を、共有アドレスへ送れませんでした。結果: {{ EngineerLeadDisplay::mailResult($notice) }}</p>
<p>メールの設定と、送信サーバーを見てください。次の登録の通知を送れると、この表示は消えます。</p>
<p><x-link :href="route('agent.engineers.index')">通知の宛先をエンジニアの一覧で見る</x-link></p>
