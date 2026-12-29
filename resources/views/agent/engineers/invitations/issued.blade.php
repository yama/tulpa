{{--
    発行した登録リンク（ExecPlan 023 U1。access-control-and-roles.md「6.7」）。送信への応答として、1回だけ出す。
    リンクを写す操作を狭い画面で送らずに押せるよう、上に置く
--}}
<x-layouts::app title="登録リンク">
    <x-page heading="登録リンクを作りました">
        <x-card>
            <x-stack>
                <x-copyable label="登録リンク" button="リンクを写す">{{ $url }}</x-copyable>
                <p>このリンクは、この画面でしか見られません。画面を閉じる前に写して、普段の連絡手段で本人に送ってください。</p>
                <p>登録に1回だけ使えます。開いた人が登録できるので、本人のほかには送らないでください。</p>
            </x-stack>
        </x-card>
        <x-card>
            <x-description-list>
                <x-description-list.item term="氏名">{{ $invitation->name }}</x-description-list.item>
                <x-description-list.item term="メールアドレス">{{ $invitation->email }}</x-description-list.item>
                <x-description-list.item term="リンクの期限">{{ $invitation->expires_at->format('Y-m-d H:i') }}</x-description-list.item>
            </x-description-list>
        </x-card>
        <p><x-link :href="route('agent.engineers.index')">エンジニアの一覧へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
