{{--
    発行か再発行した登録リンク（ExecPlan 023 U1・U2。access-control-and-roles.md「6.7」）。送信への応答として、1回だけ出す。
    リンクを写す操作を狭い画面で送らずに押せるよう、上に置く。リンクの URL は、本番では APP_URL から作る（App\Services\LinkIssuance）
--}}
@inject('links', 'App\Services\LinkIssuance')
<x-layouts::app title="登録リンク">
    <x-page heading="登録リンクを作りました">
        <x-card>
            <x-stack>
                <x-copyable label="登録リンク" button="リンクを写す">{{ $links->url('invitations.show', ['token' => $issued->token]) }}</x-copyable>
                <p>このリンクは、この画面でしか見られません。画面を閉じる前に写して、普段の連絡手段で本人に送ってください。見失ったときは、エンジニアの一覧の「招待中」から再発行できます。</p>
                @if ($issued->invitation->version > 1)
                    <p>前に渡したリンクは、もう使えません。</p>
                @endif
                <p>登録に1回だけ使えます。開いた人が登録できるので、本人のほかには送らないでください。</p>
            </x-stack>
        </x-card>
        <x-card>
            <x-description-list>
                <x-description-list.item term="氏名">{{ $issued->invitation->name }}</x-description-list.item>
                <x-description-list.item term="メールアドレス">{{ $issued->invitation->email }}</x-description-list.item>
                <x-description-list.item term="リンクの期限">{{ $issued->invitation->expires_at->format('Y-m-d H:i') }}</x-description-list.item>
            </x-description-list>
        </x-card>
        <p><x-link :href="route('agent.engineers.index')">エンジニアの一覧へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
