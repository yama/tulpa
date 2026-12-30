{{-- 面談の補足を書くリンクを出す前の画面（ExecPlan 036 U2。access-control-and-roles.md「6.18」）。リンクは、送信への応答の画面に1回だけ出す --}}
@use('App\Actions\InterviewSupplementLinkRules')
@use('App\View\OneTimeForm')
<x-layouts::app title="補足を書くリンク">
    <x-page heading="補足を書くリンクを出す">
        <x-card>
            <x-description-list>
                <x-description-list.item term="氏名">{{ $lead->name }}</x-description-list.item>
                <x-description-list.item term="メールアドレス">{{ $lead->email }}</x-description-list.item>
            </x-description-list>
        </x-card>
        <p>面談でうまく話せなかったことなどを、本人がログイン無しで書いて送れるリンクです。普段の連絡手段で、本人に渡してください。Tulpa からは送りません。</p>
        <p>使えるのは、出してから{{ InterviewSupplementLinkRules::VALID_DAYS }}日間、{{ InterviewSupplementLinkRules::MAX_SUPPLEMENTS }}通までです。正式登録が済むと、使えなくなります。</p>
        <p>開いた人に、登録内容・状態・面談の記録は見えません。どの人に渡しても、画面の文は同じです。</p>
        <p>リンクを持つ人は誰でも書けます。届いた文を本人が書いたかは、確かめられません。</p>
        <form method="POST" action="{{ route('agent.engineers.leads.supplement-link.store', $lead) }}">
            @csrf
            <input type="hidden" name="{{ OneTimeForm::FIELD }}" value="{{ $formKey }}">
            <x-button>リンクを出す</x-button>
        </form>
        <p><x-link :href="route('agent.engineers.leads.show', $lead)">出さずに詳細へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
