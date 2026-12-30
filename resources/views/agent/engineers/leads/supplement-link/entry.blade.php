{{-- 見込みエンジニアの詳細の「本人の補足」に出す、補足を書くリンクの今の様子（ExecPlan 036 U2。access-control-and-roles.md「6.18」）。正式登録の前だけ --}}
@if ($supplementLinkProblems !== [])
    <p>次の理由で、補足を書くリンクを出せません。前に渡したリンクも、直すまで使えません。</p>
    <x-message-list :items="$supplementLinkProblems" />
@elseif ($hasSupplementLink)
    <p>補足を書くリンクは、もう出してあります。</p>
@else
    <p><x-link :href="route('agent.engineers.leads.supplement-link.create', $lead)">補足を書くリンクを出す画面へ進む</x-link></p>
@endif
