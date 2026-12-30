{{-- 本人が書いた面談の補足の並び（ExecPlan 034 U3。access-control-and-roles.md「6.16」）。新しい順。本文を消したものは、日時だけを残す（同 U4）。
    面談メモは、有無も出さない --}}
<x-section heading="面談の補足">
    <p>面談について伝え足したいことを、エージェントとオーナーに向けて書けます。書かなくてもかまいません。</p>
    <p><x-link :href="route('engineer.profile.interview-supplements.create')">面談の補足を書く</x-link></p>
    @foreach ($supplements as $supplement)
        <x-interview-supplement :$supplement own>
            @if (! $supplement->isErased())
                <x-link :href="route('engineer.profile.interview-supplements.erasure.show', $supplement)">本文を消す画面へ進む</x-link>
            @endif
        </x-interview-supplement>
    @endforeach
</x-section>
