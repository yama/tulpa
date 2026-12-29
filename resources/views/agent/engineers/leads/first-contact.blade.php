{{--
    見込みエンジニアの初回連絡を、記録する・直す・未実施に戻す画面（ExecPlan 028 U3。open-questions.md「2.14」）。1人につき1件。
    画面を開いた時点の記録を隠し欄で送り、間に入ったほかの人の記録を上書きしない
--}}
@use('App\Http\Requests\FirstContactRequest')
@use('App\Http\Requests\SaveFirstContactRequest')
@use('App\View\EngineerLeadDisplay')
@php($heading = $lead->first_contacted_at === null ? '初回連絡の記録' : '初回連絡の修正')
<x-layouts::app :title="$heading">
    <x-page :heading="$heading">
        <x-card>
            <x-description-list>
                <x-description-list.item term="氏名">{{ $lead->name }}</x-description-list.item>
                <x-description-list.item term="メールアドレス">{{ $lead->email }}</x-description-list.item>
                @include('agent.engineers.leads.first-contact-items')
            </x-description-list>
        </x-card>
        <form method="POST" action="{{ route('agent.engineers.leads.first-contact.update', $lead) }}" novalidate>
            @csrf
            @method('PUT')
            <input type="hidden" name="{{ FirstContactRequest::OPENED_KEY }}" value="{{ $openedKey }}">
            <x-stack>
                <x-input name="contacted_at" label="連絡した日時" type="datetime-local" :value="$lead->first_contacted_at?->format(SaveFirstContactRequest::FORMAT)" required />
                <x-select name="method" label="連絡の手段" :options="EngineerLeadDisplay::contactMethodOptions()" :value="$lead->first_contact_method?->value" placeholder="選んでください" required />
                <x-button>保存する</x-button>
            </x-stack>
        </form>
        @if ($lead->first_contacted_at !== null)
            <x-section heading="未実施に戻す">
                <form method="POST" action="{{ route('agent.engineers.leads.first-contact.destroy', $lead) }}">
                    @csrf
                    @method('DELETE')
                    <input type="hidden" name="{{ FirstContactRequest::OPENED_KEY }}" value="{{ $openedKey }}">
                    <x-stack>
                        <p>記録した日時と手段を消します。</p>
                        <x-button variant="secondary">未実施に戻す</x-button>
                    </x-stack>
                </form>
            </x-section>
        @endif
        <p><x-link :href="route('agent.engineers.leads.show', $lead)">見込みエンジニアの詳細へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
