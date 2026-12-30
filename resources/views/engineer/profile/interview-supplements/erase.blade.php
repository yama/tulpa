{{-- 本人が面談の補足の本文を消す前の確認（ExecPlan 034 U4。access-control-and-roles.md「6.16」）。もう消してある補足では開かない（プロフィールへ戻す） --}}
<x-layouts::app title="面談の補足の本文の削除">
    <x-page heading="面談の補足の本文の削除">
        <p>次の補足の本文を消します。消すと、元に戻せません。書いた日時と消した日時は残り、エージェントとオーナーには、本人が消したことと、消した日時だけが見えます。</p>
        <x-interview-supplement :$supplement own />
        <form method="POST" action="{{ route('engineer.profile.interview-supplements.erasure.destroy', $supplement) }}">
            @csrf
            @method('DELETE')
            <x-button>本文を消す</x-button>
        </form>
        <p><x-link :href="route('engineer.profile.index')">消さずにプロフィールへ戻る</x-link></p>
    </x-page>
</x-layouts::app>
