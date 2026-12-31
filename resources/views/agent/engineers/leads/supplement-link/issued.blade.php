{{-- 出したばかりの、面談の補足を書くリンク（ExecPlan 036 U2・U3。access-control-and-roles.md「6.18」）。送信への応答として、1回だけ出す。
    リンクを写す操作を上に置くのは、登録リンクの画面と同じ --}}
<x-layouts::app title="補足を書くリンク">
    <x-page :heading="$isReissued ? '補足を書くリンクを出し直しました' : '補足を書くリンクを出しました'">
        <x-card>
            <x-stack>
                <x-copyable label="補足を書くリンク" button="リンクを写す">{{ $url }}</x-copyable>
                <p>このリンクは、この画面でしか見られません。画面を閉じる前に写して、普段の連絡手段で本人に送ってください。</p>
                @if ($isReissued)
                    <p>前に渡したリンクは、もう使えません。</p>
                @endif
                <p>開いた人が誰でも書けるので、本人のほかには送らないでください。書くかどうかは、本人が決めます。</p>
            </x-stack>
        </x-card>
        <x-card>
            <x-description-list>
                <x-description-list.item term="氏名">{{ $lead->name }}</x-description-list.item>
                <x-description-list.item term="リンクの期限">{{ $expiresAt->format('Y-m-d H:i') }}</x-description-list.item>
            </x-description-list>
        </x-card>
        <p><x-link :href="route('agent.engineers.leads.show', $lead)">見込みエンジニアの詳細へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
