{{--
    見込みエンジニアの状態を変える画面（ExecPlan 029 U1。access-control-and-roles.md「6.11」）。
    画面を開いた時点の状態を隠し欄で送り、間に入ったほかの人の変更を上書きしない
--}}
@use('App\Http\Requests\SaveEngineerLeadStatusRequest')
@use('App\View\EngineerLeadDisplay')
<x-layouts::app title="状態の変更">
    <x-page heading="状態の変更">
        <x-card>
            <x-description-list>
                <x-description-list.item term="氏名">{{ $lead->name }}</x-description-list.item>
                <x-description-list.item term="メールアドレス">{{ $lead->email }}</x-description-list.item>
                <x-description-list.item term="今の状態">{{ EngineerLeadDisplay::stateLabel($lead) }}</x-description-list.item>
            </x-description-list>
        </x-card>
        <p>状態は、後からいつでも変えられます。見送りか保留にした人は、ダッシュボードの「初回連絡が未実施の登録者」に出なくなりますが、一覧と詳細には残ります。</p>
        <form method="POST" action="{{ route('agent.engineers.leads.state.update', $lead) }}" novalidate>
            @csrf
            @method('PUT')
            <input type="hidden" name="{{ SaveEngineerLeadStatusRequest::OPENED_KEY }}" value="{{ $openedKey }}">
            <x-stack>
                <x-select :name="EngineerLeadDisplay::STATE_FIELD" label="状態" :options="EngineerLeadDisplay::stateOptions()" :value="EngineerLeadDisplay::stateValue($lead)" required />
                <x-button>保存する</x-button>
            </x-stack>
        </form>
        <p><x-link :href="route('agent.engineers.leads.show', $lead)">見込みエンジニアの詳細へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
