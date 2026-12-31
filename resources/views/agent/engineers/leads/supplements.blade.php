{{--
    見込みエンジニアの詳細の、本人の補足（ExecPlan 034 U3。access-control-and-roles.md「6.16」）。面談メモ（内部メモ）とは見出しを分け、読むだけ。
    正式登録した本人が書けないときは「まだありません」と出さず、その理由を出す（書けるのに書いていない人と見分けるため）。
    正式登録の前にも出し、リンクから届いた文には、1件ごとに印を付ける（ExecPlan 036 U1。同「6.18」）。ログインして書けることは「正式登録」に出す。
    正式登録の前は、補足を書くリンクを出す入口と、出したリンクの今と、リンクから届いた文の本文を消す入口も置く（同 U2〜U4）
--}}
@use('App\View\EngineerLeadDisplay')
<x-section :heading="EngineerLeadDisplay::SUPPLEMENTS">
    @if ($engineer !== null && ! $isShownToEngineer)
        <p>{{ EngineerLeadDisplay::SUPPLEMENTS_NOT_WRITABLE }}</p>
    @elseif ($supplements->isEmpty())
        <x-empty-state>本人の補足はまだありません。</x-empty-state>
    @endif
    @if ($engineer === null)
        @include('agent.engineers.leads.supplement-link.entry')
    @endif
    @foreach ($supplements as $supplement)
        <x-interview-supplement :$supplement>
            @if ($engineer === null && $supplement->isFromLink() && ! $supplement->isErased())
                <p><x-link :href="route('agent.engineers.leads.interview-supplements.erasure.show', [$lead, $supplement])">本文を消す画面へ進む</x-link></p>
            @endif
        </x-interview-supplement>
    @endforeach
</x-section>
