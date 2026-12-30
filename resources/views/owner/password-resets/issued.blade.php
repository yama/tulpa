{{-- オーナーが代わりに出した再設定リンク（ExecPlan 026 U4。access-control-and-roles.md「6.9」）。送信への応答として、1回だけ出す。リンクを写す操作を上に置くのは、登録リンクの画面と同じ --}}
<x-layouts::app title="再設定リンク">
    <x-page heading="再設定リンクを出しました">
        <x-card>
            <x-stack>
                <x-copyable label="再設定リンク" button="リンクを写す">{{ $issued->url }}</x-copyable>
                <p>このリンクは、この画面でしか見られません。画面を閉じる前に写して、普段の連絡手段で本人に送ってください。見失ったときは、一覧から出し直せます。</p>
                <p>前に出したリンクは、もう使えません。</p>
                <p>1回だけ使えます。開いた人がパスワードを決められるので、本人のほかには送らないでください。</p>
            </x-stack>
        </x-card>
        <x-card>
            <x-description-list>
                <x-description-list.item term="氏名">{{ $target->name }}</x-description-list.item>
                <x-description-list.item term="メールアドレス">{{ $target->email }}</x-description-list.item>
                <x-description-list.item term="リンクの期限">{{ $issued->expiresAt->format('Y-m-d H:i') }}</x-description-list.item>
            </x-description-list>
        </x-card>
        <p><x-link :href="route('owner.password-resets.index')">パスワードの再設定の一覧へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
