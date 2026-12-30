{{--
    見込みエンジニアの次のアクション期日を入れる・変える・空にする画面（ExecPlan 029 U2。access-control-and-roles.md「6.11」）。
    正式登録済みなら、空にする操作だけを出す。日付だけを出し、過ぎた日数や遅れは出さない。
    画面を開いた時点の期日を隠し欄で送り、間に入ったほかの人の変更を上書きしない
--}}
@use('App\Http\Requests\SaveNextActionDateRequest')
@use('App\View\EngineerLeadDisplay')
<x-layouts::app title="次のアクション期日">
    <x-page heading="次のアクション期日">
        <x-card>
            <x-description-list>
                <x-description-list.item term="氏名">{{ $lead->name }}</x-description-list.item>
                <x-description-list.item term="メールアドレス">{{ $lead->email }}</x-description-list.item>
                <x-description-list.item term="今の期日">{{ EngineerLeadDisplay::date($lead->next_action_on) }}</x-description-list.item>
            </x-description-list>
        </x-card>
        <form method="POST" action="{{ route('agent.engineers.leads.next-action.update', $lead) }}" novalidate>
            @csrf
            @method('PUT')
            <input type="hidden" name="{{ SaveNextActionDateRequest::OPENED_KEY }}" value="{{ $openedKey }}">
            <x-stack>
                @if ($isRegistered)
                    <input type="hidden" name="next_action_on" value="">
                    <p>正式登録済みなので、期日を変えることはできません。空にすることはできます。</p>
                    <x-button>期日を空にする</x-button>
                @else
                    <p>空にして保存すると、期日が消えます。</p>
                    <x-input name="next_action_on" label="次のアクション期日（任意）" type="date" :value="$lead->next_action_on?->format('Y-m-d')" />
                    <x-button>保存する</x-button>
                @endif
            </x-stack>
        </form>
        <p><x-link :href="route('agent.engineers.leads.show', $lead)">見込みエンジニアの詳細へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
