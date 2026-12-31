{{--
    見込みエンジニアの詳細の「本人の補足」に出す、補足を書くリンクの今の様子（ExecPlan 036 U2・U3。access-control-and-roles.md「6.18」）。正式登録の前だけ。
    リンクの元の値は出さない（出したときの画面に1回だけ出す）。出し直しには、この画面が見せたリンクの印を付ける。取り消しは、出せない設定でもできる
--}}
@use('App\Actions\InterviewSupplementLinkRules')
@use('App\Http\Controllers\Agent\InterviewSupplementLinkReissueController')
@if ($supplementLinkProblems !== [])
    <p>次の理由で、補足を書くリンクを出せません。前に渡したリンクも、直すまで使えません。</p>
    <x-message-list :items="$supplementLinkProblems" />
@elseif ($supplementLink === null)
    <p><x-link :href="route('agent.engineers.leads.supplement-link.create', $lead)">補足を書くリンクを出す画面へ進む</x-link></p>
@endif
@if ($supplementLink !== null)
    <x-card>
        <x-stack>
            <p>補足を書くリンクは、もう出してあります。</p>
            <x-description-list>
                <x-description-list.item term="リンクの今">{{ match (true) {
                    $supplementLink->isExpired() => '期限切れで、使えません',
                    $supplementLink->isFull() => InterviewSupplementLinkRules::MAX_SUPPLEMENTS.'通届いたので、もう使えません',
                    $supplementLinkProblems !== [] => '設定を直すまで使えません',
                    default => '使えます',
                } }}</x-description-list.item>
                <x-description-list.item term="リンクの期限">{{ $supplementLink->expires_at->format('Y-m-d H:i') }}</x-description-list.item>
                <x-description-list.item term="このリンクで届いた数">{{ $supplementLink->received_count }}通（{{ InterviewSupplementLinkRules::MAX_SUPPLEMENTS }}通まで）</x-description-list.item>
            </x-description-list>
            <p>出し直すか取り消すと、前のリンクは使えなくなります。出し直すと、期限と通数を数え直します。届いた補足は残ります。</p>
            @if ($supplementLinkProblems === [])
                <form method="POST" action="{{ route('agent.engineers.leads.supplement-link.reissue.store', $lead) }}">
                    @csrf
                    <input type="hidden" name="{{ InterviewSupplementLinkReissueController::STAMP }}" value="{{ $supplementLink->stamp() }}">
                    <x-button variant="secondary">リンクを出し直す</x-button>
                </form>
            @endif
            <form method="POST" action="{{ route('agent.engineers.leads.supplement-link.destroy', $lead) }}">
                @csrf
                @method('DELETE')
                <x-button variant="secondary">リンクを取り消す</x-button>
            </form>
        </x-stack>
    </x-card>
@endif
